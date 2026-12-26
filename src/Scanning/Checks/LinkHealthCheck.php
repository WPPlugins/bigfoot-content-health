<?php
namespace Bigfoot\ContentHealth\Scanning\Checks;

use Bigfoot\ContentHealth\Domain\Finding;
use Bigfoot\ContentHealth\Domain\PriorityPolicy;
use Bigfoot\ContentHealth\Scanning\CheckInterface;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LinkHealthCheck implements CheckInterface {
	private PriorityPolicy $priority;

	public function __construct( PriorityPolicy $priority ) {
		$this->priority = $priority;
	}

	public function id(): string {
		return 'link-health';
	}

	public function label(): string {
		return __( 'Link health', 'bigfoot-content-health' );
	}

	/**
	 * Keep extraction identical to the synchronous RC1 check.
	 * Batch execution iterates this plan without probing every URL in one request.
	 */
	public function urls( WP_Post $post ): array {
		return $this->extract_urls( $post->post_content );
	}

	public function inspect( WP_Post $post ): array {
		$findings = array();
		foreach ( $this->urls( $post ) as $url ) {
			$found = $this->finding_for_result( $post, $url, $this->probe( $url ) );
			if ( null !== $found ) {
				$findings[] = $found;
			}
		}
		return $findings;
	}

	/**
	 * One network operation; the coordinator checkpoints between HEAD and GET.
	 * @return array{await_get:bool,result:array|null}
	 */
	public function probe_head( string $url ): array {
		$head = $this->request( 'HEAD', $url );
		if ( is_wp_error( $head ) ) {
			return array( 'await_get' => false, 'result' => $this->network_result( $head ) );
		}
		if ( in_array( (int) wp_remote_retrieve_response_code( $head ), array( 403, 405 ), true ) ) {
			return array( 'await_get' => true, 'result' => null );
		}
		return array( 'await_get' => false, 'result' => $this->classify_response( $head ) );
	}

	public function probe_get( string $url ): array {
		$get = $this->request( 'GET', $url );
		return is_wp_error( $get ) ? $this->network_result( $get ) : $this->classify_response( $get );
	}

	/**
	 * Convert a completed network result with the exact RC1 finding semantics.
	 */
	public function finding_for_result( WP_Post $post, string $url, array $result ): ?Finding {
		$context = array(
			'url'      => $url,
			'code'     => (int) $result['code'],
			'location' => (string) $result['location'],
			'external' => $this->is_external( $url ),
			'reason'   => (string) $result['reason'],
		);

		if ( 'ok' === $result['classification'] ) {
			return null;
		}
		if ( 'redirect' === $result['classification'] ) {
			return new Finding(
				$post->ID,
				'redirect',
				$this->priority->for_finding( $post, 'redirect', $context ),
				$this->is_http_to_https( $url, (string) $result['location'] ) ? __( 'Link redirects to HTTPS', 'bigfoot-content-health' ) : __( 'Link redirects', 'bigfoot-content-health' ),
				sprintf(
					/* translators: 1: URL, 2: HTTP status */
					__( '%1$s returns HTTP %2$d and redirects.', 'bigfoot-content-health' ),
					$url,
					(int) $result['code']
				),
				$context
			);
		}
		if ( 'broken' === $result['classification'] ) {
			$type = $this->is_pdf( $url ) ? 'dead-pdf' : 'broken-link';
			return new Finding(
				$post->ID,
				$type,
				$this->priority->for_finding( $post, $type, $context ),
				'dead-pdf' === $type ? __( 'PDF link is unavailable', 'bigfoot-content-health' ) : __( 'Link is unavailable', 'bigfoot-content-health' ),
				sprintf(
					/* translators: 1: URL, 2: HTTP status */
					__( '%1$s returns HTTP %2$d.', 'bigfoot-content-health' ),
					$url,
					(int) $result['code']
				),
				$context
			);
		}

		return new Finding(
			$post->ID,
			'could-not-verify',
			$this->priority->for_finding( $post, 'could-not-verify', $context ),
			'access-restricted' === $result['classification'] ? __( 'Link access is restricted', 'bigfoot-content-health' ) : __( 'Link could not be verified', 'bigfoot-content-health' ),
			$this->verification_message( $url, $result ),
			$context
		);
	}

	private function verification_message( string $url, array $result ): string {
		$code = (int) $result['code'];
		if ( $code > 0 ) {
			return sprintf(
				/* translators: 1: URL, 2: HTTP status */
				__( '%1$s returned HTTP %2$d, so Bigfoot Content Health could not confirm that the link is broken.', 'bigfoot-content-health' ),
				$url,
				$code
			);
		}

		return sprintf(
			/* translators: %s: URL */
			__( '%s could not be verified because the request failed or timed out.', 'bigfoot-content-health' ),
			$url
		);
	}

	private function probe( string $url ): array {
		$head = $this->probe_head( $url );
		return $head['await_get'] ? $this->probe_get( $url ) : $head['result'];
	}

	private function request( string $method, string $url ) {
		$args = array(
			'timeout'     => 6,
			'redirection' => 0,
			'user-agent'  => 'Bigfoot Content Health/' . IBFBCH_VERSION,
			'method'      => $method,
		);
		if ( 'GET' === $method ) {
			$args['limit_response_size'] = 1;
		}
		return wp_safe_remote_request( $url, $args );
	}

	private function classify_response( array $response ): array {
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = (string) wp_remote_retrieve_header( $response, 'location' );

		if ( $code >= 200 && $code <= 299 ) {
			return $this->result( 'ok', $code, $location );
		}
		if ( in_array( $code, array( 301, 302, 307, 308 ), true ) ) {
			return $this->result( 'redirect', $code, $location );
		}
		if ( in_array( $code, array( 404, 410 ), true ) ) {
			return $this->result( 'broken', $code, $location );
		}
		if ( in_array( $code, array( 401, 403 ), true ) ) {
			return $this->result( 'access-restricted', $code, $location );
		}

		return $this->result( 'could-not-verify', $code, $location );
	}

	private function network_result( \WP_Error $error ): array {
		return array(
			'classification' => 'could-not-verify',
			'code'           => 0,
			'location'       => '',
			'reason'         => sanitize_key( $error->get_error_code() ),
		);
	}

	private function result( string $classification, int $code, string $location ): array {
		return array(
			'classification' => $classification,
			'code'           => $code,
			'location'       => $location,
			'reason'         => '',
		);
	}

	private function is_pdf( string $url ): bool {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '.pdf' === strtolower( substr( $path, -4 ) );
	}

	private function is_external( string $url ): bool {
		$link_host = $this->normalized_host( $url );
		$site_host = $this->normalized_host( home_url( '/' ) );
		return '' !== $link_host && '' !== $site_host && $link_host !== $site_host;
	}

	private function normalized_host( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	private function is_http_to_https( string $url, string $location ): bool {
		if ( '' === $location ) {
			return false;
		}
		return 'http' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) )
			&& 'https' === strtolower( (string) wp_parse_url( $location, PHP_URL_SCHEME ) );
	}

	private function extract_urls( string $content ): array {
		if ( ! preg_match_all( '/\bhref\s*=\s*(["\'])(https?:\/\/[^"\']+)\1/i', $content, $matches ) ) {
			return array();
		}

		$urls = array_map(
			static function ( string $url ): string {
				return html_entity_decode( $url, ENT_QUOTES );
			},
			$matches[2]
		);

		return array_values( array_unique( $urls ) );
	}
}
