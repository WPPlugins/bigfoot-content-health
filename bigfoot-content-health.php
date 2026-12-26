<?php
/**
 * Plugin Name: Bigfoot Content Health
 * Plugin URI: https://gitlab.com/bigfoot-open-source/open-content-health
 * Description: Editorial accountability and content debt monitoring without synthetic SEO scores.
 * Version: 0.7.0
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * Author: iBigfoot
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: bigfoot-content-health
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'IBFBCH_VERSION', '0.7.0' );
define( 'IBFBCH_PLUGIN_FILE', __FILE__ );
define( 'IBFBCH_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

require_once IBFBCH_PLUGIN_DIR . 'src/Autoloader.php';
require_once IBFBCH_PLUGIN_DIR . 'src/Admin/functions.php';

Bigfoot\ContentHealth\Autoloader::register();

register_activation_hook(
	__FILE__,
	array( Bigfoot\ContentHealth\Infrastructure\Activator::class, 'activate' )
);

add_action(
	'plugins_loaded',
	static function (): void {
		$plugin = new Bigfoot\ContentHealth\Plugin();
		$plugin->boot();
	}
);
