<?php
/**
 * PHP-Scoper configuration.
 *
 * WordPress plugins share one global PHP namespace. Two plugins bundling different major versions of
 * Guzzle will fatal, and whichever loads first wins. Prefixing our whole HTTP/SDK stack to
 * Inpost\VonHalsky\Vendor\ makes that impossible by construction.
 *
 * Deliberately NOT prefixed:
 *  - Action Scheduler. It is designed to be bundled by many plugins at once and resolves the newest
 *    registered copy site-wide at plugins_loaded. A prefixed copy would register a *second*,
 *    invisible scheduler with its own tables and runner, so actions scheduled by one would never be
 *    run by the other. It lives in plain vendor/.
 *  - Anything WordPress or WooCommerce. Those are the host, not our dependencies.
 *
 * Run via `composer build`.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

use Isolated\Symfony\Component\Finder\Finder;

return array(
	'prefix'     => 'Inpost\\VonHalsky\\Vendor',

	'finders'    => array(
		// The InPost SDK plus the HTTP stack it needs.
		Finder::create()
			->files()
			->ignoreVCS( true )
			->notName( '/LICENSE|.*\\.md|.*\\.dist|Makefile|composer\\.(json|lock)|phpunit.*/' )
			->exclude(
				array(
					'doc',
					'docs',
					'test',
					'tests',
					'test_old',
					'Tests',
					'vendor-bin',
					'.github',
				)
			)
			->in(
				array(
					'vendor/inpostapi/inpost-vonhalsky-api-sdk-php',
					'vendor/guzzlehttp',
					'vendor/psr',
					'vendor/ralouphie',
					'vendor/symfony/deprecation-contracts',
				)
			),

		// Composer's own runtime files, needed for the scoped autoloader.
		Finder::create()
			->files()
			->ignoreVCS( true )
			->name( array( 'installed.json', 'installed.php', 'InstalledVersions.php' ) )
			->in( 'vendor/composer' ),
	),

	/*
	 * Symbols that must keep their global names because the host defines them.
	 */
	'exclude-namespaces' => array(
		'Automattic\\WooCommerce',
		'Composer',
		'Inpost\\VonHalsky',
	),

	'exclude-classes'    => array(
		'/^WP_/',
		'/^WC_/',
		'/^ActionScheduler/',
		'/^Action_Scheduler/',
		'/^wpdb$/',
		'/^Requests/',
	),

	'exclude-functions'  => array(
		'/^wp_/',
		'/^wc_/',
		'/^as_/',
		'/^is_wp_error$/',
		'/^add_(action|filter)$/',
		'/^(apply_filters|do_action)$/',
		'/^(get|update|add|delete)_option$/',
		'/^__$/',
		'/^_[nex]$/',
		'/^esc_/',
		'/^sanitize_/',
		'/^current_time$/',
		'/^gmdate$/',
	),

	'exclude-constants'  => array(
		'/^WP_/',
		'/^WC_/',
		'/^ABSPATH$/',
		'/^ARRAY_[AN]$/',
		'/^OBJECT$/',
		'/^MINUTE_IN_SECONDS$/',
		'/^HOUR_IN_SECONDS$/',
		'/^DAY_IN_SECONDS$/',
		'/^WEEK_IN_SECONDS$/',
		'/^INPOST_VH_/',
	),

	/*
	 * The generated SDK builds class names as string literals for deserialization — every *Api
	 * class's return-type handling and every Model's ::openAPITypes()/::$container mapping, e.g.
	 *
	 *     '\InpostApi\Model\OfferDetails'
	 *
	 * PHP-Scoper rewrites only literals it recognises as class names, and not the array forms such as
	 * '\InpostApi\Model\Category[]'. Left alone, those point at classes that no longer exist and every
	 * list response fails with 'Class "\InpostApi\Model\…" not found'.
	 *
	 * Patchers run on PHP-Scoper's re-printed output, where the printer escapes each backslash of a
	 * single-quoted string: the source's '\InpostApi\Model\X' reaches this function as
	 * '\\InpostApi\\Model\\X'. Both forms are replaced; the replacement no longer contains either
	 * needle, so the patcher is idempotent.
	 */
	'patchers'   => array(
		static function ( string $file_path, string $prefix, string $contents ): string {
			if ( ! str_contains( $file_path, 'inpostapi' ) && ! str_contains( $file_path, 'inpost-api-sdk' ) ) {
				return $contents;
			}

			return str_replace(
				array( "'\\\\InpostApi\\\\", "'\\InpostApi\\" ),
				array(
					"'\\\\" . str_replace( '\\', '\\\\', $prefix ) . "\\\\InpostApi\\\\",
					"'\\" . $prefix . "\\InpostApi\\",
				),
				$contents
			);
		},
	),

	'expose-global-constants' => false,
	'expose-global-classes'   => false,
	'expose-global-functions' => false,
);
