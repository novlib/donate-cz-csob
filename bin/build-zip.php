<?php
/**
 * Builds the production ZIP (donate-cz-csob/ inside) from an allow-list.
 *
 * Usage: php bin/build-zip.php [output.zip]
 * Default output: build/donate-cz-csob-<version>.zip
 *
 * @package DonateCZ
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$dcz_root = dirname( __DIR__ );
$dcz_slug = 'donate-cz-csob';
preg_match( '/^ \* Version:\s+(\S+)$/m', (string) file_get_contents( $dcz_root . '/' . $dcz_slug . '.php' ), $dcz_match );
$dcz_version = $dcz_match[1] ?? '';
if ( 1 !== preg_match( '/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/D', $dcz_version ) ) {
	fwrite( STDERR, "ERROR: cannot read the plugin version.\n" );
	exit( 1 );
}
$dcz_output = $argv[1] ?? $dcz_root . '/build/' . $dcz_slug . '-' . $dcz_version . '.zip';
if ( ! is_dir( dirname( $dcz_output ) ) ) {
	mkdir( dirname( $dcz_output ), 0755, true );
}

// Production files only: the plugin file, includes/, languages/, the licence.
$dcz_files = array( $dcz_slug . '.php', 'index.php', 'LICENSE' );
foreach ( array( 'includes', 'languages' ) as $dcz_dir ) {
	$dcz_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dcz_root . '/' . $dcz_dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $dcz_it as $dcz_file ) {
		if ( $dcz_file instanceof SplFileInfo && in_array( $dcz_file->getExtension(), array( 'php', 'po', 'mo', 'pub' ), true ) ) {
			$dcz_files[] = str_replace( '\\', '/', substr( $dcz_file->getPathname(), strlen( $dcz_root ) + 1 ) );
		}
	}
}
sort( $dcz_files );

$dcz_zip = new ZipArchive();
if ( true !== $dcz_zip->open( $dcz_output, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	fwrite( STDERR, "ERROR: cannot write {$dcz_output}\n" );
	exit( 1 );
}
foreach ( $dcz_files as $dcz_file ) {
	$dcz_zip->addFile( $dcz_root . '/' . $dcz_file, $dcz_slug . '/' . $dcz_file );
	fwrite( STDOUT, '  ' . $dcz_slug . '/' . $dcz_file . "\n" );
}
$dcz_zip->close();
fwrite( STDOUT, sprintf( "OK: %s (%d files, sha256 %s)\n", $dcz_output, count( $dcz_files ), hash_file( 'sha256', $dcz_output ) ) );
