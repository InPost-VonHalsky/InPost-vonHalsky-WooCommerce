<?php
/**
 * Dependency-free guard against a partially-translated en_US catalogue.
 *
 * Run with:  php tests/i18n-test.php
 *
 * Admin UI source strings are written in Polish (see src/I18n/Loader.php) and translated into English via
 * the compiled .mo — so a WordPress install running en_US silently shows Polish for any msgid that is
 * missing or left empty in languages/inpost-vonhalsky-en_US.po. gettext's own fallback for an *empty*
 * msgstr is the original msgid, so an empty translation fails exactly the same way a missing one does; both
 * are caught here.
 *
 * Requires neither Composer, PHPUnit nor WordPress, in the same spirit as tests/pure-tests.php: it reads the
 * .pot for the current list of source strings and a small standalone GNU MO reader for the compiled
 * translations, then cross-checks the two rather than trusting either file in isolation. A .pot regenerated
 * after the last `msgfmt` run (source strings added/changed without re-translating) is exactly the kind of
 * drift this is meant to catch.
 *
 * The .pot itself can fall behind the source, too: a string added in src/ without regenerating the catalogue
 * (`composer pot`) never reaches the .pot, so the check above cannot see it. The plugin's PHP is therefore
 * also scanned with the PHP tokenizer for every translation call with the `inpost-vonhalsky` text domain, and
 * each string literal it passes must be a .pot entry.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

$plugin_dir = dirname( __DIR__ );
$lang_dir   = $plugin_dir . '/languages/';
$pot_file   = $lang_dir . 'inpost-vonhalsky.pot';
$mo_file    = $lang_dir . 'inpost-vonhalsky-en_US.mo';

$pass = 0;
$fail = 0;

function ok( string $label, bool $cond ): void {
	global $pass, $fail;
	if ( $cond ) {
		++$pass;
	} else {
		++$fail;
		printf( "  FAIL %s\n", $label );
	}
}

/**
 * Decode a single PO/POT escaped string body (already stripped of its surrounding quotes).
 */
function decode_po_string( string $s ): string {
	return preg_replace_callback(
		'/\\\\(.)/',
		static function ( array $m ): string {
			return match ( $m[1] ) {
				'n'     => "\n",
				't'     => "\t",
				'r'     => "\r",
				'"'     => '"',
				'\\'    => '\\',
				default => $m[1],
			};
		},
		$s
	);
}

/**
 * Pull one keyword's value (e.g. "msgid", "msgid_plural") out of a PO entry block, joining its possibly
 * multi-line quoted continuation into a single decoded string. Returns null if the keyword is absent.
 */
function extract_po_keyword( string $block, string $keyword ): ?string {
	if ( ! preg_match( '/^' . preg_quote( $keyword, '/' ) . '\s+((?:"(?:[^"\\\\]|\\\\.)*"\s*)+)/m', $block, $m ) ) {
		return null;
	}

	preg_match_all( '/"((?:[^"\\\\]|\\\\.)*)"/', $m[1], $parts );

	return decode_po_string( implode( '', $parts[1] ) );
}

/**
 * @return array<int, array{msgid: string, msgid_plural: ?string, msgctxt: ?string}>
 */
function parse_pot_entries( string $content ): array {
	$content = str_replace( "\r\n", "\n", $content );
	$blocks  = preg_split( "/\n\s*\n/", $content );

	$entries = array();

	foreach ( $blocks as $block ) {
		$msgid = extract_po_keyword( $block, 'msgid' );

		if ( null === $msgid || '' === $msgid ) {
			continue; // No msgid in this block, or it is the header entry (empty msgid).
		}

		$entries[] = array(
			'msgid'        => $msgid,
			'msgid_plural' => extract_po_keyword( $block, 'msgid_plural' ),
			'msgctxt'      => extract_po_keyword( $block, 'msgctxt' ),
		);
	}

	return $entries;
}

/**
 * Minimal GNU MO reader: no ext-gettext dependency, just the documented binary layout (magic, header, then
 * two parallel (length, offset) tables for the original and translated strings).
 *
 * @return array{strings: array<string, list<string>>, header: string}
 */
