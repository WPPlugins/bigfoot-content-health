<?php
namespace Bigfoot\ContentHealth\Infrastructure;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** One authoritative site-local job, with fenced short-lived execution leases. */
final class ScanJobRepository {
	private const OPTION = 'ibfbch_scan_job';
	private AtomicOptionRepository $atomic;

	public function __construct( AtomicOptionRepository $atomic ) {
		$this->atomic = $atomic;
	}

	public function get(): ?array {
		return $this->atomic->read( self::OPTION );
	}

	/**
	 * Compare expected job revision and lease to stored bytes.
	 * A stale worker may finish HTTP I/O but may not advance a checkpoint.
	 */
	public function save( array $before, array $after ): bool {
		$raw = $this->atomic->raw( self::OPTION );
		$current = null === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $current ) || ( $current['id'] ?? '' ) !== ( $before['id'] ?? '' )
			|| (int) ( $current['revision'] ?? -1 ) !== (int) ( $before['revision'] ?? -2 )
			|| ( $current['lease_token'] ?? '' ) !== ( $before['lease_token'] ?? '' ) ) {
			return false;
		}
		$after['revision'] = (int) $before['revision'] + 1;
		return $this->atomic->cas( self::OPTION, $raw, $after );
	}

	public function start( array $job ): array {
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$raw = $this->atomic->raw( self::OPTION );
			$current = null === $raw ? null : json_decode( $raw, true );
			if ( is_array( $current ) && ! in_array( $current['phase'] ?? '', array( 'completed', 'cancelled', 'failed' ), true ) ) {
				return $current;
			}
			$job['revision'] = is_array( $current ) ? (int) $current['revision'] + 1 : 1;
			if ( $this->atomic->cas( self::OPTION, $raw, $job ) ) {
				return $job;
			}
		}
		throw new \RuntimeException( 'Unable to acquire scan job.' );
	}

	/** Acquires/renews an execution lease with CAS; no parallel commit owners. */
	public function lease( string $job_id ): ?array {
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$old = $this->get();
			if ( ! is_array( $old ) || $job_id !== ( $old['id'] ?? '' ) ) {
				return null;
			}
			if ( in_array( $old['phase'] ?? '', array( 'completed', 'cancelled', 'failed' ), true ) ) {
				return null;
			}
			if ( (int) ( $old['lease_until'] ?? 0 ) > time() ) {
				return null;
			}
			$new = $old;
			$new['lease_token'] = bin2hex( random_bytes( 16 ) );
			$new['lease_until'] = time() + 45;
			$new['lease_epoch'] = (int) ( $old['lease_epoch'] ?? 0 ) + 1;
			if ( $this->save( $old, $new ) ) {
				$new['revision'] = $old['revision'] + 1;
				return $new;
			}
		}
		return null;
	}

	public function release( array $job ): bool {
		$next = $job;
		$next['lease_token'] = '';
		$next['lease_until'] = 0;
		return $this->save( $job, $next );
	}

	/** Cancel only when there is no active worker and no publication reservation. */
	public function cancel( string $job_id ): bool {
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$old = $this->get();
			if ( ! is_array( $old ) || $job_id !== ( $old['id'] ?? '' ) ) {
				return false;
			}
			if ( in_array( $old['phase'], array( 'publishing', 'cleaning', 'cleaning_cancelled', 'cleaning_failed', 'completed', 'cancelled', 'failed' ), true )
				|| (int) ( $old['lease_until'] ?? 0 ) > time() ) {
				return false;
			}
			$new = $old;
			$new['phase'] = 'cleaning_cancelled';
			$new['lease_token'] = '';
			$new['lease_until'] = 0;
			if ( $this->save( $old, $new ) ) {
				return true;
			}
		}
		return false;
	}
}
