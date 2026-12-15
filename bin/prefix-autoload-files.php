<?php
/**
 * Give the scoped autoloader's "files" entries identifiers of their own.
 *
 * Composer marks an autoload file as loaded under md5(package name . ':' . path) in the process-wide
 * $GLOBALS['__composer_autoload_files']. The scoped dump in vendor-prefixed/ yields the same identifier as
 * any unprefixed copy of the same package, so when another plugin (or the dev vendor/) has already loaded
 * symfony/deprecation-contracts, the prefixed function.php is skipped and the scoped Guzzle fatals with
 * "Call to undefined function Inpost\VonHalsky\Vendor\trigger_deprecation()".
 *
 * Usage: php bin/prefix-autoload-files.php vendor-prefixed/composer
 */

declare(strict_types=1);

$dir = $argv[1] ?? null;
if ( $dir === null || ! is_dir( $dir ) ) {
	fwrite( STDERR, "usage: php bin/prefix-autoload-files.php <vendor-prefixed/composer>\n" );
	exit( 1 );
}

$filesPath = $dir . '/autoload_files.php';
if ( ! is_file( $filesPath ) ) {
	echo "prefix-autoload-files: no autoload_files.php, nothing to do\n";
	exit( 0 );
}

$files = require $filesPath;
$map   = array();
foreach ( array_keys( $files ) as $identifier ) {
	$map[ "'" . $identifier . "'" ] = "'" . md5( 'inpost-vonhalsky:' . $identifier ) . "'";
}

foreach ( array( $filesPath, $dir . '/autoload_static.php' ) as $path ) {
	file_put_contents( $path, strtr( file_get_contents( $path ), $map ) );
}

printf( "prefix-autoload-files: rewrote %d autoload file identifier%s\n", count( $map ), count( $map ) === 1 ? '' : 's' );
