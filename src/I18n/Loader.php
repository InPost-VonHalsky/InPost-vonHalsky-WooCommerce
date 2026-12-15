<?php
/**
 * Translation loading.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the text domain.
 *
 * Hooked on init priority 0, not plugins_loaded: since WordPress 6.7 loading a text domain before
 * init triggers a _doing_it_wrong notice, and the just-in-time loader also requires init.
 *
 * A consequence that constrains the whole codebase: nothing translatable may be evaluated at file
 * scope. No __() in class constants, property defaults, or static arrays built at load time. That is
 * why status maps hold codes and a separate labels() method holds the strings.
 */
final class Loader {

	public const DOMAIN = 'inpost-vonhalsky';

	/**
	 * Load the text domain.
	 */
	public static function load(): void {
		load_plugin_textdomain(
			self::DOMAIN,
			false,
			dirname( INPOST_VH_BASENAME ) . '/languages'
		);
	}
}
