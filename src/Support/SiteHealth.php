<?php
/**
 * WordPress Site Health integration (F18).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Support;

use Inpost\VonHalsky\Admin\Menu;

defined( 'ABSPATH' ) || exit;

/**
 * Publishes the Health checks as native WordPress Site Health tests.
 *
 * Health already answers "is this integration working?", but until now only the plugin's own status screen
 * asked the question. Tools → Site Health is where a merchant (and every support agent) looks first when a
 * shop misbehaves, so an integration that is broken there has to say so in that panel too — otherwise the
 * site reports a clean bill of health while orders silently stop importing.
 *
 * Nothing is re-implemented here: every test is one row of Health::checks(), so the status screen, WP-CLI
 * and Site Health can never disagree about the same shop.
 */
final class SiteHealth {

	/**
	 * Namespace for the generated test identifiers.
	 *
	 * Site Health keys are global across every plugin on the site, and they end up in the DOM and in the
	 * `site_status_test_result` filter, so they must be both unique and stable between requests.
	 */
	public const TEST_PREFIX = 'inpost_vh_';

	/**
	 * Constructor.
	 *
	 * @param Health $health Diagnostics.
	 */
	public function __construct( private Health $health ) {}

	/**
	 * Register the tests.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
	}

	/**
	 * Append one direct Site Health test per Health check.
	 *
	 * Direct — not async — because the checks are local reads (options, tables, schedules) that Site Health
	 * can afford inline, and an async test would need a second authenticated request to produce the same
	 * answer.
	 *
	 * @param array<string, mixed> $tests Registered tests, grouped by `direct` and `async`.
	 *
	 * @return array<string, mixed>
	 */
	public function add_tests( array $tests ): array {
		$direct = isset( $tests['direct'] ) && is_array( $tests['direct'] ) ? $tests['direct'] : array();

		/*
		 * $probe_api stays false on purpose: this filter runs on every visit to Tools → Site Health and on
		 * the scheduled Site Health cron run, and a live InPost API call there would turn a diagnostics
		 * page into steady outbound traffic (and into a page that hangs when the API is slow). The status
		 * screen keeps the opt-in live probe for the moment someone actually asks for it.
		 */
		foreach ( $this->health->checks( false ) as $check ) {
			$id = self::test_id( (string) ( $check['id'] ?? '' ) );

			if ( '' === $id ) {
				continue;
			}

			$result = $this->result( $id, $check );

			$direct[ $id ] = array(
				'label' => (string) ( $check['label'] ?? $id ),
				'test'  => static fn(): array => $result,
			);
		}

		$tests['direct'] = $direct;

		return $tests;
	}

	/**
	 * Translate a Health severity into a Site Health status.
	 *
	 * Kept static and free of WordPress so the mapping — the one piece of logic here that can be wrong
	 * without anyone noticing — is directly testable.
	 *
	 * An unrecognised severity deliberately reports `recommended` rather than `good`: a check whose status
	 * we cannot read is an unknown, and rounding unknowns up to "everything is fine" is how a broken
	 * integration hides in a green panel.
	 *
	 * @param string $status Health severity.
	 */
	public static function map_status( string $status ): string {
		return match ( $status ) {
			Health::ERROR   => 'critical',
			Health::WARNING => 'recommended',
			Health::OK      => 'good',
			default         => 'recommended',
		};
	}

	/**
	 * Namespaced identifier for a Health check id.
	 *
	 * Derived from the check id rather than from a counter, so a test keeps its identifier when checks are
	 * added, removed or reordered — a Site Health result is addressed by that key.
	 *
	 * @param string $check_id Health check id.
	 */
	public static function test_id( string $check_id ): string {
		$slug = strtolower( trim( $check_id ) );
		$slug = (string) preg_replace( '/[^a-z0-9_]+/', '_', $slug );
		$slug = trim( $slug, '_' );

		return '' === $slug ? '' : self::TEST_PREFIX . $slug;
	}

	/**
	 * Build the Site Health result for one check.
	 *
	 * @param string               $id    Namespaced test id.
	 * @param array<string, mixed> $check Health check row.
	 *
	 * @return array<string, mixed>
	 */
	private function result( string $id, array $check ): array {
		$status  = self::map_status( (string) ( $check['status'] ?? '' ) );
		$message = (string) ( $check['message'] ?? '' );
		$detail  = (string) ( $check['detail'] ?? '' );

		$description = '' !== $message ? '<p>' . esc_html( $message ) . '</p>' : '';

		if ( '' !== $detail ) {
			$description .= '<p>' . esc_html( $detail ) . '</p>';
		}

		return array(
			'label'       => (string) ( $check['label'] ?? $id ),
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'InPost', 'inpost-vonhalsky' ),
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( Menu::url( Menu::PAGE_STATUS ) ),
				esc_html__( 'Otwórz status integracji InPost', 'inpost-vonhalsky' )
			),
			'test'        => $id,
		);
	}
}
