<?php
namespace Bigfoot\ContentHealth\Scanning;

use Bigfoot\ContentHealth\Domain\Finding;
use Bigfoot\ContentHealth\Infrastructure\ScanJobRepository;
use Bigfoot\ContentHealth\Infrastructure\ScanStageRepository;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One bounded unit per authenticated admin request. All intermediate results
 * are staged; no published finding or Last Scan value is touched here.
 */
final class ScanCoordinator {
	private const SOFT_SECONDS = 8;
	private const MAX_OPEN_BYTES = 262144;
	private const MAX_RESULTS_BYTES = 131072;
	private const MAX_REPAIRS = 2;
	private Scanner $scanner;
	private ScanJobRepository $jobs;
	private ScanStageRepository $stage;
	private ?ScanPublisher $publisher;

	public function __construct( Scanner $scanner, ScanJobRepository $jobs, ScanStageRepository $stage, ?ScanPublisher $publisher = null ) {
		$this->scanner = $scanner;
		$this->jobs = $jobs;
		$this->stage = $stage;
		$this->publisher = $publisher;
	}

	public function status(): ?array {
		return $this->jobs->get();
	}

	public function start(): array {
		$id = bin2hex( random_bytes( 16 ) );
		$job = array(
			'id' => $id,
			'stage_id' => $id,
			'phase' => 'preparing',
			'cleanup_stage' => 0,
			'created_at' => current_time( 'mysql', true ),
			'started_at' => current_time( 'mysql', true ),
			'high_water' => $this->scanner->max_post_id(),
			'manifest_cursor' => 0, 'manifest_chunks' => 0, 'manifest_total' => 0,
			'work_chunk' => 0, 'work_offset' => 0, 'processed' => 0,
			'current' => null, 'results_buffer' => array(), 'results_chunks' => 0,
			'validation_chunk' => 0, 'validation_offset' => 0,
			'validated' => 0, 'validation_cursor' => 0, 'scope_chunk' => 0,
			'repair_attempt' => 0, 'old_stages' => array(),
			'lease_token' => '', 'lease_epoch' => 0, 'lease_until' => 0,
			'revision' => 0, 'error' => '', 'completed_at' => '',
		);
		return $this->jobs->start( $job );
	}

	public function cancel( string $job_id ): bool {
		return $this->jobs->cancel( $job_id );
	}

	/**
	 * Idempotent logical checkpoint. Network I/O may repeat after a PHP crash,
	 * but stale workers cannot publish or advance the durable job state.
	 */
	public function step( string $job_id ): array {
		$job = $this->jobs->lease( $job_id );
		if ( null === $job ) {
			return $this->jobs->get() ?? array( 'phase' => 'failed', 'error' => 'missing-job' );
		}
		$before = $job;
		try {
			if ( 'paused_error' === $job['phase'] ) {
				if ( (int) ( $job['errors'] ?? 0 ) >= 3 ) {
					$job['phase'] = 'cleaning_failed';
				} else {
					$job['phase'] = $job['resume_phase'] ?? 'running';
					$job['error'] = '';
				}
			} elseif ( in_array( $job['phase'], array( 'cleaning', 'cleaning_cancelled', 'cleaning_failed' ), true ) ) {
				$this->cleanup_step( $job );
			} elseif ( 'preparing' === $job['phase'] ) {
				$this->prepare( $job );
			} elseif ( 'running' === $job['phase'] ) {
				$this->run_one( $job );
			} elseif ( 'validating_results' === $job['phase'] ) {
				$this->validate_results( $job );
			} elseif ( 'validating_scope' === $job['phase'] ) {
				$this->validate_scope( $job );
			} elseif ( in_array( $job['phase'], array( 'ready_to_publish', 'publishing' ), true ) ) {
				if ( null === $this->publisher ) {
					throw new \RuntimeException( 'Publication has not been wired.' );
				}
				$this->publisher->publish_step( $job, $this->jobs, $this->stage );
			}
			$serialized = wp_json_encode( $job );
			if ( ! is_string( $serialized ) || strlen( $serialized ) > self::MAX_OPEN_BYTES ) {
				throw new \RuntimeException( 'The current scan unit exceeds the configured storage limit.' );
			}
		} catch ( \Throwable $error ) {
			$job = $before;
			$job['resume_phase'] = $before['phase'];
			$job['phase'] = 'paused_error';
			$job['errors'] = (int) ( $before['errors'] ?? 0 ) + 1;
			// Never store URL, post content or stack information in diagnostics.
			$job['error'] = 'scan-step-failed';
		}
		$job['lease_token'] = '';
		$job['lease_until'] = 0;
		if ( ! $this->jobs->save( $before, $job ) ) {
			return $this->jobs->get() ?? array( 'phase' => 'failed', 'error' => 'lost-lease' );
		}
		$job['revision'] = $before['revision'] + 1;
		return $job;
	}

