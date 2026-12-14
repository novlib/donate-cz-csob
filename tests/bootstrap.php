<?php
/**
 * PHPUnit bootstrap: the tests run on the Donate CZ test support (no
 * WordPress), so a checkout of Donate CZ with its dev dependencies is
 * needed next to this repository (../Donate-cz) or in DCZ_CORE_DIR.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

$dcz_core = getenv( 'DCZ_CORE_DIR' );
$dcz_core = false !== $dcz_core && '' !== $dcz_core ? $dcz_core : dirname( __DIR__, 2 ) . '/Donate-cz';
if ( ! is_file( $dcz_core . '/tests/bootstrap.php' ) ) {
	fwrite( STDERR, "Donate CZ not found in {$dcz_core}: clone it next to this repository and run composer install there, or set DCZ_CORE_DIR.\n" );
	exit( 1 );
}
require $dcz_core . '/tests/bootstrap.php';

spl_autoload_register(
	static function ( string $class_name ): void {
		foreach ( array(
			'DonateCZ\Csob\\Tests\\Support\\' => '/support/',
			'DonateCZ\Csob\\'                 => '/../includes/',
		) as $prefix => $path ) {
			if ( str_starts_with( $class_name, $prefix ) ) {
				$file = __DIR__ . $path . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
				if ( is_file( $file ) ) {
					require $file;
				}
				return;
			}
		}
	}
);
