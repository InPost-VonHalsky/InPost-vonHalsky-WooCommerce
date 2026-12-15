<?php
/**
 * Static namespacing guard.
 *
 * @package Inpost\VonHalsky
 *
 * Scans src/ (plus the plugin bootstrap file) for literal identifiers registered in a
 * WordPress-global namespace shared with every other active plugin: options, transients,
 * object-cache groups, hooks, REST namespaces, asset handles, admin menu slugs, meta keys,
 * and PHP constants.
 *
 * Why this exists: the plugin's public offer explicitly promises a "dedicated test scenario"
 * for coexistence with InPost's own ShipX/WooCommerce plugin. Both plugins are published by
 * the same brand, so an un-prefixed identifier here is not a hypothetical risk — it is the
 * single most likely real collision. This script is
 * the regression guard for that promise: it fails the moment a new literal is added to a
 * shared namespace without the plugin's reserved prefix.
 *
 * Deliberately NOT a full PHP parser. It uses token_get_all() to find calls to a fixed list of
 * "sink" functions that register something in a shared namespace, and inspects only arguments
 * that are a single plain string literal. Dynamic expressions (concatenation, class constants,
 * variables) are skipped rather than guessed at — every such call site in this codebase was
 * manually audited when this guard was written (see the W-07 audit notes) and already resolves
 * to a prefixed value one hop away (e.g. `self::OPTION`, or `'update_option_' . Settings::OPTION`).
 * The goal is to catch the next literal a developer types by hand, not to prove today's code
 * correct by construction.
 */

declare( strict_types=1 );

/**
 * Reserved prefixes for this plugin, in every spelling actually used in the codebase:
 * snake_case (options, transients, hooks, meta), kebab-case (menu slugs, asset handles,
 * text domain, Action Scheduler group), and camelCase (JS globals from wp_localize_script).
 *
 * @return array<int, string>
 */
function inpost_vh_reserved_prefixes(): array {
	return array( 'inpost_vh_', 'inpost-vh', 'inpost-vonhalsky', 'inpostvh', 'inpost_vonhalsky' );
}

/**
 * Whether a literal starts with one of the reserved prefixes (case-insensitive).
 *
 * @param string $literal Literal string value to test.
 */
