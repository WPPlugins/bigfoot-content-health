<?php
namespace Bigfoot\ContentHealth\Scanning;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CheckRegistry {
	/** @var array<string, CheckInterface> */
	private array $checks = array();

	public function register( CheckInterface $check ): void {
		$this->checks[ $check->id() ] = $check;
	}

	/**
	 * @return CheckInterface[]
	 */
	public function all(): array {
		return array_values( $this->checks );
	}

	public function label_for( string $id ): string {
		return isset( $this->checks[ $id ] ) ? $this->checks[ $id ]->label() : $id;
	}
}
