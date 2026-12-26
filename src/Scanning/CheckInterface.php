<?php
namespace Bigfoot\ContentHealth\Scanning;

use Bigfoot\ContentHealth\Domain\Finding;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface CheckInterface {
	public function id(): string;

	public function label(): string;

	/**
	 * @return Finding[]
	 */
	public function inspect( WP_Post $post ): array;
}
