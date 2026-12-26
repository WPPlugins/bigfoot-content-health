<?php
namespace Bigfoot\ContentHealth\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FindingStatus {
	public const OPEN     = 'open';
	public const ACCEPTED = 'accepted';
	public const RESOLVED = 'resolved';

	public static function is_valid( string $status ): bool {
		return in_array( $status, array( self::OPEN, self::ACCEPTED, self::RESOLVED ), true );
	}
}
