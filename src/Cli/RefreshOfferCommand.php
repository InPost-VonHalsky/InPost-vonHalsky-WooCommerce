<?php
/**
 * WP-CLI: re-pull one offer's state from InPost.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Admin\Post\OfferActions;

defined( 'ABSPATH' ) || exit;

/**
 * Delegates to OfferActions::apply( 'refresh', … ) for the same one-source-of-truth reason as
 * SendOfferCommand — the CLI's single-offer refresh must behave identically to the admin screen's row
 * action.
 */
final class RefreshOfferCommand {

	/**
	 * Constructor.
	 *
	 * @param OfferActions $actions Offer action dispatcher.
	 */
	public function __construct( private OfferActions $actions ) {}

	/**
	 * Re-pull one offer's state from InPost.
	 *
	 * ## OPTIONS
	 *
	 * <offer_id>
	 * : The local offer id.
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh refresh-offer 123
	 *
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Named args (unused).
	 */
	public function __invoke( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WP-CLI always invokes __invoke( $args, $assoc_args ); this command has no named options.
		$offer_id = (int) ( $args[0] ?? 0 );

		if ( $offer_id <= 0 ) {
			\WP_CLI::error( 'Provide an offer id.' );

			return;
		}

		$result = $this->actions->apply( 'refresh', $offer_id );

		if ( $result['ok'] ) {
			\WP_CLI::success( $result['message'] );
		} else {
			\WP_CLI::error( $result['message'] );
		}
	}
}
