<?php
namespace Bigfoot\ContentHealth\Scanning;

use Bigfoot\ContentHealth\Domain\Finding;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Scanner {
	private CheckRegistry $registry;

	public function __construct( CheckRegistry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * @return Finding[]
	 */
	public function scan_post( WP_Post $post ): array {
		$findings = array();

		foreach ( $this->registry->all() as $check ) {
			$findings = array_merge( $findings, $check->inspect( $post ) );
		}

		return $findings;
	}

	/**
	 * A bounded, deterministic keyset scan over published page/post IDs.
	 * It does not instantiate or load the entire inventory.
	 */
	public function ids_after( int $after, int $high_water, int $limit = 250 ): array {
		global $wpdb;
		$limit = min( 250, max( 1, $limit ) );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND ID <= %d AND post_status = 'publish' AND post_type IN ('post', 'page') ORDER BY ID ASC LIMIT %d",
			$after, $high_water, $limit
		) ) );
	}

	public function max_post_id(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID), 0) FROM {$wpdb->posts}" );
	}

	/** The content and relevant check configuration at the point of observation. */
	public function fingerprint( WP_Post $post ): string {
		return hash( 'sha256', wp_json_encode( array(
			'post_id'      => (int) $post->ID,
			'post_type'    => (string) $post->post_type,
			'post_status'  => (string) $post->post_status,
			'modified_gmt' => (string) $post->post_modified_gmt,
			'content'      => (string) $post->post_content,
			'lifecycle'    => (string) get_post_meta( $post->ID, 'ibfbch_content_state', true ),
			'months'       => (int) get_option( 'ibfbch_freshness_months', 24 ),
		) ) );
	}

	public function local_findings( WP_Post $post, ?string $reference_time_utc = null ): array {
		$found = array();
		foreach ( $this->registry->all() as $check ) {
			if ( $check instanceof \Bigfoot\ContentHealth\Scanning\Checks\LinkHealthCheck ) {
				continue;
			}
			if ( $check instanceof \Bigfoot\ContentHealth\Scanning\Checks\FreshnessCheck ) {
				$check->set_reference_time( $reference_time_utc );
			}
			$found = array_merge( $found, $check->inspect( $post ) );
			if ( $check instanceof \Bigfoot\ContentHealth\Scanning\Checks\FreshnessCheck ) {
				$check->set_reference_time( null );
			}
		}
		return $found;
	}

	public function link_check(): \Bigfoot\ContentHealth\Scanning\Checks\LinkHealthCheck {
		foreach ( $this->registry->all() as $check ) {
			if ( $check instanceof \Bigfoot\ContentHealth\Scanning\Checks\LinkHealthCheck ) {
				return $check;
			}
		}
		throw new \RuntimeException( 'Link check not registered.' );
	}

	/**
	 * @return WP_Post[]
	 */
	public function inventory(): array {
		return get_posts(
			array(
				'post_type'      => array( 'post', 'page' ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
	}

	/**
	 * @return Finding[]
	 */
	public function scan_all(): array {
		$findings = array();
		foreach ( $this->inventory() as $post ) {
			$findings = array_merge( $findings, $this->scan_post( $post ) );
		}

		return $findings;
	}
}
