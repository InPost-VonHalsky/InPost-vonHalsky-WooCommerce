<?php
/**
 * Strip require-dev package metadata that leaks into
 * vendor-prefixed/composer/{installed.json,installed.php}.
 *
 * PHP-Scoper's add-prefix step copies these two files straight from the project's own
 * vendor/composer/ (see the second Finder in scoper.inc.php), which `composer install`
 * populated including every require-dev package — humbug/php-scoper is itself one, so a
 * --no-dev install can never be the source we scope from. The later
 * `composer dump-autoload --no-dev --working-dir=vendor-prefixed` step only skips
 * autoload-dev *rules*; it does not rewrite the already-copied installed.json/installed.php,
 * so dev tooling names and versions (phpunit, mockery, phpstan, wpcs, php-scoper...) would
 * otherwise ship inside the plugin archive as inert but disclosive metadata.
 *
 * This trims both files down to the packages actually vendored under vendor-prefixed/,
 * using each file's own dev-package bookkeeping as the source of truth, without touching
 * the __DIR__-relative install_path expressions the scoped autoloader depends on.
 *
 * Usage: php bin/filter-vendor-metadata.php vendor-prefixed/composer
 */

declare(strict_types=1);

/**
 * Walk the generated installed.php `versions` array and return the names of every entry
 * (real packages and the virtual names dev-only packages `replace`, e.g. hamcrest's old
 * abandoned package names) flagged `'dev_requirement' => true`.
 */
function find_dev_entry_names( string $source ): array {
	$marker = "'versions' => array(";
	$pos    = strpos( $source, $marker );
	if ( $pos === false ) {
		throw new RuntimeException( 'could not locate the versions array in installed.php' );
	}

	$length = strlen( $source );
	$i      = $pos + strlen( $marker ); // Just past the array's opening '('.
	$depth  = 1;
	$names  = array();

	while ( $depth > 0 ) {
		if ( $i >= $length ) {
			throw new RuntimeException( 'unbalanced parens while scanning versions array' );
		}
		if ( $source[ $i ] === ')' ) {
			--$depth;
			++$i;
			continue;
		}
		if ( $source[ $i ] === ',' || $source[ $i ] === ' ' ) {
			++$i;
			continue;
		}
		if ( $source[ $i ] !== "'" ) {
			throw new RuntimeException( "unexpected character '{$source[ $i ]}' while scanning versions array at offset {$i}" );
		}

		// Package names never contain a literal quote, so the next one closes the key.
		$keyEnd = strpos( $source, "'", $i + 1 );
		$name   = substr( $source, $i + 1, $keyEnd - $i - 1 );

		$arrayOpen  = strpos( $source, '(', $keyEnd );
		$entryDepth = 0;
		for ( $j = $arrayOpen; $j < $length; $j++ ) {
			if ( $source[ $j ] === '(' ) {
				++$entryDepth;
			} elseif ( $source[ $j ] === ')' ) {
				--$entryDepth;
				if ( $entryDepth === 0 ) {
					break;
				}
			}
		}

		$entryText = substr( $source, $i, $j + 1 - $i );
		if ( strpos( $entryText, "'dev_requirement' => \\true" ) !== false ) {
			$names[] = $name;
		}

		$i = $j + 1;
	}

	return $names;
}

/**
 * Remove one `'name' => array(...),` entry from the generated installed.php `versions`
 * array, matching parens by depth so the __DIR__-relative install_path expressions inside
 * untouched entries are never disturbed by a text search-and-replace.
 */
function remove_versions_entry( string $source, string $name ): string {
	$needle = "'" . addcslashes( $name, "'\\" ) . "' => array(";
	$start  = strpos( $source, $needle );
	if ( $start === false ) {
		return $source; // Already absent (e.g. re-run on an already-filtered file).
	}

	$open   = $start + strlen( $needle ) - 1; // Position of the opening '(' of 'array('.
	$depth  = 0;
	$length = strlen( $source );
	for ( $i = $open; $i < $length; $i++ ) {
		if ( $source[ $i ] === '(' ) {
			++$depth;
		} elseif ( $source[ $i ] === ')' ) {
			--$depth;
			if ( $depth === 0 ) {
				$end = $i + 1;
				if ( $end < $length && $source[ $end ] === ',' ) {
					++$end; // Consume the trailing comma so array syntax stays valid.
				}
				return substr( $source, 0, $start ) . substr( $source, $end );
			}
		}
	}

	throw new RuntimeException( "unbalanced parens while removing '{$name}' from installed.php" );
}

$dir = $argv[1] ?? null;
if ( $dir === null || ! is_dir( $dir ) ) {
	fwrite( STDERR, "usage: filter-vendor-metadata.php <vendor-prefixed/composer-dir>\n" );
	exit( 1 );
}

$jsonPath = $dir . '/installed.json';
$phpPath  = $dir . '/installed.php';

$json       = json_decode( file_get_contents( $jsonPath ), true, 512, JSON_THROW_ON_ERROR );
$devNameSet = array_flip( $json['dev-package-names'] ?? array() );

$json['packages'] = array_values(
	array_filter(
		$json['packages'],
		static fn( array $package ): bool => ! isset( $devNameSet[ $package['name'] ] )
	)
);
$json['dev-package-names'] = array();
$json['dev']               = false;

file_put_contents(
	$jsonPath,
	json_encode( $json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n"
);

$phpSource     = file_get_contents( $phpPath );
$devEntryNames = find_dev_entry_names( $phpSource );
foreach ( $devEntryNames as $name ) {
	$phpSource = remove_versions_entry( $phpSource, $name );
}
$phpSource = str_replace( "'dev' => \\true)", "'dev' => \\false)", $phpSource );
file_put_contents( $phpPath, $phpSource );

printf(
	"filter-vendor-metadata: removed %d dev package entr%s from installed.json, %d from installed.php\n",
	count( $devNameSet ),
	count( $devNameSet ) === 1 ? 'y' : 'ies',
	count( $devEntryNames )
);
