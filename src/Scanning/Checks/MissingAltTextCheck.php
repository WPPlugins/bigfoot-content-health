<?php
namespace Bigfoot\ContentHealth\Scanning\Checks;

use Bigfoot\ContentHealth\Domain\Finding;
use Bigfoot\ContentHealth\Domain\PriorityPolicy;
use Bigfoot\ContentHealth\Scanning\CheckInterface;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MissingAltTextCheck implements CheckInterface {
	private PriorityPolicy $priority;

	public function __construct( PriorityPolicy $priority ) {
		$this->priority = $priority;
	}

	public function id(): string {
		return 'missing-alt-text';
	}

	public function label(): string {
		return __( 'Missing alt text', 'bigfoot-content-health' );
	}

	public function inspect( WP_Post $post ): array {
		if ( false === stripos( $post->post_content, '<img' ) ) {
			return array();
		}

		preg_match_all( '/<img\b[^>]*>/i', $post->post_content, $matches );
		$count = 0;

		foreach ( $matches[0] as $tag ) {
			if ( ! preg_match( '/\balt\s*=\s*(["\'])(.*?)\1/i', $tag, $alt ) || '' === trim( html_entity_decode( $alt[2], ENT_QUOTES ) ) ) {
				$count++;
			}
		}

		if ( 0 === $count ) {
			return array();
		}

		return array(
			new Finding(
				$post->ID,
				$this->id(),
				$this->priority->for_finding( $post, $this->id() ),
				__( 'Image alt text needs review', 'bigfoot-content-health' ),
				sprintf(
					/* translators: %d: number of images */
					_n( '%d image has missing or empty alt text.', '%d images have missing or empty alt text.', $count, 'bigfoot-content-health' ),
					$count
				),
				array( 'count' => $count )
			)
		);
	}
}