function read_mo_file( string $path ): array {
	$data = file_get_contents( $path );

	if ( false === $data ) {
		throw new RuntimeException( "Cannot read MO file: {$path}" );
	}

	$magic = substr( $data, 0, 4 );

	$endian = match ( $magic ) {
		"\xde\x12\x04\x95" => 'V', // Little-endian.
		"\x95\x04\x12\xde" => 'N', // Big-endian.
		default             => throw new RuntimeException( "Not a GNU MO file (bad magic): {$path}" ),
	};

	$read_uint32 = static function ( int $offset ) use ( $data, $endian ): int {
		$bytes = substr( $data, $offset, 4 );

		return unpack( $endian, $bytes )[1];
	};

	$count             = $read_uint32( 8 );
	$originals_offset  = $read_uint32( 12 );
	$translations_offset = $read_uint32( 16 );

	$strings = array();

	for ( $i = 0; $i < $count; $i++ ) {
		$o_len = $read_uint32( $originals_offset + $i * 8 );
		$o_off = $read_uint32( $originals_offset + $i * 8 + 4 );
		$t_len = $read_uint32( $translations_offset + $i * 8 );
		$t_off = $read_uint32( $translations_offset + $i * 8 + 4 );

		$original    = substr( $data, $o_off, $o_len );
		$translation = substr( $data, $t_off, $t_len );

		$strings[ $original ] = explode( "\0", $translation );
	}

	return array(
		'strings' => $strings,
		'header'  => $strings[''][0] ?? '',
	);
}

/**
 * Key under which gettext (and so the .pot/.mo) stores a string: context and msgid joined by EOT.
 */
function gettext_key( ?string $msgctxt, string $msgid ): string {
	return null === $msgctxt ? $msgid : $msgctxt . "\4" . $msgid;
}

/**
 * Value of a PHP string literal token (T_CONSTANT_ENCAPSED_STRING), with PHP's own escape rules.
 */
function decode_php_literal( string $token ): string {
	$quote = $token[0];
	$body  = substr( $token, 1, -1 );

	if ( "'" === $quote ) {
		return strtr( $body, array( '\\\\' => '\\', "\\'" => "'" ) );
	}

	return preg_replace_callback(
		'/\\\\(?:([nrtvef\\\\$"])|([0-7]{1,3})|x([0-9A-Fa-f]{1,2})|u\{([0-9A-Fa-f]+)\})/',
		static function ( array $m ): string {
			if ( '' !== $m[1] ) {
				return match ( $m[1] ) {
					'n'     => "\n",
					'r'     => "\r",
					't'     => "\t",
					'v'     => "\v",
					'e'     => "\e",
					'f'     => "\f",
					default => $m[1],
				};
			}

			if ( '' !== $m[2] ) {
				return chr( octdec( $m[2] ) & 0xFF );
			}

			if ( '' !== $m[3] ) {
				return chr( hexdec( $m[3] ) );
			}

			return mb_chr( hexdec( $m[4] ), 'UTF-8' );
		},
		$body
	);
}

/**
 * Value of a call argument made only of string literals (optionally joined with `.`), or null otherwise.
 *
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens Significant tokens of one argument.
 */
function literal_argument( array $tokens ): ?string {
	$value     = '';
	$want_part = true;

	foreach ( $tokens as $token ) {
		if ( $want_part && is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
			$value    .= decode_php_literal( $token[1] );
			$want_part = false;
		} elseif ( ! $want_part && '.' === $token ) {
			$want_part = true;
		} else {
			return null;
		}
	}

	return $want_part ? null : $value;
}

/**
 * Every string a translation call with the `inpost-vonhalsky` domain passes in the given PHP files.
 *
 * Calls with another (or a non-literal) domain belong to someone else and are skipped. A call with our domain
 * whose msgid, plural or context is not a plain string literal cannot be extracted into the .pot at all, so
 * it is reported separately rather than skipped.
 *
 * @param list<string> $files PHP files to scan.
 *
 * @return array{strings: list<array{msgid: string, msgid_plural: ?string, msgctxt: ?string, where: string}>, non_literal: list<string>}
 */
