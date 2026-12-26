<?php
namespace Bigfoot\ContentHealth\Infrastructure;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An options-table compare-and-swap boundary. All correctness-sensitive reads
 * bypass the WordPress options cache; committed writes invalidate its entries.
 */
final class AtomicOptionRepository {
	public function raw( string $name ): ?string {
		global $wpdb;
		$value = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name )
		);
		return null === $value ? null : (string) $value;
	}

	public function read( string $name ): ?array {
		$raw = $this->raw( $name );
		if ( null === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Atomic insert or exact byte comparison, not a get_option()/update_option()
	 * read-modify-write sequence. Returns false for a lost race or DB error.
	 */
	public function cas( string $name, ?string $old_raw, array $replacement ): bool {
		global $wpdb;
		$encoded = wp_json_encode( $replacement );
		if ( ! is_string( $encoded ) ) {
			return false;
		}
		if ( null === $old_raw ) {
			/*
			 * CON-01: add_option() uses an INSERT ... ON DUPLICATE KEY UPDATE
			 * path in supported WordPress versions. A concurrent losing
			 * caller may report success without owning the persisted row.
			 *
			 * Use a plain unique-key INSERT. The options.option_name unique
			 * index guarantees exactly one inserted row; affected_rows === 1
			 * is the sole successful first-write CAS outcome.
			 *
			 * Suppress only the expected duplicate-key database notice,
			 * while retaining false/0 as a lost race or storage failure.
			 * Do not use INSERT IGNORE or a post-insert cached get_option().
			 */
			$previous_suppression = $wpdb->suppress_errors( true );
			try {
				$inserted = $wpdb->query(
					$wpdb->prepare(
						"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
						$name,
						$encoded,
						'no'
					)
				);
			} finally {
				$wpdb->suppress_errors( $previous_suppression );
			}
			$success = 1 === $inserted;
			// Invalidate negative-cache entries after both winning and losing
			// attempts; the authoritative state is always read via SQL.
			wp_cache_delete( 'notoptions', 'options' );
		} else {
			$success = 1 === $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s",
					$encoded,
					$name,
					$old_raw
				)
			);
		}
		if ( $success ) {
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
		return (bool) $success;
	}

	public function remove( string $name ): bool {
		return delete_option( $name );
	}
}
