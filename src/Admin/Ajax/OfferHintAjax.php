<?php
/**
 * "Fill from the InPost catalogue" on the offer form (GOKINT-1144).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Ajax;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Offer\HintApplyService;
use Inpost\VonHalsky\Offer\HintCacheRepository;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\ProductHintService;
use Inpost\VonHalsky\Support\AdminNotices;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Searches the InPost catalogue for an offer's product and applies the hint the merchant picks.
 *
 * Works whatever the "hints from the InPost catalogue" setting says: that setting only governs the automatic
 * filling of new drafts.
 */
final class OfferHintAjax {

	/**
	 * Constructor.
	 *
	 * @param Settings           $settings Settings.
	 * @param OfferRepository    $offers   Offers.
	 * @param ProductHintService $hints    Catalogue lookups.
	 * @param HintApplyService   $apply    Fills the offer.
	 * @param CategoryTreeReader $reader   Category tree.
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private ProductHintService $hints,
		private HintApplyService $apply,
		private CategoryTreeReader $reader
	) {}

	/**
	 * Register the endpoints.
	 */
	public function register(): void {
		add_action( 'wp_ajax_inpost_vh_offer_hint_search', array( $this, 'search' ) );
		add_action( 'wp_ajax_inpost_vh_offer_hint_apply', array( $this, 'apply' ) );
	}

	/**
	 * Candidates for the offer's product: by the typed query, else by its EAN (or name).
	 */
	public function search(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		$found = $this->lookup();

		if ( ! $found['ok'] ) {
			wp_send_json_error( array( 'message' => $found['message'] ) );
		}

		$language   = $this->settings->api_language();
		$candidates = array();

		foreach ( $found['hints'] as $index => $hint ) {
			$local        = $this->reader->find_by_inpost_id( (string) $hint['category_id'], $language );
			$candidates[] = array(
				'index'      => $index,
				'product_id' => (string) ( $hint['product_id'] ?? '' ),
				'name'       => (string) ( $hint['product_name'] ?? '' ),
				'brand'      => (string) ( $hint['brand'] ?? '' ),
				'ean'        => (string) ( $hint['ean'] ?? '' ),
				'attributes' => (int) ( $hint['attribute_count'] ?? 0 ),
				'category'   => null !== $local ? $this->reader->path( (int) $local['entity_id'] ) : __( '(kategoria spoza lokalnego drzewa)', 'inpost-vonhalsky' ),
			);
		}

		wp_send_json_success(
			array(
				'type'       => $found['type'],
				'query'      => $found['query'],
				'cached'     => $found['cached'],
				'message'    => $found['message'],
				'candidates' => $candidates,
			)
		);
	}

	/**
	 * Apply the picked candidate to the offer.
	 */
	public function apply(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$offer_id  = isset( $_REQUEST['offer'] ) ? absint( wp_unslash( $_REQUEST['offer'] ) ) : 0;
		$index     = isset( $_REQUEST['index'] ) ? absint( wp_unslash( $_REQUEST['index'] ) ) : 0;
		$picked    = isset( $_REQUEST['product_id'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['product_id'] ) ) : '';
		$overwrite = ! empty( $_REQUEST['overwrite'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// The same query as the search, so the answer comes from the cache and the index still points at the
		// candidate the merchant saw.
		$found = $this->lookup();
		$hint  = $found['hints'][ $index ] ?? null;

		if ( ! is_array( $hint ) || ( '' !== $picked && (string) ( $hint['product_id'] ?? '' ) !== $picked ) ) {
			wp_send_json_error( array( 'message' => __( 'Wybrana podpowiedź jest już nieaktualna — wyszukaj ponownie.', 'inpost-vonhalsky' ) ) );
		}

		$result = $this->apply->apply( $offer_id, $hint, $overwrite );

		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}

		AdminNotices::success( $result['message'] );

		wp_send_json_success( $result );
	}

	/**
	 * Search by the request's query, or by the offer product's EAN or name.
	 *
	 * @return array{ok:bool, hints:array<int, array<string, mixed>>, type:string, query:string, cached:bool, message:string}
	 */
	private function lookup(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- callers verify the nonce first.
		$offer_id = isset( $_REQUEST['offer'] ) ? absint( wp_unslash( $_REQUEST['offer'] ) ) : 0;
		$query    = isset( $_REQUEST['query'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['query'] ) ) : '';
		$type     = isset( $_REQUEST['type'] ) && HintCacheRepository::TYPE_NAME === sanitize_key( wp_unslash( (string) $_REQUEST['type'] ) )
			? HintCacheRepository::TYPE_NAME
			: HintCacheRepository::TYPE_EAN;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' !== trim( $query ) ) {
			return $this->hints->search( $type, $query );
		}

		$offer = $this->offers->find( $offer_id );

		return $this->hints->for_product( (int) ( $offer['product_id'] ?? 0 ) );
	}
}
