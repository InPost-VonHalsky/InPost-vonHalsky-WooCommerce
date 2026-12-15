<?php
/**
 * Bulk-listing product-hint endpoint (F11).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Ajax;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Offer\ProductHintService;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Serves one product's category suggestion to the bulk-listing screen.
 *
 * One request per product, triggered by the merchant clicking "suggest" on a row blocked for lacking a
 * category — never called automatically for a whole batch, which is what keeps the interstitial screen
 * itself free of API calls (see ProductHintService).
 */
final class BulkListingAjax {

	/**
	 * Constructor.
	 *
	 * @param ProductHintService $hints Hint lookups.
	 */
	public function __construct( private ProductHintService $hints ) {}

	/**
	 * Register the endpoint.
	 */
	public function register(): void {
		add_action( 'wp_ajax_inpost_vh_product_hint', array( $this, 'suggest' ) );
	}

	/**
	 * Suggest a category for one product.
	 */
	public function suggest(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$product_id = isset( $_REQUEST['product_id'] ) ? absint( wp_unslash( $_REQUEST['product_id'] ) ) : 0;

		if ( $product_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Nieprawidłowy produkt.', 'inpost-vonhalsky' ) ), 400 );
		}

		$result = $this->hints->suggest( $product_id );

		wp_send_json_success(
			array(
				'available'      => $result['available'],
				'categoryName'   => $result['category_name'],
				'categoryPath'   => $result['category_path'],
				'attributeCount' => $result['attribute_count'],
				'mappingUrl'     => $result['available']
					? Menu::url( Menu::PAGE_CATEGORY_MAPPING, array( 'mapping' => $result['mapping_id'] ) )
					: '',
				'message'        => $result['message'],
			)
		);
	}
}
