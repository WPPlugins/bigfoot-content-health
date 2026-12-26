<?php
namespace Bigfoot\ContentHealth\Infrastructure;

use Bigfoot\ContentHealth\Domain\Finding;
use Bigfoot\ContentHealth\Domain\FindingStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FindingRepository {
	private const OPTION = 'ibfbch_finding_records';
	private const LEGACY_OPTION = 'ibfbch_scan_findings';

	private ?PublishedSnapshotRepository $snapshot;

	public function __construct( ?PublishedSnapshotRepository $snapshot = null ) {
		$this->snapshot = $snapshot;
		$this->maybe_migrate_legacy();
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public function records(): array {
		$records = null !== $this->snapshot
			? ( $this->snapshot->get()['records'] ?? array() )
			: get_option( self::OPTION, array() );
		return is_array( $records ) ? $records : array();
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function records_for_status( string $status ): array {
		$rows = array();
		foreach ( $this->records() as $identity => $record ) {
			if ( $status !== ( $record['status'] ?? '' ) || ! is_array( $record['finding'] ?? null ) ) {
				continue;
			}
			$rows[] = array(
				'identity' => (string) $identity,
				'status'   => $status,
				'finding'  => Finding::from_array( $record['finding'] ),
				'record'   => $record,
			);
		}
		return $rows;
	}

	/**
	 * @return Finding[]
	 */
	public function active(): array {
		return $this->findings_by_status( FindingStatus::OPEN );
	}

	/**
	 * @return Finding[]
	 */
	public function findings_by_status( string $status ): array {
		return array_map(
			static function ( array $row ): Finding {
				return $row['finding'];
			},
			$this->records_for_status( $status )
		);
	}

	/**
	 * @param Finding[] $current_findings
	 */
	public function reconcile( array $current_findings ): void {
		if ( null !== $this->snapshot ) {
			throw new \RuntimeException( 'Partial or synchronous reconciliation is forbidden with published snapshots.' );
		}
		update_option( self::OPTION, self::reconcile_records( $this->records(), $current_findings, current_time( 'mysql', true ) ), false );
	}

	/**
	 * Pure RC1 reconciliation against the LATEST editorial state.
	 * Optional high-water protects contents deliberately deferred to next scan.
	 *
	 * @param array<string,array<string,mixed>> $existing
	 * @param Finding[] $current_findings
	 */
	public static function reconcile_records( array $existing, array $current_findings, string $now, ?int $high_water = null ): array {
		$seen = array();
		foreach ( $current_findings as $finding ) {
			$id = $finding->identity();
			$seen[ $id ] = true;
			$old = $existing[ $id ] ?? array();
			$status = (string) ( $old['status'] ?? FindingStatus::OPEN );
			if ( FindingStatus::RESOLVED === $status ) {
				$status = FindingStatus::OPEN;
			}
			$existing[ $id ] = array(
				'finding' => $finding->to_array(),
				'status' => FindingStatus::is_valid( $status ) ? $status : FindingStatus::OPEN,
				'first_seen' => (string) ( $old['first_seen'] ?? $now ),
				'last_seen' => $now,
				'accepted_at' => (string) ( $old['accepted_at'] ?? '' ),
				'resolved_at' => '',
			);
		}
		foreach ( $existing as $id => $record ) {
			if ( isset( $seen[ $id ] ) || FindingStatus::RESOLVED === ( $record['status'] ?? '' ) ) {
				continue;
			}
			// An old finding may reference a now-deleted post whose ID is above
			// the current MAX(ID). Only defer resolution if that post really is
			// still an eligible published item outside this scan's high-water.
			if ( null !== $high_water && (int) ( $record['finding']['post_id'] ?? 0 ) > $high_water ) {
				$post = get_post( (int) $record['finding']['post_id'] );
				if ( $post instanceof \WP_Post && 'publish' === $post->post_status
					&& in_array( $post->post_type, array( 'page', 'post' ), true ) ) {
					continue;
				}
			}
			$existing[ $id ]['status'] = FindingStatus::RESOLVED;
			$existing[ $id ]['resolved_at'] = $now;
		}
		return $existing;
	}

	public function accept( string $identity ): bool {
		if ( null !== $this->snapshot ) {
			return $this->snapshot->accept( $identity );
		}
		$records = $this->records();
		if ( ! isset( $records[ $identity ] ) || FindingStatus::OPEN !== ( $records[ $identity ]['status'] ?? '' ) ) {
			return false;
		}

		$records[ $identity ]['status']      = FindingStatus::ACCEPTED;
		$records[ $identity ]['accepted_at'] = current_time( 'mysql', true );
		update_option( self::OPTION, $records, false );
		return true;
	}

	public function status_counts(): array {
		$counts = array(
			FindingStatus::OPEN     => 0,
			FindingStatus::ACCEPTED => 0,
			FindingStatus::RESOLVED => 0,
		);
		foreach ( $this->records() as $record ) {
			$status = (string) ( $record['status'] ?? '' );
			if ( isset( $counts[ $status ] ) ) {
				$counts[ $status ]++;
			}
		}
		return $counts;
	}

	private function maybe_migrate_legacy(): void {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}

		$legacy  = get_option( self::LEGACY_OPTION, array() );
		$records = array();
		$now     = current_time( 'mysql', true );

		if ( is_array( $legacy ) ) {
			foreach ( $legacy as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$finding = Finding::from_array( $row );
				$records[ $finding->identity() ] = array(
					'finding'     => $finding->to_array(),
					'status'      => FindingStatus::OPEN,
					'first_seen'  => $now,
					'last_seen'   => $now,
					'accepted_at' => '',
					'resolved_at' => '',
				);
			}
		}

		add_option( self::OPTION, $records, '', false );
	}
}
