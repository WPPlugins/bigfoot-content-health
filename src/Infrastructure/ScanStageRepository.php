<?php
namespace Bigfoot\ContentHealth\Infrastructure;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Persist bounded, immutable per-job manifest/result chunks in non-autoloaded options. */
final class ScanStageRepository {
	private const PREFIX = 'ibfbch_scan_stage_';
	private const MAX_BYTES = 262144;

	private function name( string $job_id, string $kind, int $index ): string {
		return self::PREFIX . preg_replace( '/[^a-f0-9]/', '', strtolower( $job_id ) ) . '_' . $kind . '_' . $index;
	}

	public function put( string $job_id, string $kind, int $index, array $payload ): bool {
		if ( ! in_array( $kind, array( 'manifest', 'result' ), true ) || $index < 0 ) {
			return false;
		}
		$encoded = wp_json_encode( $payload );
		if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_BYTES ) {
			return false;
		}
		$name = $this->name( $job_id, $kind, $index );
		// Never replace a committed stage chunk with different data.
		if ( add_option( $name, $encoded, '', false ) ) {
			return true;
		}
		return get_option( $name ) === $encoded;
	}

	public function get( string $job_id, string $kind, int $index ): ?array {
		if ( ! in_array( $kind, array( 'manifest', 'result' ), true ) || $index < 0 ) {
			return null;
		}
		$raw = get_option( $this->name( $job_id, $kind, $index ), false );
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Remove at most $budget chunks by exact, hex-validated job-stage prefix.
	 * Includes orphan chunks that were written before a lost checkpoint CAS.
	 */
	public function cleanup_id( string $stage_id, int $budget = 48 ): bool {
		global $wpdb;
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $stage_id ) ) {
			throw new \RuntimeException( 'Invalid stage id.' );
		}
		$prefix = self::PREFIX . $stage_id . '_';
		$limit = min( 64, max( 1, $budget ) );
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name ASC LIMIT %d",
				$wpdb->esc_like( $prefix ) . '%', $limit
			)
		);
		foreach ( $names as $name ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				delete_option( $name );
			}
		}
		// Probe again after cleanup, because exactly $limit rows can remain.
		return ! $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1",
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
	}

	/** Bounded explicit cleanup; no CRON and no unrelated options. */
	public function cleanup( string $job_id, int $manifest_chunks, int $result_chunks, int $offset = 0, int $budget = 64 ): int {
		$total = $manifest_chunks + $result_chunks;
		$stop = min( $total, $offset + max( 1, $budget ) );
		for ( $i = $offset; $i < $stop; $i++ ) {
			$kind = $i < $manifest_chunks ? 'manifest' : 'result';
			$index = $i < $manifest_chunks ? $i : $i - $manifest_chunks;
			delete_option( $this->name( $job_id, $kind, $index ) );
		}
		return $stop;
	}
}
