<?php
/**
 * Offer payload assembly (F09).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Offer\Validation\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a stored offer aggregate into the JSON body InPost expects.
 *
 * Field lengths are clamped rather than left to fail: the API enforces maxLength and rejects the entire
 * payload when one field overflows, so a 300-character product name would cost the merchant a publication
 * for a cosmetic reason. Clamping converts that into a silently shortened name.
 *
 * Dictionary values are resolved from labels to option ids here, because the merchant's mapping points at a
 * WooCommerce term whose name is human text ("Czerwony") while the API wants the option identifier. Magento
 * does this in a dedicated transformer for the same reason.
 *
 * `images` is not in the OpenAPI copy shipped with the Magento module — that spec is an older revision
 * ("InPost Fresh API 1.1.0") than the PrestaShop port's ("InPost Buy API 1.2.1"). The field is real and
 * required; the local spec is simply stale, which is worth knowing before trusting it.
 */
final class OfferPayloadBuilder {

	private const MAX_NAME        = 255;
	private const MAX_DESCRIPTION = 8000;
	private const MAX_BRAND       = 255;
	private const MAX_MODEL       = 100;
	private const MAX_SKU         = 191;

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings   Settings.
	 * @param AttributeMappingRepository $attributes Attribute mappings.
	 * @param ImageCollector             $images     Image collector.
	 */
	public function __construct(
		private Settings $settings,
		private AttributeMappingRepository $attributes,
		private ImageCollector $images
	) {}

	/**
	 * Build the payload.
	 *
	 * @param array<string, mixed> $offer      Aggregate.
	 * @param \WC_Product|null     $product    Linked product.
	 * @param bool                 $for_update Whether the payload is for an existing offer PATCH.
	 *
	 * @return array<string, mixed>
	 */
	public function build( array $offer, ?\WC_Product $product = null, bool $for_update = false ): array {
		$stored = is_array( $offer['product'] ?? null ) ? $offer['product'] : array();
		$price  = is_array( $offer['price'] ?? null ) ? $offer['price'] : array();
		$stock  = is_array( $offer['stock'] ?? null ) ? $offer['stock'] : array();

		$payload = array(
			'product' => $this->product_block( $offer, $stored, $product ),
			'stock'   => array(
				'quantity' => max( 0, (int) ( $stock['quantity'] ?? 0 ) ),
				'unit'     => (string) ( $stock['unit'] ?? 'UNIT' ),
			),
			'price'   => array(
				'grossPrice'  => array(
					// A string rather than a float: JSON floats round, and a price is money.
					'amount'   => number_format( (float) ( $price['gross_price_amount'] ?? 0 ), 2, '.', '' ),
					'currency' => (string) ( $price['gross_price_currency'] ?? get_woocommerce_currency() ),
				),
				// Required and non-nullable: without it InPost rejects the whole offer with HTTP 400.
				'taxRateInfo' => $this->tax_rate_info( $price, $product ),
			),
		);

		$external_id = (string) ( $offer['external_id'] ?? '' );

		if ( '' !== $external_id ) {
			$payload['externalId'] = Rules::clamp( $external_id, 191 );
		}

		$shipping_time = $offer['shipping_time'] ?? null;

		if ( null !== $shipping_time && '' !== $shipping_time ) {
			// An object, not a number: InPost answers a bare integer with HTTP 400 ("Cannot construct instance of
			// ShippingTime ... from Number value"). SDK model ShippingTime { daysToShip }.
			$payload['shippingTime'] = array( 'daysToShip' => (int) $shipping_time );
		}

		$affiliation = (string) ( $offer['affiliation_product_url'] ?? '' );

		if ( '' !== $affiliation ) {
			$payload['affiliationProductUrl'] = $affiliation;
		}

		$post_sale = $this->post_sale_block( $offer );

		if ( array() !== $post_sale ) {
			$payload['postSale'] = $post_sale;
		}
		$gpsr = $this->gpsr_block( $offer, $for_update );

		if ( array() !== $gpsr ) {
			$payload['gpsr'] = $gpsr;
		}

		if ( $product instanceof \WC_Product ) {
			$collected = $this->images->collect( $product );

			if ( array() !== $collected['images'] ) {
				$payload['images'] = $collected['images'];
			}
		}

		/**
		 * Filter the offer payload before it is sent.
		 *
		 * @param array<string, mixed> $payload Payload.
		 * @param array<string, mixed> $offer   Aggregate.
		 */
		return (array) apply_filters( 'inpost_vh_offer_payload', $payload, $offer );
	}

