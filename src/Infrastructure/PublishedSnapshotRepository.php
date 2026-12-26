<?php
namespace Bigfoot\ContentHealth\Infrastructure;

use Bigfoot\ContentHealth\Domain\FindingStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The ONLY live authority for finding records and Last Scan. A single options
 * row is CAS-published, so a partial scan never becomes a published state.
 */
final class PublishedSnapshotRepository {
	private const OPTION = 'ibfbch_published_snapshot';
	private const MAX_BYTES = 8388608;
	private AtomicOptionRepository $atomic;

	public function __construct( AtomicOptionRepository $atomic ) {
		$this->atomic = $atomic;
	}

	public function ensure(): void {
		// Controlled old-version downgrade can write newer legacy records.
		// Re-import them before trusting a previously published envelope.
		if ( 'legacy_rollback' === get_option( 'ibfbch_snapshot_authority', 'snapshot' ) ) {
			$this->reimport_rollback_legacy();
			return;
		}
		if ( null !== $this->get() ) {
			return;
		}
		/*
		 * CON-11: the previous get() and this authoritative SQL read are
		 * separate operations. Another process can create a valid snapshot
		 * between them. The second read MUST validate the observed row,
		 * not interpret its mere presence as evidence of corruption.
		 */
		$observed = $this->atomic->raw( self::OPTION );
		if ( null !== $observed ) {
			if ( null === self::valid_snapshot( $observed ) ) {
				throw new \RuntimeException( 'Malformed published snapshot: refusing automatic reset.' );
			}
			return;
		}
		$legacy = get_option( 'ibfbch_finding_records', array() );
		if ( ! is_array( $legacy ) ) {
			throw new \RuntimeException( 'Malformed legacy findings: refusing automatic reset.' );
		}
		foreach ( $legacy as $record ) {
			if ( ! is_array( $record ) || ! is_array( $record['finding'] ?? null ) ) {
				throw new \RuntimeException( 'Malformed finding record: refusing automatic reset.' );
			}
		}
		$initial = array(
			'schema' => 1,
			'revision' => 1,
			'generation' => 'legacy',
			'completed_at' => (string) get_option( 'ibfbch_last_scan_at', '' ),
			'records' => $legacy,
		);
		if ( strlen( (string) wp_json_encode( $initial ) ) > self::MAX_BYTES ) {
			throw new \RuntimeException( 'Existing findings exceed the safe snapshot size.' );
		}
		if ( ! $this->atomic->cas( self::OPTION, null, $initial ) ) {
			// A competing initializer may have won the unique-key INSERT.
			// Resolve from the authoritative SQL row; never return a guessed
			// initialization result and never accept a malformed envelope.
			$winner = $this->atomic->raw( self::OPTION );
			if ( null === $winner ) {
				throw new \RuntimeException( 'Snapshot initialization failed.' );
			}
			if ( null === self::valid_snapshot( $winner ) ) {
				throw new \RuntimeException( 'Malformed published snapshot: refusing automatic reset.' );
			}
		}
	}

	/**
	 * The operator must quiesce requests during the downgrade/swap. The next
	 * upgraded boot imports whatever the old version wrote into legacy options.
	 */
	private function reimport_rollback_legacy(): void {
		$records = get_option( 'ibfbch_finding_records', false );
		$last_scan = get_option( 'ibfbch_last_scan_at', '' );
		if ( ! is_array( $records ) || ! is_string( $last_scan ) ) {
			throw new \RuntimeException( 'Invalid legacy rollback state.' );
		}
		foreach ( $records as $record ) {
			if ( ! is_array( $record ) || ! is_array( $record['finding'] ?? null ) ) {
				throw new \RuntimeException( 'Invalid legacy rollback record.' );
			}
		}
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$old = $this->get();
			if ( null === $old ) {
				throw new \RuntimeException( 'Published snapshot required for rollback re-import.' );
			}
			$next = $old;
			$next['records'] = $records;
			$next['completed_at'] = $last_scan;
			$next['generation'] = 'rollback-import-' . hash( 'sha256', (string) wp_json_encode( array( $records, $last_scan ) ) );
			if ( $old['generation'] === $next['generation'] || $this->publish( $old, $next ) ) {
				update_option( 'ibfbch_snapshot_authority', 'snapshot', false );
				return;
			}
		}
		throw new \RuntimeException( 'Rollback re-import conflicted with another writer.' );
	}


	/**
	 * Shared structural validation for initial reads and any concurrent
	 * writer observed during initialization. No implicit repair or reset.
	 */
	private static function valid_snapshot( string $raw ): ?array {
		$data = json_decode( $raw, true );
		return is_array( $data ) && isset( $data['records'], $data['generation'], $data['revision'] )
			&& is_array( $data['records'] ) ? $data : null;
	}

	public function get(): ?array {
		$raw = $this->atomic->raw( self::OPTION );
		return null === $raw ? null : self::valid_snapshot( $raw );
	}

	public function publish( array $from, array $to ): bool {
		$raw = $this->atomic->raw( self::OPTION );
		$current = null === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $current ) || (int) ( $current['revision'] ?? -1 ) !== (int) $from['revision']
			|| ( $current['generation'] ?? '' ) !== ( $from['generation'] ?? '' ) ) {
			return false;
		}
		$to['revision'] = (int) $from['revision'] + 1;
		$encoded = wp_json_encode( $to );
		return is_string( $encoded ) && strlen( $encoded ) <= self::MAX_BYTES
			&& $this->atomic->cas( self::OPTION, $raw, $to );
	}

	public function accept( string $identity ): bool {
		for ( $attempt = 0; $attempt < 6; $attempt++ ) {
			$old = $this->get();
			if ( null === $old || ! isset( $old['records'][ $identity ] )
				|| FindingStatus::OPEN !== ( $old['records'][ $identity ]['status'] ?? '' ) ) {
				return false;
			}
			$new = $old;
			$new['records'][ $identity ]['status'] = FindingStatus::ACCEPTED;
			$new['records'][ $identity ]['accepted_at'] = current_time( 'mysql', true );
			if ( $this->publish( $old, $new ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Controlled rollback preparation for deliberate downgrade ONLY.
	 * Never run automatically during a normal scan or migration.
	 */
	public function prepare_legacy_rollback(): bool {
		$snapshot = $this->get();
		$job = json_decode( (string) get_option( 'ibfbch_scan_job', '' ), true );
		if ( null === $snapshot || ( is_array( $job )
			&& ! in_array( $job['phase'] ?? '', array( 'completed', 'cancelled', 'failed' ), true ) ) ) {
			return false;
		}
		update_option( 'ibfbch_finding_records', $snapshot['records'], false );
		update_option( 'ibfbch_last_scan_at', $snapshot['completed_at'], false );
		if ( get_option( 'ibfbch_finding_records' ) !== $snapshot['records']
			|| get_option( 'ibfbch_last_scan_at' ) !== $snapshot['completed_at'] ) {
			return false;
		}
		update_option( 'ibfbch_snapshot_authority', 'legacy_rollback', false );
		return 'legacy_rollback' === get_option( 'ibfbch_snapshot_authority' );
	}
}
