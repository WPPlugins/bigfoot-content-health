<?php
namespace Bigfoot\ContentHealth\Infrastructure;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ScanStateRepository {
	private const OPTION_LAST_SCAN = 'ibfbch_last_scan_at';
	private ?PublishedSnapshotRepository $snapshot;

	public function __construct( ?PublishedSnapshotRepository $snapshot = null ) {
		$this->snapshot = $snapshot;
	}

	public function last_scan_at(): string {
		return null !== $this->snapshot
			? (string) ( $this->snapshot->get()['completed_at'] ?? '' )
			: (string) get_option( self::OPTION_LAST_SCAN, '' );
	}

	public function mark_scanned(): void {
		if ( null !== $this->snapshot ) {
			throw new \RuntimeException( 'Last Scan is published atomically with findings.' );
		}
		update_option( self::OPTION_LAST_SCAN, current_time( 'mysql', true ), false );
	}
}
