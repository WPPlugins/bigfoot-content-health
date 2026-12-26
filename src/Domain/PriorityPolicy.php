<?php
namespace Bigfoot\ContentHealth\Domain;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PriorityPolicy {
	private ContentLifecycle $lifecycle;

	public function __construct( ContentLifecycle $lifecycle ) {
		$this->lifecycle = $lifecycle;
	}

	public function for_finding( WP_Post $post, string $finding_type, array $context = array() ): string {
		$state = $this->lifecycle->state_for( $post );

		if ( ContentLifecycle::CURRENT === $state ) {
			return $this->current_priority( $finding_type );
		}

		return $this->historical_priority( $finding_type, $context );
	}

	private function current_priority( string $finding_type ): string {
		$priorities = array(
			'broken-link'      => Finding::SEVERITY_HIGH,
			'dead-pdf'         => Finding::SEVERITY_HIGH,
			'missing-alt-text' => Finding::SEVERITY_WARNING,
			'freshness'        => Finding::SEVERITY_WARNING,
			'redirect'         => Finding::SEVERITY_INFO,
			'could-not-verify' => Finding::SEVERITY_INFO,
		);

		return $priorities[ $finding_type ] ?? Finding::SEVERITY_WARNING;
	}

	private function historical_priority( string $finding_type, array $context ): string {
		if ( 'broken-link' === $finding_type ) {
			return ! empty( $context['external'] ) ? Finding::SEVERITY_WARNING : Finding::SEVERITY_HIGH;
		}

		$priorities = array(
			'dead-pdf'         => Finding::SEVERITY_WARNING,
			'missing-alt-text' => Finding::SEVERITY_WARNING,
			'redirect'         => Finding::SEVERITY_INFO,
			'could-not-verify' => Finding::SEVERITY_INFO,
			'freshness'        => Finding::SEVERITY_WARNING,
		);

		return $priorities[ $finding_type ] ?? Finding::SEVERITY_WARNING;
	}
}
