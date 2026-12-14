<?php
/**
 * Translation helper (uses the catalog tool of Donate CZ in ../Donate-cz
 * or DCZ_CORE_DIR).
 *
 * Usage:
 *   php bin/i18n.php missing   Lists source strings without a cs_CZ translation.
 *   php bin/i18n.php compile   Compiles languages/*.po to .mo.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$dcz_root = dirname( __DIR__ );
$dcz_core = getenv( 'DCZ_CORE_DIR' );
$dcz_core = false !== $dcz_core && '' !== $dcz_core ? $dcz_core : dirname( $dcz_root ) . '/Donate-cz';
require $dcz_core . '/bin/src/class-i18n-catalog.php';

use DonateCZ\Dev\I18n_Catalog;

$dcz_domain = 'donate-cz-csob';
$dcz_po     = $dcz_root . '/languages/' . $dcz_domain . '-cs_CZ.po';
$dcz_cmd    = $argv[1] ?? '';

if ( 'missing' === $dcz_cmd ) {
	// The catalog tool reads the Donate CZ text domain: read copies with the domain swapped.
	$dcz_tmp = array();
	foreach ( array_merge( array( $dcz_root . '/' . $dcz_domain . '.php' ), glob( $dcz_root . '/includes/*.php' ) ) as $dcz_file ) {
		$dcz_copy = sys_get_temp_dir() . '/' . $dcz_domain . '-' . basename( $dcz_file );
		file_put_contents( $dcz_copy, str_replace( "'" . $dcz_domain . "'", "'donate-cz'", (string) file_get_contents( $dcz_file ) ) );
		$dcz_tmp[] = $dcz_copy;
	}
	$dcz_entries = I18n_Catalog::parse_po( (string) file_get_contents( $dcz_po ) );
	$dcz_missing = 0;
	foreach ( I18n_Catalog::extract( $dcz_tmp ) as $dcz_key => $dcz_entry ) {
		if ( ! isset( $dcz_entries[ $dcz_key ] ) || '' === implode( '', $dcz_entries[ $dcz_key ]['msgstr'] ) ) {
			++$dcz_missing;
			fwrite( STDOUT, 'msgid "' . addcslashes( $dcz_entry['msgid'], "\"\\\n" ) . "\"\nmsgstr \"\"\n\n" );
		}
	}
	array_map( 'unlink', $dcz_tmp );
	fwrite( STDERR, $dcz_missing . " missing translation(s).\n" );
	exit( $dcz_missing > 0 ? 1 : 0 );
}

if ( 'compile' === $dcz_cmd ) {
	file_put_contents( substr( $dcz_po, 0, -3 ) . '.mo', I18n_Catalog::compile_mo( I18n_Catalog::parse_po( (string) file_get_contents( $dcz_po ) ) ) );
	fwrite( STDOUT, 'Compiled ' . basename( $dcz_po, '.po' ) . ".mo\n" );
	exit( 0 );
}

fwrite( STDERR, "Usage: php bin/i18n.php missing|compile\n" );
exit( 2 );