	private function prepare( array &$job ): void {
		$ids = $this->scanner->ids_after( (int) $job['manifest_cursor'], (int) $job['high_water'], 250 );
		if ( empty( $ids ) ) {
			$job['phase'] = 'running';
			return;
		}
		if ( ! $this->stage->put( $job['stage_id'], 'manifest', (int) $job['manifest_chunks'], $ids ) ) {
			// An orphan chunk from a crashed request may reflect an earlier
			// published-ID set. Restart safely instead of accepting mixed scope.
			$this->restart_for_change( $job );
			return;
		}
		$job['manifest_cursor'] = (int) end( $ids );
		$job['manifest_chunks']++;
		$job['manifest_total'] += count( $ids );
	}

	private function run_one( array &$job ): void {
		if ( null === $job['current'] ) {
			$this->begin_post( $job );
		}
		if ( 'running' !== $job['phase'] || null === $job['current'] ) {
			return;
		}
		$current = $job['current'];
		$post = get_post( (int) $current['post_id'] );
		if ( ! $this->eligible( $post ) ) {
			$this->finish_post( $job, array( 'post_id' => $current['post_id'], 'fingerprint' => '', 'eligible' => false, 'findings' => array() ) );
			return;
		}
		if ( $this->scanner->fingerprint( $post ) !== $current['fingerprint'] ) {
			$this->restart_for_change( $job );
			return;
		}
		if ( (int) $current['url_index'] >= count( $current['urls'] ) ) {
			$this->finish_post( $job, array( 'post_id' => $post->ID, 'fingerprint' => $current['fingerprint'], 'eligible' => true, 'findings' => $current['findings'] ) );
			return;
		}
		$url = $current['urls'][ $current['url_index'] ];
		$link = $this->scanner->link_check();
		if ( $current['get_pending'] ) {
			$result = $link->probe_get( $url );
			$current['get_pending'] = false;
		} else {
			$head = $link->probe_head( $url );
			if ( $head['await_get'] ) {
				$current['get_pending'] = true;
				$job['current'] = $current;
				return;
			}
			$result = $head['result'];
		}
		$finding = $link->finding_for_result( $post, $url, $result );
		if ( $finding instanceof Finding ) {
			$current['findings'][] = $finding->to_array();
		}
		$current['url_index']++;
		$job['current'] = $current;
		if ( (int) $current['url_index'] === count( $current['urls'] ) ) {
			$this->finish_post( $job, array( 'post_id' => $post->ID, 'fingerprint' => $current['fingerprint'], 'eligible' => true, 'findings' => $current['findings'] ) );
		}
	}

	private function begin_post( array &$job ): void {
		if ( (int) $job['work_chunk'] >= (int) $job['manifest_chunks'] ) {
			$this->flush_buffer( $job );
			$job['phase'] = 'validating_results';
			return;
		}
		$ids = $this->stage->get( $job['stage_id'], 'manifest', (int) $job['work_chunk'] );
		if ( null === $ids ) {
			throw new \RuntimeException( 'Missing manifest stage.' );
		}
		if ( $job['work_offset'] >= count( $ids ) ) {
			$job['work_chunk']++;
			$job['work_offset'] = 0;
			return;
		}
		$id = (int) $ids[ $job['work_offset'] ];
		$post = get_post( $id );
		if ( ! $this->eligible( $post ) ) {
			$this->finish_post( $job, array( 'post_id' => $id, 'fingerprint' => '', 'eligible' => false, 'findings' => array() ) );
			return;
		}
		$urls = $this->scanner->link_check()->urls( $post );
		$local = array_map( static fn( Finding $item ): array => $item->to_array(), $this->scanner->local_findings( $post, (string) $job['started_at'] ) );
		$job['current'] = array(
			'post_id' => $id, 'fingerprint' => $this->scanner->fingerprint( $post ),
			'urls' => $urls, 'url_index' => 0, 'get_pending' => false, 'findings' => $local,
		);
	}

	private function finish_post( array &$job, array $result ): void {
		$buffer = $job['results_buffer'];
		$buffer[] = $result;
		if ( strlen( (string) wp_json_encode( $buffer ) ) > self::MAX_RESULTS_BYTES ) {
			$this->flush_buffer( $job );
			$buffer = array( $result );
		}
		if ( strlen( (string) wp_json_encode( $buffer ) ) > self::MAX_RESULTS_BYTES ) {
			throw new \RuntimeException( 'One post result exceeds staging limit.' );
		}
		$job['results_buffer'] = $buffer;
		$job['processed']++;
		$job['work_offset']++;
		$job['current'] = null;
		if ( count( $buffer ) >= 32 ) {
			$this->flush_buffer( $job );
		}
	}