	/**
	 * The tax rate label: the product's current rate, else the stored snapshot, else the configured default.
	 *
	 * @param array<string, mixed> $price   Stored price satellite.
	 * @param \WC_Product|null     $product Linked product.
	 */
	private function tax_rate_info( array $price, ?\WC_Product $product ): string {
		if ( $product instanceof \WC_Product ) {
			return TaxRateInfo::for_product( $product, $this->settings );
		}

		$stored = TaxRateInfo::normalize( (string) ( $price['tax_rate_info'] ?? '' ) );

		return '' !== $stored ? $stored : TaxRateInfo::fallback( $this->settings );
	}

	/**
	 * The product block.
	 *
	 * @param array<string, mixed> $offer   Aggregate.
	 * @param array<string, mixed> $stored  Stored product row.
	 * @param \WC_Product|null     $product Product, for mapped attribute values the offer lacks.
	 *
	 * @return array<string, mixed>
	 */
	private function product_block( array $offer, array $stored, ?\WC_Product $product ): array {
		$block = array(
			'name'        => Rules::clamp( (string) ( $stored['name'] ?? '' ), self::MAX_NAME ),
			'description' => Rules::clamp( $this->plain_text( (string) ( $stored['description'] ?? '' ) ), self::MAX_DESCRIPTION ),
			'brand'       => Rules::clamp( (string) ( $stored['brand'] ?? '' ), self::MAX_BRAND ),
			'categoryId'  => (string) ( $offer['inpost_category_id'] ?? '' ),
		);

		$dimension = $this->dimension_block( $stored );

		if ( array() !== $dimension ) {
			$block['dimension'] = $dimension;
		}

		foreach (
			array(
				'model'                     => array( 'model', self::MAX_MODEL ),
				'superModel'                => array( 'super_model', self::MAX_MODEL ),
				'sku'                       => array( 'sku', self::MAX_SKU ),
				'ean'                       => array( 'ean', 64 ),
				'manufacturerProductNumber' => array( 'manufacturer_product_number', 100 ),
			) as $api_key => $spec
		) {
			$value = trim( (string) ( $stored[ $spec[0] ] ?? '' ) );

			// Omitted rather than sent empty: the API validates the shape of present fields, and an empty
			// string is not the same as absent.
			if ( '' !== $value ) {
				$block[ $api_key ] = Rules::clamp( $value, (int) $spec[1] );
			}
		}

		$attributes = $this->attribute_block( $offer, $product );

		if ( array() !== $attributes ) {
			$block['attributes'] = $attributes;
		}

		return $block;
	}

	/**
	 * The dimension block, holding only the values the offer actually has.
	 *
	 * Every field of the API's Dimension object is optional, each with a minimum of 1 (OpenAPI 1.7.1 and SDK
	 * 1.7), so a missing value is omitted rather than sent as 0, which the API would reject. With nothing to
	 * send, the caller drops the whole object. Partial dimensions are therefore sent as they are: InPost
	 * accepts them, and only some categories may later reject an offer without them in catalogue review.
	 *
	 * @param array<string, mixed> $stored Stored product row.
	 *
	 * @return array<string, int> Millimetres and grams, matching the stored columns and the API contract.
	 */
	private function dimension_block( array $stored ): array {
		$missing   = Rules::missing_dimensions(
			array(
				'width'  => $stored['dimension_width'] ?? null,
				'height' => $stored['dimension_height'] ?? null,
				'length' => $stored['dimension_length'] ?? null,
				'weight' => $stored['dimension_weight'] ?? null,
			)
		);
		$dimension = array();

		foreach ( array( 'width', 'height', 'length', 'weight' ) as $key ) {
			if ( ! in_array( $key, $missing, true ) ) {
				$dimension[ $key ] = (int) $stored[ 'dimension_' . $key ];
			}
		}

		return $dimension;
	}

