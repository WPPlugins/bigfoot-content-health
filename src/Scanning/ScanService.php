<?php
namespace Bigfoot\ContentHealth\Scanning;

use Bigfoot\ContentHealth\Infrastructure\FindingRepository;
use Bigfoot\ContentHealth\Infrastructure\ScanStateRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ScanService {
	private Scanner $scanner;
	private FindingRepository $findings;
	private ScanStateRepository $state;

	public function __construct( Scanner $scanner, FindingRepository $findings, ScanStateRepository $state ) {
		$this->scanner  = $scanner;
		$this->findings = $findings;
		$this->state    = $state;
	}

	public function run(): int {
		$findings = $this->scanner->scan_all();
		$this->findings->reconcile( $findings );
		$this->state->mark_scanned();

		return count( $this->findings->active() );
	}
}