function extract_source_strings( array $files ): array {
	// Argument positions (0-based) per WordPress translation function.
	$signatures = array(
		'__'         => array( 'msgid' => 0, 'plural' => null, 'context' => null, 'domain' => 1 ),
		'_e'         => array( 'msgid' => 0, 'plural' => null, 'context' => null, 'domain' => 1 ),
		'esc_html__' => array( 'msgid' => 0, 'plural' => null, 'context' => null, 'domain' => 1 ),
		'esc_html_e' => array( 'msgid' => 0, 'plural' => null, 'context' => null, 'domain' => 1 ),
		'esc_attr__' => array( 'msgid' => 0, 'plural' => null, 'context' => null, 'domain' => 1 ),
		'esc_attr_e' => array( 'msgid' => 0, 'plural' => null, 'context' => null, 'domain' => 1 ),
		'_x'         => array( 'msgid' => 0, 'plural' => null, 'context' => 1, 'domain' => 2 ),
		'_ex'        => array( 'msgid' => 0, 'plural' => null, 'context' => 1, 'domain' => 2 ),
		'esc_html_x' => array( 'msgid' => 0, 'plural' => null, 'context' => 1, 'domain' => 2 ),
		'esc_attr_x' => array( 'msgid' => 0, 'plural' => null, 'context' => 1, 'domain' => 2 ),
		'_n'         => array( 'msgid' => 0, 'plural' => 1, 'context' => null, 'domain' => 3 ),
		'_nx'        => array( 'msgid' => 0, 'plural' => 1, 'context' => 3, 'domain' => 4 ),
		'_n_noop'    => array( 'msgid' => 0, 'plural' => 1, 'context' => null, 'domain' => 2 ),
		'_nx_noop'   => array( 'msgid' => 0, 'plural' => 1, 'context' => 2, 'domain' => 3 ),
	);
	$insignificant = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT );
	$not_a_call    = array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW );
	$openers       = array( '(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES );
	$closers       = array( ')', ']', '}' );

	$strings     = array();
	$non_literal = array();

	foreach ( $files as $file ) {
		$tokens = array_values(
			array_filter(
				token_get_all( (string) file_get_contents( $file ) ),
				static fn( $t ): bool => ! is_array( $t ) || ! in_array( $t[0], $insignificant, true )
			)
		);
		$count  = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}

			$name = ltrim( $token[1], '\\' );

			if ( ! isset( $signatures[ $name ] ) || '(' !== ( $tokens[ $i + 1 ] ?? null ) ) {
				continue;
			}

			$previous = $tokens[ $i - 1 ] ?? null;

			if ( is_array( $previous ) && in_array( $previous[0], $not_a_call, true ) ) {
				continue; // A method, static call, declaration or class of the same name.
			}

			// Split the argument list at top-level commas.
			$args  = array( array() );
			$depth = 0;

			for ( $j = $i + 2; $j < $count; $j++ ) {
				$t    = $tokens[ $j ];
				$kind = is_array( $t ) ? $t[0] : $t;

				if ( in_array( $kind, $closers, true ) && 0 === $depth ) {
					break;
				}

				if ( in_array( $kind, $openers, true ) ) {
					++$depth;
				} elseif ( in_array( $kind, $closers, true ) ) {
					--$depth;
				} elseif ( ',' === $t && 0 === $depth ) {
					$args[] = array();
					continue;
				}

				$args[ count( $args ) - 1 ][] = $t;
			}

			$signature = $signatures[ $name ];

			if ( 'inpost-vonhalsky' !== literal_argument( $args[ $signature['domain'] ] ?? array() ) ) {
				continue;
			}

			$where   = sprintf( '%s:%d', substr( $file, strlen( dirname( __DIR__ ) ) + 1 ), $token[2] );
			$msgid   = literal_argument( $args[ $signature['msgid'] ] );
			$plural  = null === $signature['plural'] ? null : literal_argument( $args[ $signature['plural'] ] );
			$context = null === $signature['context'] ? null : literal_argument( $args[ $signature['context'] ] );

			if ( null === $msgid
				|| ( null !== $signature['plural'] && null === $plural )
				|| ( null !== $signature['context'] && null === $context ) ) {
				$non_literal[] = sprintf( '%s() at %s', $name, $where );
				continue;
			}

			$strings[] = array(
				'msgid'        => $msgid,
				'msgid_plural' => $plural,
				'msgctxt'      => $context,
				'where'        => $where,
			);
		}
	}

	return array(
		'strings'     => $strings,
		'non_literal' => $non_literal,
	);
}

/**
 * The plugin's own PHP files: everything under src/ plus the root files that ship.
 *
 * @return list<string>
 */
function plugin_php_files( string $plugin_dir ): array {
	$files = array( $plugin_dir . '/inpost-vonhalsky.php', $plugin_dir . '/uninstall.php' );

	$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $plugin_dir . '/src', FilesystemIterator::SKIP_DOTS ) );

	foreach ( $iterator as $file ) {
		if ( $file->isFile() && 'php' === $file->getExtension() ) {
			$files[] = $file->getPathname();
		}
	}

	sort( $files );

	return array_values( array_filter( $files, 'is_file' ) );
}

if ( ! is_file( $pot_file ) ) {
	printf( "FAIL: %s does not exist — run `composer pot` first.\n", $pot_file );
	exit( 1 );
}

