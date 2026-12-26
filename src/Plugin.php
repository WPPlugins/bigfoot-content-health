<?php
namespace Bigfoot\ContentHealth;

use Bigfoot\ContentHealth\Admin\AdminMenu;
use Bigfoot\ContentHealth\Domain\ContentLifecycle;
use Bigfoot\ContentHealth\Domain\PriorityPolicy;
use Bigfoot\ContentHealth\Infrastructure\Activator;
use Bigfoot\ContentHealth\Infrastructure\AtomicOptionRepository;
use Bigfoot\ContentHealth\Infrastructure\PublishedSnapshotRepository;
use Bigfoot\ContentHealth\Infrastructure\ScanJobRepository;
use Bigfoot\ContentHealth\Infrastructure\ScanStageRepository;
use Bigfoot\ContentHealth\Infrastructure\FindingRepository;
use Bigfoot\ContentHealth\Infrastructure\ReviewRepository;
use Bigfoot\ContentHealth\Infrastructure\ScanStateRepository;
use Bigfoot\ContentHealth\Scanning\CheckRegistry;
use Bigfoot\ContentHealth\Scanning\Checks\FreshnessCheck;
use Bigfoot\ContentHealth\Scanning\Checks\LinkHealthCheck;
use Bigfoot\ContentHealth\Scanning\Checks\MissingAltTextCheck;
use Bigfoot\ContentHealth\Scanning\ScanCoordinator;
use Bigfoot\ContentHealth\Scanning\ScanPublisher;
use Bigfoot\ContentHealth\Scanning\ScanService;
use Bigfoot\ContentHealth\Scanning\Scanner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {
	public function boot(): void {
		if ( ! is_admin() ) {
			return;
		}

		$lifecycle = new ContentLifecycle();
		$priority  = new PriorityPolicy( $lifecycle );
		$registry  = new CheckRegistry();
		$registry->register( new FreshnessCheck( $lifecycle, $priority ) );
		$registry->register( new MissingAltTextCheck( $priority ) );
		$registry->register( new LinkHealthCheck( $priority ) );

		$scanner = new Scanner( $registry );
		$atomic = new AtomicOptionRepository();
		$findings = new FindingRepository();
		$snapshot = new PublishedSnapshotRepository( $atomic );
		$snapshot->ensure();
		Activator::maybe_upgrade();
		// From this point the published snapshot is authoritative. Legacy options
		// are retained for deliberate rollback preparation, never live dual-writes.
		$findings = new FindingRepository( $snapshot );
		$reviews = new ReviewRepository();
		$scan_state = new ScanStateRepository( $snapshot );
		$scan_service = new ScanService( $scanner, $findings, $scan_state );
		$coordinator = new ScanCoordinator(
			$scanner,
			new ScanJobRepository( $atomic ),
			new ScanStageRepository(),
			new ScanPublisher( $snapshot )
		);

		if ( is_admin() ) {
			( new AdminMenu( $scanner, $findings, $reviews, $scan_state, $scan_service, $lifecycle, $registry, $coordinator ) )->register();
		}
	}
}
