<?php
/**
 * Plugin Name:       Donate CZ – ČSOB
 * Plugin URI:        https://github.com/novlib/donate-cz-csob
 * Description:       ČSOB payment gateway for Donate CZ: card payments, monthly donations with OneClick.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Requires Plugins:  donate-cz
 * Author:            Libor Novotny
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       donate-cz-csob
 * Domain Path:       /languages
 * Update URI:        https://github.com/novlib/donate-cz-csob
 *
 * @package DonateCZ
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'DCZ_CSOB_VERSION' ) ) {
	return;
}

define( 'DCZ_CSOB_VERSION', '1.0.0' );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'DonateCZ\Csob\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$file = __DIR__ . '/includes/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

add_action( 'dcz_gateways', array( 'DonateCZ\Csob\\Addon', 'register' ), 10, 2 );

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'donate-cz-csob', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

add_action(
	'admin_notices',
	static function (): void {
		if ( class_exists( 'DonateCZ\\Addons\\GatewayContext' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Donate CZ – ČSOB needs the Donate CZ plugin, version 1.0.8 or newer. Install or update Donate CZ, otherwise the gateway does not work.', 'donate-cz-csob' ) . '</p></div>';
	}
);
