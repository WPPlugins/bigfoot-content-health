<?php
namespace Bigfoot\ContentHealth\Domain;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ContentLifecycle {
	public const CURRENT    = 'current';
	public const HISTORICAL = 'historical';

	public function state_for( WP_Post $post ): string {
		$stored = get_post_meta( $post->ID, 'ibfbch_content_state', true );
		if ( in_array( $stored, array( self::CURRENT, self::HISTORICAL ), true ) ) {
			return $stored;
		}

		return 'page' === $post->post_type ? self::CURRENT : self::HISTORICAL;
	}

	public function label( string $state ): string {
		return self::CURRENT === $state
			? __( 'Current', 'bigfoot-content-health' )
			: __( 'Historical', 'bigfoot-content-health' );
	}
}
