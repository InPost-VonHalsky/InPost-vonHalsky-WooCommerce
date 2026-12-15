<?php
/**
 * WP-CLI: send one offer to InPost, or preview whether it would validate.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Cli;

use Inpost\VonHalsky\Admin\Post\OfferActions;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferValidationPreview;

defined( 'ABSPATH' ) || exit;

/**
 * Delegates the actual send to OfferActions::apply(), whose own docblock states it is "the single source
 * of truth… shared by the row actions, the queued batches and WP-CLI" — this command does not call
 * SendOfferService directly, so the CLI can never diverge from what the admin screen does for the same
 * operation.
 *
 * There is deliberately no --force option here: apply() has no way to pass one through, and adding it
 * would mean bypassing that single source of truth for CLI callers only. If a force-send is ever needed,
 * it belongs as a new parameter on OfferActions::apply() shared by every caller, not a CLI-only shortcut.
 */
final class SendOfferCommand {

	/**
	 * Constructor.
	 *
	 * @param OfferActions           $actions Offer action dispatcher.
	 * @param OfferRepository        $offers  Offer repository.
	 * @param OfferValidationPreview $preview Dry-run validation.
	 */
	public function __construct(
		private OfferActions $actions,
		private OfferRepository $offers,
		private OfferValidationPreview $preview
	) {}

	/**
	 * Send one offer, or preview whether it would send cleanly.
	 *
	 * ## OPTIONS
	 *
	 * [<offer_id>]
	 * : The local offer id. Required unless --product is given.
	 *
	 * [--product=<product_id>]
	 * : Resolve the offer from a WooCommerce product id instead of an offer id.
	 *
	 * [--dry-run]
	 * : Validate only — print the issues that would block or warn on submission, never send anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp inpost-vh send-offer 123
	 *     wp inpost-vh send-offer 123 --dry-run
	 *     wp inpost-vh send-offer --product=456
	 *
	 * @param array<int, string>   $args       Positional args.
	 * @param array<string, mixed> $assoc_args Named args.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$has_offer_id = isset( $args[0] ) && '' !== $args[0];
		$has_product  = isset( $assoc_args['product'] );

		if ( $has_offer_id === $has_product ) {
			\WP_CLI::error( 'Provide either <offer_id> or --product=<id>, not neither or both.' );

			return;
		}

		if ( $has_product ) {
			$product_id = (int) $assoc_args['product'];
			$candidates = $this->offers->find_by_product( $product_id );

			if ( array() === $candidates ) {
				\WP_CLI::error( sprintf( 'No offer exists for product #%d.', $product_id ) );

				return;
			}

			// find_by_product() orders newest first.
			$offer_id = (int) $candidates[0]['entity_id'];

			if ( count( $candidates ) > 1 ) {
				\WP_CLI::log(
					sprintf(
						'Product #%d has %d offers; using the newest, #%d.',
						$product_id,
						count( $candidates ),
						$offer_id
					)
				);
			}
		} else {
			$offer_id = (int) $args[0];
		}

		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$this->dry_run( $offer_id );

			return;
		}

		$result = $this->actions->apply( 'send', $offer_id );

		if ( $result['ok'] ) {
			\WP_CLI::success( $result['message'] );
		} else {
			\WP_CLI::error( $result['message'] );
		}
	}

	/**
	 * Validate without sending.
	 *
	 * @param int $offer_id Offer id.
	 */
	private function dry_run( int $offer_id ): void {
		$result = $this->preview->preview( $offer_id );

		if ( ! $result['found'] ) {
			\WP_CLI::error( sprintf( 'Offer #%d not found.', $offer_id ) );

			return;
		}

		foreach ( $result['issues'] as $issue ) {
			\WP_CLI::log(
				sprintf( '[%s] %s: %s', strtoupper( (string) $issue['severity'] ), (string) $issue['field'], (string) $issue['message'] )
			);
		}

		if ( ! $result['can_submit'] ) {
			\WP_CLI::error(
				sprintf( '%d blocking issue(s) — offer #%d would not be sent.', count( $result['blocking'] ), $offer_id )
			);

			return;
		}

		\WP_CLI::success( sprintf( 'Offer #%d would send cleanly.', $offer_id ) );
	}
}
