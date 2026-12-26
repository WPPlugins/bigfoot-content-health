<?php
namespace Bigfoot\ContentHealth\Scanning;

use Bigfoot\ContentHealth\Domain\Finding;
use Bigfoot\ContentHealth\Infrastructure\FindingRepository;
use Bigfoot\ContentHealth\Infrastructure\PublishedSnapshotRepository;
use Bigfoot\ContentHealth\Infrastructure\ScanJobRepository;
use Bigfoot\ContentHealth\Infrastructure\ScanStageRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One irreversible, CAS-guarded finalization of fully validated coverage. */
final class ScanPublisher {
	private const MAX_FINDINGS = 35000;
	private PublishedSnapshotRepository $snapshot;

	public function __construct( PublishedSnapshotRepository $snapshot ) {
		$this->snapshot = $snapshot;
	}

	public function publish_step( array &$job, ScanJobRepository $jobs, ScanStageRepository $stage ): void {
		if ( 'ready_to_publish' === $job['phase'] ) {
			if ( (int) $job['validated'] !== (int) $job['manifest_total'] || (int) $job['scope_chunk'] !== (int) $job['manifest_chunks'] ) {
				throw new \RuntimeException( 'Scan coverage incomplete.' );
			}
			$job['phase'] = 'publishing';
			return;
		}
		$current = $this->snapshot->get();
		if ( null === $current ) {
			throw new \RuntimeException( 'Published snapshot unavailable.' );
		}
		if ( $current['generation'] === $job['id'] ) {
			$job['phase'] = 'cleaning';
			$job['completed_at'] = (string) $current['completed_at'];
			return;
		}
		// The coordinator and DB CAS job lease provide single active commit
		// ownership; stale workers must never publish another generation.
		$live = $jobs->get();
		if ( ! is_array( $live ) || $live['id'] !== $job['id']
			|| $live['lease_token'] !== $job['lease_token'] || (int) $live['lease_until'] < time() ) {
			throw new \RuntimeException( 'Publication lease lost.' );
		}
		$findings = array();
		$seen = array();
		$covered = 0;
		for ( $index = 0; $index < (int) $job['results_chunks']; $index++ ) {
			$rows = $stage->get( $job['stage_id'], 'result', $index );
			if ( ! is_array( $rows ) ) {
				throw new \RuntimeException( 'Missing staged results.' );
			}
			foreach ( $rows as $row ) {
				$id = (int) ( $row['post_id'] ?? 0 );
				if ( $id < 1 || isset( $seen[ $id ] ) ) {
					throw new \RuntimeException( 'Duplicate or invalid staged content.' );
				}
				$seen[ $id ] = true;
				$covered++;
				if ( ! is_array( $row['findings'] ?? null ) ) {
					throw new \RuntimeException( 'Malformed staged findings.' );
				}
				foreach ( $row['findings'] as $item ) {
					$findings[] = Finding::from_array( $item );
					if ( count( $findings ) > self::MAX_FINDINGS ) {
						throw new \RuntimeException( 'Snapshot size guard: too many findings.' );
					}
				}
			}
		}
		if ( $covered !== (int) $job['manifest_total'] ) {
			throw new \RuntimeException( 'Incomplete final scan coverage.' );
		}
		$now = current_time( 'mysql', true );
		for ( $attempt = 0; $attempt < 4; $attempt++ ) {
			$old = $this->snapshot->get();
			if ( null === $old ) {
				throw new \RuntimeException( 'Snapshot became unavailable.' );
			}
			if ( $old['generation'] === $job['id'] ) {
				$job['phase'] = 'cleaning';
				$job['completed_at'] = (string) $old['completed_at'];
				return;
			}
			// A prior accept can win the CAS; always reconcile against the
			// latest editorial state instead of overwriting it.
			$records = FindingRepository::reconcile_records( $old['records'], $findings, $now, (int) $job['high_water'] );
			$next = $old;
			$next['records'] = $records;
			$next['generation'] = $job['id'];
			$next['completed_at'] = $now;
			if ( $this->snapshot->publish( $old, $next ) ) {
				$job['phase'] = 'cleaning';
				$job['completed_at'] = $now;
				return;
			}
			$live = $jobs->get();
			if ( ! is_array( $live ) || $live['id'] !== $job['id'] || $live['lease_token'] !== $job['lease_token']
				|| (int) $live['lease_until'] < time() ) {
				throw new \RuntimeException( 'Publication lost its lease.' );
			}
		}
		throw new \RuntimeException( 'Publication conflicted with concurrent editing.' );
	}
}
