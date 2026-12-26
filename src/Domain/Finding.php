<?php
namespace Bigfoot\ContentHealth\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Finding {
	public const SEVERITY_INFO    = 'info';
	public const SEVERITY_WARNING = 'warning';
	public const SEVERITY_HIGH    = 'high';

	public int $post_id;
	public string $check_id;
	public string $severity;
	public string $title;
	public string $message;
	public array $context;

	public function __construct(
		int $post_id,
		string $check_id,
		string $severity,
		string $title,
		string $message,
		array $context = array()
	) {
		$this->post_id  = $post_id;
		$this->check_id = $check_id;
		$this->severity = $severity;
		$this->title    = $title;
		$this->message  = $message;
		$this->context  = $context;
	}

	public function identity(): string {
		$discriminator = isset( $this->context['url'] ) ? (string) $this->context['url'] : '';
		return hash( 'sha256', $this->post_id . ':' . $this->check_id . ':' . $discriminator );
	}

	/**
	 * Persist only language-neutral finding data.
	 * User-facing title/message are rebuilt for the active WordPress locale on read.
	 */
	public function to_array(): array {
		return array(
			'post_id'  => $this->post_id,
			'check_id' => $this->check_id,
			'severity' => $this->severity,
			'context'  => $this->context,
		);
	}

	public static function from_array( array $data ): self {
		$check_id = (string) ( $data['check_id'] ?? '' );
		$context  = is_array( $data['context'] ?? null ) ? $data['context'] : array();
		$copy     = self::localized_copy( $check_id, $context );

		return new self(
			(int) ( $data['post_id'] ?? 0 ),
			$check_id,
			(string) ( $data['severity'] ?? self::SEVERITY_INFO ),
			$copy['title'],
			$copy['message'],
			$context
		);
	}

	private static function localized_copy( string $check_id, array $context ): array {
		switch ( $check_id ) {
			case 'freshness':
				$months = max( 1, (int) ( $context['threshold_months'] ?? 24 ) );
				return array(
					'title'   => __( 'Content has not been updated recently', 'bigfoot-content-health' ),
					'message' => sprintf(
						/* translators: %d: number of months */
						__( 'This current content has not been modified for more than %d months. Review whether the information is still trustworthy.', 'bigfoot-content-health' ),
						$months
					),
				);

			case 'missing-alt-text':
				$count = max( 0, (int) ( $context['count'] ?? 0 ) );
				return array(
					'title'   => __( 'Image alt text needs review', 'bigfoot-content-health' ),
					'message' => sprintf(
						/* translators: %d: number of images */
						_n( '%d image has missing or empty alt text.', '%d images have missing or empty alt text.', $count, 'bigfoot-content-health' ),
						$count
					),
				);

			case 'redirect':
				$url      = (string) ( $context['url'] ?? '' );
				$code     = (int) ( $context['code'] ?? 0 );
				$location = (string) ( $context['location'] ?? '' );
				$is_https = 'http' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) )
					&& 'https' === strtolower( (string) wp_parse_url( $location, PHP_URL_SCHEME ) );
				return array(
					'title'   => $is_https ? __( 'Link redirects to HTTPS', 'bigfoot-content-health' ) : __( 'Link redirects', 'bigfoot-content-health' ),
					'message' => sprintf(
						/* translators: 1: URL, 2: HTTP status */
						__( '%1$s returns HTTP %2$d and redirects.', 'bigfoot-content-health' ),
						$url,
						$code
					),
				);

			case 'broken-link':
			case 'dead-pdf':
				$url  = (string) ( $context['url'] ?? '' );
				$code = (int) ( $context['code'] ?? 0 );
				return array(
					'title'   => 'dead-pdf' === $check_id ? __( 'PDF link is unavailable', 'bigfoot-content-health' ) : __( 'Link is unavailable', 'bigfoot-content-health' ),
					'message' => sprintf(
						/* translators: 1: URL, 2: HTTP status */
						__( '%1$s returns HTTP %2$d.', 'bigfoot-content-health' ),
						$url,
						$code
					),
				);

			case 'could-not-verify':
				$url  = (string) ( $context['url'] ?? '' );
				$code = (int) ( $context['code'] ?? 0 );
				$title = in_array( $code, array( 401, 403 ), true )
					? __( 'Link access is restricted', 'bigfoot-content-health' )
					: __( 'Link could not be verified', 'bigfoot-content-health' );
				$message = $code > 0
					? sprintf(
						/* translators: 1: URL, 2: HTTP status */
						__( '%1$s returned HTTP %2$d, so Bigfoot Content Health could not confirm that the link is broken.', 'bigfoot-content-health' ),
						$url,
						$code
					)
					: sprintf(
						/* translators: %s: URL */
						__( '%s could not be verified because the request failed or timed out.', 'bigfoot-content-health' ),
						$url
					);
				return array( 'title' => $title, 'message' => $message );
		}

		return array(
			'title'   => __( 'Content health finding', 'bigfoot-content-health' ),
			'message' => __( 'This finding requires editorial review.', 'bigfoot-content-health' ),
		);
	}
}
