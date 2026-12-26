<?php
namespace Bigfoot\ContentHealth\Infrastructure;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReviewRepository {
	private const META_REVIEWED_AT = 'ibfbch_reviewed_at';

	public function reviewed_at( int $post_id ): string {
		return (string) get_post_meta( $post_id, self::META_REVIEWED_AT, true );
	}

	public function mark_reviewed( int $post_id ): void {
		update_post_meta( $post_id, self::META_REVIEWED_AT, current_time( 'mysql', true ) );
	}
}
