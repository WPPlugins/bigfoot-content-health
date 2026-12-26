<?php
namespace Bigfoot\ContentHealth\Admin;

use DateTimeImmutable;
use DateTimeZone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Localized equivalent for the admin UI.
 *
 * AdminMenu intentionally calls get_date_from_gmt() unqualified. Defining this
 * namespaced function keeps the existing call sites stable while ensuring that
 * weekday/month names, timezone and 12/24-hour formatting follow WordPress.
 */
function get_date_from_gmt( string $date_string, string $format = 'Y-m-d H:i:s' ): string {
	if ( '' === $date_string || '0000-00-00 00:00:00' === $date_string ) {
		return '';
	}

	try {
		$date = new DateTimeImmutable( $date_string, new DateTimeZone( 'UTC' ) );
	} catch ( \Exception $exception ) {
		return '';
	}

	return wp_date( $format, $date->getTimestamp(), wp_timezone() );
}
