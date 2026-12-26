<?php
namespace Bigfoot\ContentHealth\Scanning\Checks;

use Bigfoot\ContentHealth\Domain\ContentLifecycle;
use Bigfoot\ContentHealth\Domain\Finding;
use Bigfoot\ContentHealth\Domain\PriorityPolicy;
use Bigfoot\ContentHealth\Scanning\CheckInterface;
use DateTimeImmutable;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FreshnessCheck implements CheckInterface {
	private const DEFAULT_MONTHS = 24;

	private ContentLifecycle $lifecycle;
	private PriorityPolicy $priority;
	private ?string $reference_time_utc = null;

	public function __construct( ContentLifecycle $lifecycle, PriorityPolicy $priority ) {
		$this->lifecycle = $lifecycle;
		$this->priority  = $priority;
	}

	/**
	 * A multi-request scan must evaluate the same freshness threshold
	 * throughout the job, even if the wall clock advances.
	 */
	public function set_reference_time( ?string $utc ): void {
		$this->reference_time_utc = $utc;
	}

	public function id(): string {
		return 'freshness';
	}

	public function label(): string {
		return __( 'Freshness', 'bigfoot-content-health' );
	}

	public function inspect( WP_Post $post ): array {
		if ( ContentLifecycle::HISTORICAL === $this->lifecycle->state_for( $post ) ) {
			return array();
		}

		$months   = max( 1, (int) get_option( 'ibfbch_freshness_months', self::DEFAULT_MONTHS ) );
		$modified = new DateTimeImmutable( $post->post_modified_gmt . ' UTC' );
		$reference = null === $this->reference_time_utc
			? new DateTimeImmutable( 'now', wp_timezone() )
			: ( new DateTimeImmutable( $this->reference_time_utc . ' UTC' ) )->setTimezone( wp_timezone() );
		$cutoff = $reference->modify( '-' . $months . ' months' );

		if ( $modified >= $cutoff ) {
			return array();
		}

		return array(
			new Finding(
				$post->ID,
				$this->id(),
				$this->priority->for_finding( $post, $this->id() ),
				__( 'Content has not been updated recently', 'bigfoot-content-health' ),
				sprintf(
					/* translators: %d: number of months */
					__( 'This current content has not been modified for more than %d months. Review whether the information is still trustworthy.', 'bigfoot-content-health' ),
					$months
				),
				array(
					'modified_gmt'     => $post->post_modified_gmt,
					'threshold_months' => $months,
				)
			)
		);
	}
}