if ( ! is_file( $mo_file ) ) {
	printf( "FAIL: %s does not exist — compile it with msgfmt first.\n", $mo_file );
	exit( 1 );
}

$entries = parse_pot_entries( (string) file_get_contents( $pot_file ) );
$mo      = read_mo_file( $mo_file );

$nplurals = 2; // English default (nplurals=2; plural=(n != 1);), overridden below if the header says otherwise.

if ( preg_match( '/Plural-Forms:\s*nplurals\s*=\s*(\d+)/i', $mo['header'], $m ) ) {
	$nplurals = (int) $m[1];
}

echo "== languages/inpost-vonhalsky-en_US.mo vs .pot ==\n";

ok( 'pot has translatable strings', count( $entries ) > 0 );
ok( 'mo declares nplurals=2 for en_US', 2 === $nplurals );

$missing         = array();
$empty_singular  = array();
$empty_plural    = array();
$wrong_form_count = array();

foreach ( $entries as $entry ) {
	$is_plural = null !== $entry['msgid_plural'];
	$key       = gettext_key( $entry['msgctxt'], $is_plural ? $entry['msgid'] . "\0" . $entry['msgid_plural'] : $entry['msgid'] );

	if ( ! array_key_exists( $key, $mo['strings'] ) ) {
		$missing[] = $entry['msgid'];
		continue;
	}

	$forms = $mo['strings'][ $key ];

	if ( ! $is_plural ) {
		if ( 1 !== count( $forms ) || '' === $forms[0] ) {
			$empty_singular[] = $entry['msgid'];
		}
		continue;
	}

	if ( $nplurals !== count( $forms ) ) {
		$wrong_form_count[] = $entry['msgid'];
		continue;
	}

	foreach ( $forms as $form ) {
		if ( '' === $form ) {
			$empty_plural[] = $entry['msgid'];
			continue 2;
		}
	}
}

ok( sprintf( 'every .pot msgid exists in the compiled .mo (%d missing)', count( $missing ) ), array() === $missing );
foreach ( $missing as $msgid ) {
	printf( "       missing: %s\n", var_export( $msgid, true ) );
}

ok( sprintf( 'no empty English translation for a singular msgid (%d empty)', count( $empty_singular ) ), array() === $empty_singular );
foreach ( $empty_singular as $msgid ) {
	printf( "       empty:   %s\n", var_export( $msgid, true ) );
}

ok(
	sprintf( 'every plural entry carries all %d English plural form(s) (%d incomplete)', $nplurals, count( $wrong_form_count ) ),
	array() === $wrong_form_count
);
foreach ( $wrong_form_count as $msgid ) {
	printf( "       wrong form count: %s\n", var_export( $msgid, true ) );
}

ok( sprintf( 'no empty plural form (%d affected)', count( $empty_plural ) ), array() === $empty_plural );
foreach ( $empty_plural as $msgid ) {
	printf( "       empty plural form: %s\n", var_export( $msgid, true ) );
}

echo "\n== translatable strings in the plugin's PHP vs .pot ==\n";

$pot_plurals = array();

foreach ( $entries as $entry ) {
	$pot_plurals[ gettext_key( $entry['msgctxt'], $entry['msgid'] ) ] = $entry['msgid_plural'];
}

$source         = extract_source_strings( plugin_php_files( $plugin_dir ) );
$missing_in_pot = array();

foreach ( $source['strings'] as $string ) {
	$key = gettext_key( $string['msgctxt'], $string['msgid'] );

	if ( ! array_key_exists( $key, $pot_plurals ) || $pot_plurals[ $key ] !== $string['msgid_plural'] ) {
		$missing_in_pot[] = $string;
	}
}

ok( 'source scan found translatable strings', count( $source['strings'] ) > 0 );

ok(
	sprintf( 'every translation call passes string literals (%d not)', count( $source['non_literal'] ) ),
	array() === $source['non_literal']
);
foreach ( $source['non_literal'] as $call ) {
	printf( "       non-literal: %s\n", $call );
}

ok(
	sprintf( 'every source string is in the .pot — run `composer pot` (%d missing)', count( $missing_in_pot ) ),
	array() === $missing_in_pot
);
foreach ( $missing_in_pot as $string ) {
	printf(
		"       not in .pot: %s%s (%s)\n",
		var_export( $string['msgid'], true ),
		null === $string['msgid_plural'] ? '' : ' / plural ' . var_export( $string['msgid_plural'], true ),
		$string['where']
	);
}

printf( "\n%d passed, %d failed\n", $pass, $fail );
exit( $fail > 0 ? 1 : 0 );
