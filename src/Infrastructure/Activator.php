<?php
namespace Bigfoot\ContentHealth\Infrastructure;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Activator {
	public static function activate(): void {
		self::maybe_upgrade();
		if ( false === get_option( 'ibfbch_freshness_months', false ) ) {
			add_option( 'ibfbch_freshness_months', 24 );
		}
		// FindingRepository owns the legacy Build 2 snapshot migration.
	}

	/**
	 * Do not reset a future #11 schema marker. Snapshot migration is verified
	 * by PublishedSnapshotRepository during Plugin::boot() before this update.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( 'ibfbch_schema_version', 0 ) < 4 ) {
			update_option( 'ibfbch_schema_version', '4', false );
		}
	}
}