	/**
	 * The attribute list, with dictionary labels resolved to option ids.
	 *
	 * Stored values first; for an attribute the offer holds no value for, the product's mapped value
	 * (AttributeMappingRepository::effective_values(), the same rows the validator checks).
	 *
	 * @param array<string, mixed> $offer   Aggregate.
	 * @param \WC_Product|null     $product Product.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function attribute_block( array $offer, ?\WC_Product $product ): array {
		$language    = $this->settings->api_language();
		$category_id = (string) ( $offer['inpost_category_id'] ?? '' );
		$definitions = null !== $product && '' !== $category_id ? $this->attributes->for_category( $category_id, $language ) : array();
		$rows        = $this->attributes->effective_values( (array) ( $offer['attributes'] ?? array() ), $definitions, $product );
		$out         = array();

		foreach ( $rows as $row ) {
			$uuid = (string) ( $row['inpost_attribute_id'] ?? '' );

			if ( '' === $uuid ) {
				continue;
			}

			$attribute_id = (int) ( $row['attribute_id'] ?? 0 );
			$values       = array();

			foreach ( (array) ( $row['values'] ?? array() ) as $value ) {
				$value = trim( (string) $value );

				if ( '' === $value ) {
					continue;
				}

				if ( $attribute_id > 0 && array() !== $this->attributes->options( $attribute_id, $language ) ) {
					$option_id = $this->attributes->resolve_option_id( $attribute_id, $value, $language );

					// A dictionary attribute only takes its options. A value with no option is left out rather
					// than sent for InPost to reject the whole offer (GOKINT-1138); the validator reports it,
					// and blocks the send when the attribute is required.
					if ( null !== $option_id ) {
						$values[] = $option_id;
					}

					continue;
				}

				// Not a dictionary attribute: sent as typed.
				$values[] = $value;
			}

			if ( array() === $values ) {
				continue;
			}

			// AttributeValue { id, values } in the SDK contract; `attributeId` was not a field InPost reads.
			$out[] = array(
				'id'     => $uuid,
				'values' => array_values( array_unique( $values ) ),
			);
		}

		return $out;
	}

	/**
	 * The post-sale policies block, falling back to the configured defaults.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<string, mixed>
	 */
	private function post_sale_block( array $offer ): array {
		$return    = trim( (string) ( $offer['post_sale_return_policy'] ?? '' ) );
		$complaint = trim( (string) ( $offer['post_sale_complaint_policy'] ?? '' ) );

		if ( '' === $return ) {
			$return = trim( $this->settings->get_string( Settings::RETURN_POLICY ) );
		}

		if ( '' === $complaint ) {
			$complaint = trim( $this->settings->get_string( Settings::COMPLAINT_POLICY ) );
		}

		$block = array();

		// ReturnPolicy / ComplaintPolicy are objects with a description, not bare strings.
		if ( '' !== $return ) {
			$block['returnPolicy'] = array( 'description' => $return );
		}

		if ( '' !== $complaint ) {
			$block['complaintPolicy'] = array( 'description' => $complaint );
		}

		return $block;
	}