function inpost_vh_has_reserved_prefix( string $literal ): bool {
	$lower = strtolower( $literal );
	foreach ( inpost_vh_reserved_prefixes() as $prefix ) {
		if ( str_starts_with( $lower, $prefix ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Shared WordPress/WooCommerce/Action Scheduler hooks this plugin subscribes to. These are
 * infrastructure this plugin does not own and must not rename; ShipX subscribing to the same
 * hooks is normal, expected coexistence, not a collision.
 *
 * @return array<int, string>
 */
function inpost_vh_core_hook_allowlist(): array {
	return array(
		'admin_notices',
		'init',
		'rest_api_init',
		'admin_menu',
		'admin_enqueue_scripts',
		'admin_init',
		'woocommerce_init',
		'woocommerce_email_recipient_new_order',
		'woocommerce_update_product',
		'woocommerce_new_product',
		'woocommerce_update_product_variation',
		'woocommerce_new_product_variation',
		'woocommerce_product_set_stock',
		'woocommerce_variation_set_stock',
		'woocommerce_payment_gateways',
		'woocommerce_order_get_payment_method_title',
		'delete_attachment',
		'wp_trash_post',
		'before_delete_post',
		'transition_post_status',
		'shutdown',
		'pre_delete_term',
		'plugins_loaded',
		'before_woocommerce_init',
		'woocommerce_delete_order',
		'woocommerce_trash_order',
		'woocommerce_payment_complete_reduce_order_stock',
		'woocommerce_can_reduce_order_stock',
		'woocommerce_prevent_adjust_line_item_product_stock',
		'bulk_actions-edit-product',
		'handle_bulk_actions-edit-product',
		'manage_edit-product_columns',
		'manage_product_posts_custom_column',
		'action_scheduler_run_queue',
		'site_status_tests',
		'woocommerce_admin_order_data_after_billing_address',
	);
}

/**
 * Literal option names and cache groups this plugin legitimately reads (never writes) because
 * they belong to WordPress core or WooCommerce, not to this plugin.
 *
 * Keyed by sink function name; each entry documents why it is exempt.
 *
 * @return array<string, array<string, string>>
 */
function inpost_vh_foreign_literal_allowlist(): array {
	return array(
		'get_option'      => array(
			'woocommerce_dimension_unit' => 'WooCommerce core setting, read-only.',
			'woocommerce_weight_unit'    => 'WooCommerce core setting, read-only.',
			'default_product_cat'        => 'WooCommerce core setting (the "Uncategorized" term), read-only.',
		),
		'wp_cache_delete' => array(
			'options' => 'WordPress core object-cache group for the options table itself; the key passed alongside is always one of our own OPTION_* constants.',
		),
	);
}

/**
 * Sink functions that register an identifier in a WordPress-global (cross-plugin) namespace.
 *
 * `kind` is 'hook' for add_action/add_filter/do_action/apply_filters (which get the
 * wp_ajax_ / admin_post_ dispatch-prefix treatment) or 'plain' for everything else.
 * `args` are the 1-based argument positions to check when they are a bare string literal.
 *
 * @return array<string, array{kind: string, args: array<int, int>}>
 */
function inpost_vh_sinks(): array {
	return array(
		'add_option'           => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'update_option'        => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'delete_option'        => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'get_option'           => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'set_transient'        => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'get_transient'        => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'delete_transient'     => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'wp_cache_get'         => array(
			'kind' => 'plain',
			'args' => array( 2 ),
		),
		'wp_cache_set'         => array(
			'kind' => 'plain',
			'args' => array( 2 ),
		),
		'wp_cache_add'         => array(
			'kind' => 'plain',
			'args' => array( 2 ),
		),
		'wp_cache_replace'     => array(
			'kind' => 'plain',
			'args' => array( 2 ),
		),
		'wp_cache_delete'      => array(
			'kind' => 'plain',
			'args' => array( 2 ),
		),
		'wp_cache_flush_group' => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'add_action'           => array(
			'kind' => 'hook',
			'args' => array( 1 ),
		),
		'add_filter'           => array(
			'kind' => 'hook',
			'args' => array( 1 ),
		),
		'do_action'            => array(
			'kind' => 'hook',
			'args' => array( 1 ),
		),
		'apply_filters'        => array(
			'kind' => 'hook',
			'args' => array( 1 ),
		),
		'register_rest_route'  => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'wp_enqueue_script'    => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'wp_enqueue_style'     => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'wp_register_script'   => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'wp_register_style'    => array(
			'kind' => 'plain',
			'args' => array( 1 ),
		),
		'wp_localize_script'   => array(
			'kind' => 'plain',
			'args' => array( 1, 2 ),
		),
		'register_post_meta'   => array(
			'kind' => 'plain',
			'args' => array( 2 ),
		),
		'register_meta'        => array(
			'kind' => 'plain',
			'args' => array( 2 ),
		),
		'register_setting'     => array(
			'kind' => 'plain',
			'args' => array( 1, 2 ),
		),
		'add_menu_page'        => array(
			'kind' => 'plain',
			'args' => array( 4 ),
		),
		'add_submenu_page'     => array(
			'kind' => 'plain',
			'args' => array( 1, 5 ),
		),
	);
}

/**
 * Decode a T_CONSTANT_ENCAPSED_STRING token's raw source text into its PHP string value.
 * Deliberately minimal: every literal this guard inspects is a plain identifier (letters,
 * digits, `_`/`-`/`.`/`:`/`/`), never one containing an escape sequence in practice.
 *
 * @param string $raw Raw token text, quotes included.
 */
function inpost_vh_decode_string_literal( string $raw ): string {
	$quote = $raw[0];
	$inner = substr( $raw, 1, -1 );

	if ( "'" === $quote ) {
		return str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $inner );
	}

	return stripcslashes( $inner );
}

/**
 * Whether a hook literal is namespaced, after stripping the WordPress-mandated
 * wp_ajax_[nopriv_]/admin_post_[nopriv_] dispatch prefixes this plugin must use verbatim.
 *
 * @param string $hook Hook name literal.
 */
function inpost_vh_hook_is_namespaced( string $hook ): bool {
	if ( in_array( $hook, inpost_vh_core_hook_allowlist(), true ) ) {
		return true;
	}

	foreach ( array( 'wp_ajax_nopriv_', 'wp_ajax_', 'admin_post_nopriv_', 'admin_post_' ) as $dispatch_prefix ) {
		if ( str_starts_with( $hook, $dispatch_prefix ) ) {
			return inpost_vh_has_reserved_prefix( substr( $hook, strlen( $dispatch_prefix ) ) );
		}
	}

	return inpost_vh_has_reserved_prefix( $hook );
}

/**
 * Split a flat list of argument tokens (as produced inside one matched pair of call parens)
 * into top-level comma-separated argument token groups.
 *
 * @param array<int, array{0:int|string,1:string}|string> $tokens Tokens inside one matched pair of call parens.
 *
 * @return array<int, array<int, array{0:int|string,1:string}|string>>
 */
function inpost_vh_split_args( array $tokens ): array {
	$args  = array();
	$cur   = array();
	$depth = 0;

	foreach ( $tokens as $tok ) {
		$text = is_array( $tok ) ? $tok[1] : $tok;

		if ( in_array( $text, array( '(', '[', '{' ), true ) ) {
			++$depth;
		} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
			--$depth;
		}

		if ( 0 === $depth && ',' === $text ) {
			$args[] = $cur;
			$cur    = array();
			continue;
		}

		$cur[] = $tok;
	}

	if ( array() !== $cur ) {
		$args[] = $cur;
	}

	return $args;
}

/**
 * Reduce an argument's token group to a single string literal value, or null when the argument
 * is anything other than one bare string literal (whitespace/comments around it are ignored).
 *
 * @param array<int, array{0:int|string,1:string}|string> $tokens One argument's token group.
 */
function inpost_vh_literal_value( array $tokens ): ?string {
	$meaningful = array();

	foreach ( $tokens as $tok ) {
		if ( is_array( $tok ) && in_array( $tok[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$meaningful[] = $tok;
	}

	if ( 1 !== count( $meaningful ) ) {
		return null;
	}

	$only = $meaningful[0];

	if ( ! is_array( $only ) || T_CONSTANT_ENCAPSED_STRING !== $only[0] ) {
		return null;
	}

	return inpost_vh_decode_string_literal( $only[1] );
}

/**
 * Scan one PHP file for sink-function call sites and report violations.
 *
 * @param string $path Absolute path to a PHP file.
 *
 * @return array<int, string> Human-readable "file:line: message" violation strings.
 */
function inpost_vh_scan_file( string $path ): array {
	$sinks      = inpost_vh_sinks();
	$foreign    = inpost_vh_foreign_literal_allowlist();
	$tokens     = token_get_all( (string) file_get_contents( $path ) );
	$count      = count( $tokens );
	$violations = array();

	for ( $i = 0; $i < $count; $i++ ) {
		$tok = $tokens[ $i ];

		if ( ! is_array( $tok ) || T_STRING !== $tok[0] ) {
			continue;
		}

		$name = strtolower( $tok[1] );

		if ( ! isset( $sinks[ $name ] ) ) {
			continue;
		}

		// Reject method/static calls (->foo(), Class::foo()) and function declarations sharing a name.
		$prev = null;
		for ( $p = $i - 1; $p >= 0; $p-- ) {
			if ( is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$prev = $tokens[ $p ];
			break;
		}
		if ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
			continue;
		}

		// Find the opening '(' immediately after (skipping whitespace/comments).
		$j = $i + 1;
		while ( $j < $count && is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			++$j;
		}
		if ( ! ( $j < $count ) || '(' !== ( is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ] ) ) {
			continue;
		}

		// Collect tokens up to the matching ')'.
		$depth = 1;
		$k     = $j + 1;
		$inner = array();
		while ( $k < $count && $depth > 0 ) {
			$text = is_array( $tokens[ $k ] ) ? $tokens[ $k ][1] : $tokens[ $k ];
			if ( in_array( $text, array( '(', '[', '{' ), true ) ) {
				++$depth;
			} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
				--$depth;
				if ( 0 === $depth ) {
					break;
				}
			}
			$inner[] = $tokens[ $k ];
			++$k;
		}

		$line = $tok[2];
		$args = inpost_vh_split_args( $inner );
		$sink = $sinks[ $name ];

		foreach ( $sink['args'] as $arg_pos ) {
			if ( ! isset( $args[ $arg_pos - 1 ] ) ) {
				continue;
			}

			$literal = inpost_vh_literal_value( $args[ $arg_pos - 1 ] );
			if ( null === $literal || '' === $literal ) {
				continue; // Dynamic expression or empty string; not statically checkable/relevant.
			}

			if ( isset( $foreign[ $name ][ $literal ] ) ) {
				continue;
			}

			$ok = 'hook' === $sink['kind']
				? inpost_vh_hook_is_namespaced( $literal )
				: inpost_vh_has_reserved_prefix( $literal );

			if ( ! $ok ) {
				$violations[] = sprintf(
					'%s:%d: %s( ..., arg#%d = %s, ... ) is not namespaced under a reserved InPost VonHalsky prefix',
					$path,
					$line,
					$tok[1],
					$arg_pos,
					var_export( $literal, true )
				);
			}
		}
	}

	return $violations;
}

/**
 * Scan every .php file under a directory, recursively.
 *
 * @param string $dir Directory to scan.
 *
 * @return array<int, string>
 */
function inpost_vh_scan_directory( string $dir ): array {
	$violations = array();
	$iterator   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );

	foreach ( $iterator as $file ) {
		if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
			$violations = array_merge( $violations, inpost_vh_scan_file( $file->getPathname() ) );
		}
	}

	return $violations;
}

/**
 * Check the global PHP constants declared in the plugin bootstrap file. Class constants are
 * scoped to the class and cannot collide across plugins, so only bare top-level `const` and
 * `define()` calls are in scope.
 *
 * @param string $bootstrap_file Absolute path to the plugin's main bootstrap file.
 *
 * @return array<int, string>
 */
function inpost_vh_scan_global_constants( string $bootstrap_file ): array {
	$violations = array();
	$src        = (string) file_get_contents( $bootstrap_file );

	if ( preg_match_all( '/^const\s+([A-Za-z_][A-Za-z0-9_]*)\s*=/m', $src, $m ) ) {
		foreach ( $m[1] as $name ) {
			if ( ! str_starts_with( $name, 'INPOST_VH_' ) ) {
				$violations[] = sprintf( '%s: const %s is a global PHP constant without the INPOST_VH_ prefix', $bootstrap_file, $name );
			}
		}
	}

	if ( preg_match_all( "/define\\(\\s*'([^']+)'/", $src, $m ) ) {
		foreach ( $m[1] as $name ) {
			if ( ! str_starts_with( $name, 'INPOST_VH_' ) ) {
				$violations[] = sprintf( '%s: define(\'%s\', ...) is a global PHP constant without the INPOST_VH_ prefix', $bootstrap_file, $name );
			}
		}
	}

	return $violations;
}

/**
 * Full guard: src/ tree plus the plugin bootstrap file.
 *
 * @param string $project_root Absolute path to the plugin's root directory.
 *
 * @return array<int, string>
 */
function inpost_vh_scan_namespacing( string $project_root ): array {
	$violations = inpost_vh_scan_directory( $project_root . '/src' );
	$bootstrap  = $project_root . '/inpost-vonhalsky.php';

	if ( is_file( $bootstrap ) ) {
		$violations = array_merge(
			$violations,
			inpost_vh_scan_file( $bootstrap ),
			inpost_vh_scan_global_constants( $bootstrap )
		);
	}

	sort( $violations );

	return $violations;
}

// Allow standalone CLI use: `php bin/check-namespacing.php [project_root]`.
if ( isset( $argv ) && isset( $argv[0] ) && realpath( $argv[0] ) === __FILE__ ) {
	$root       = $argv[1] ?? dirname( __DIR__ );
	$violations = inpost_vh_scan_namespacing( $root );

	if ( array() === $violations ) {
		echo "OK: no namespacing violations found under {$root}\n";
		exit( 0 );
	}

	echo count( $violations ) . " namespacing violation(s):\n";
	foreach ( $violations as $v ) {
		echo " - {$v}\n";
	}
	exit( 1 );
}