	private function flush_buffer( array &$job ): void {
		if ( empty( $job['results_buffer'] ) ) {
			return;
		}
		if ( ! $this->stage->put( $job['stage_id'], 'result', (int) $job['results_chunks'], $job['results_buffer'] ) ) {
			throw new \RuntimeException( 'Results chunk could not be staged.' );
		}
		$job['results_chunks']++;
		$job['results_buffer'] = array();
	}

	private function validate_results( array &$job ): void {
		if ( (int) $job['validation_chunk'] >= (int) $job['results_chunks'] ) {
			if ( (int) $job['validated'] !== (int) $job['manifest_total'] ) {
				throw new \RuntimeException( 'Incomplete staging coverage.' );
			}
			$job['phase'] = 'validating_scope';
			return;
		}
		$chunk = $this->stage->get( $job['stage_id'], 'result', (int) $job['validation_chunk'] );
		if ( null === $chunk ) {
			throw new \RuntimeException( 'Missing results stage.' );
		}
		// One bounded result group per request, with a conservative resource limit.
		$stop = min( count( $chunk ), (int) $job['validation_offset'] + 10 );
		for ( $i = (int) $job['validation_offset']; $i < $stop; $i++ ) {
			$row = $chunk[ $i ];
			$post = get_post( (int) $row['post_id'] );
			if ( (bool) $row['eligible'] !== $this->eligible( $post )
				|| ( $row['eligible'] && $this->scanner->fingerprint( $post ) !== $row['fingerprint'] ) ) {
				$this->restart_for_change( $job );
				return;
			}
			$job['validated']++;
		}
		$job['validation_offset'] = $stop;
		if ( $stop >= count( $chunk ) ) {
			$job['validation_chunk']++;
			$job['validation_offset'] = 0;
		}
	}

	private function validate_scope( array &$job ): void {
		$ids = $this->scanner->ids_after( (int) $job['validation_cursor'], (int) $job['high_water'], 250 );
		if ( empty( $ids ) ) {
			if ( (int) $job['scope_chunk'] !== (int) $job['manifest_chunks'] ) {
				$this->restart_for_change( $job );
				return;
			}
			$job['phase'] = 'ready_to_publish';
			return;
		}
		$original = $this->stage->get( $job['stage_id'], 'manifest', (int) $job['scope_chunk'] );
		if ( null === $original || $original !== $ids ) {
			$this->restart_for_change( $job );
			return;
		}
		$job['validation_cursor'] = (int) end( $ids );
		$job['scope_chunk']++;
	}

	private function restart_for_change( array &$job ): void {
		if ( (int) $job['repair_attempt'] >= self::MAX_REPAIRS ) {
			throw new \RuntimeException( 'Content changed repeatedly during scan.' );
		}
		$job['old_stages'][] = array(
			'id' => $job['stage_id'], 'manifest_chunks' => $job['manifest_chunks'], 'results_chunks' => $job['results_chunks'],
		);
		$job['repair_attempt']++;
		$job['stage_id'] = bin2hex( random_bytes( 16 ) );
		$job['phase'] = 'preparing';
		$job['manifest_cursor'] = 0; $job['manifest_chunks'] = 0; $job['manifest_total'] = 0;
		$job['work_chunk'] = 0; $job['work_offset'] = 0; $job['processed'] = 0;
		$job['current'] = null; $job['results_buffer'] = array(); $job['results_chunks'] = 0;
		$job['validation_chunk'] = 0; $job['validation_offset'] = 0; $job['validated'] = 0;
		$job['validation_cursor'] = 0; $job['scope_chunk'] = 0;
	}
	/**
	 * Bounded cleanup even if a chunk was written just before a failed CAS.
	 * Namespace isolation ensures old generations cannot delete live stages.
	 */
	private function cleanup_step( array &$job ): void {
		$stages = array_column( $job['old_stages'] ?? array(), 'id' );
		$stages[] = $job['stage_id'];
		$position = (int) ( $job['cleanup_stage'] ?? 0 );
		if ( $position < count( $stages ) ) {
			if ( $this->stage->cleanup_id( (string) $stages[ $position ], 48 ) ) {
				$job['cleanup_stage'] = $position + 1;
			}
		}
		if ( (int) ( $job['cleanup_stage'] ?? 0 ) >= count( $stages ) ) {
			if ( 'cleaning_cancelled' === $job['phase'] ) {
				$job['phase'] = 'cancelled';
			} elseif ( 'cleaning_failed' === $job['phase'] ) {
				$job['phase'] = 'failed';
			} else {
				$job['phase'] = 'completed';
			}
			$job['old_stages'] = array();
		}
	}


	private function eligible( $post ): bool {
		return $post instanceof WP_Post
			&& 'publish' === $post->post_status
			&& in_array( $post->post_type, array( 'post', 'page' ), true );
	}
}