	/**
	 * The GPSR block, including the manufacturer.
	 *
	 * @param array<string, mixed> $offer      Aggregate.
	 * @param bool                 $for_update Whether the payload is for an existing offer PATCH.
	 *
	 * @return array<string, mixed>
	 */
	private function gpsr_block( array $offer, bool $for_update ): array {
		$gpsr    = is_array( $offer['gpsr'] ?? null ) ? $offer['gpsr'] : array();
		$manuals = $this->manual_block( $offer );

		if ( ! empty( $gpsr['does_not_require_info'] ) ) {
			// The exemption is itself the statement; sending manufacturer data alongside it is contradictory.
			$block = array( 'doesNotRequireGpsrInfo' => true );

			if ( $for_update ) {
				$block['manuals'] = $manuals;
			}

			return $block;
		}

		$manufacturer = is_array( $offer['manufacturer'] ?? null ) ? $offer['manufacturer'] : array();

		$block = array(
			'ceMarking' => ! empty( $gpsr['ce_marking'] ),
		);

		$safety = trim( (string) ( $gpsr['safety_information'] ?? '' ) );

		if ( '' !== $safety ) {
			$block['safetyInformation'] = $safety;
		}

		$batch = trim( (string) ( $gpsr['batch_number'] ?? '' ) );

		if ( '' !== $batch ) {
			$block['batchNumber'] = Rules::clamp( $batch, 500 );
		}

		$manufacturer_block = $this->manufacturer_block( $manufacturer );

		if ( array() !== $manufacturer_block ) {
			$block['manufacturer'] = $manufacturer_block;
		}

		if ( array() !== $manuals || $for_update ) {
			$block['manuals'] = $manuals;
		}

		return $block;
	}

	/**
	 * The manufacturer sub-block.
	 *
	 * @param array<string, mixed> $manufacturer Stored manufacturer row.
	 *
	 * @return array<string, mixed>
	 */
	private function manufacturer_block( array $manufacturer ): array {
		$name = trim( (string) ( $manufacturer['name'] ?? '' ) );

		if ( '' === $name ) {
			return array();
		}

		$block = array( 'name' => Rules::clamp( $name, 255 ) );

		$address = array();

		foreach (
			array(
				// SDK Address field names; buildingNumber/apartmentNumber/postalCode are not part of it.
				'street'      => 'address_street',
				'building'    => 'address_building_number',
				'flat'        => 'address_apartment_number',
				'city'        => 'address_city',
				'postCode'    => 'address_postal_code',
				'countryCode' => 'address_country_code',
			) as $api_key => $column
		) {
			$value = trim( (string) ( $manufacturer[ $column ] ?? '' ) );

			if ( '' !== $value ) {
				$address[ $api_key ] = 'countryCode' === $api_key ? strtoupper( $value ) : $value;
			}
		}

		if ( array() !== $address ) {
			$block['address'] = $address;
		}

		// The SDK Manufacturer has no website field (1.2.0 nor 1.7.0), so the stored website stays local.
		foreach ( array(
			'email' => 'email',
			'phone' => 'phone',
		) as $api_key => $column ) {
			$value = trim( (string) ( $manufacturer[ $column ] ?? '' ) );

			if ( '' !== $value ) {
				$block[ $api_key ] = $value;
			}
		}

		return $block;
	}

	/**
	 * The manuals list.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function manual_block( array $offer ): array {
		$out = array();

		foreach ( (array) ( $offer['manuals'] ?? array() ) as $manual ) {
			$url = trim( (string) ( $manual['url'] ?? '' ) );

			if ( '' === $url ) {
				continue;
			}

			$out[] = array(
				'title' => Rules::clamp( (string) ( $manual['title'] ?? '' ), 255 ),
				'url'   => $url,
			);
		}

		return $out;
	}

	/**
	 * Reduce stored HTML to plain text.
	 *
	 * WooCommerce descriptions contain block markup and shortcodes; sending those verbatim puts raw markup in
	 * the marketplace listing.
	 *
	 * @param string $html Description HTML.
	 */
	private function plain_text( string $html ): string {
		$text = strip_shortcodes( $html );
		$text = wp_strip_all_tags( $text, false );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// Collapse the whitespace block markup leaves behind, but keep paragraph breaks.
		$text = (string) preg_replace( '/[ \t]+/', ' ', $text );
		$text = (string) preg_replace( '/(\R){3,}/', "\n\n", $text );

		return trim( $text );
	}
}
