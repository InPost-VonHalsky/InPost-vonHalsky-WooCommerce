<?php
/**
 * Product-hint payload normalisation (F11).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

defined( 'ABSPATH' ) || exit;

/**
 * Turns InPost's "offer hint" response (`offers.hint`, looked up by EAN or name) into a canonical shape.
 *
 * The endpoint answers "does InPost already know this product?" for the bulk-listing screen: a product
 * blocked for lacking a category mapping can often still be pointed at the right InPost category, because
 * InPost's own catalogue already has it under that EAN. This class only extracts that category id (and how
 * many attribute values came with it) — resolving the id against the locally synced tree, and everything
 * about whether/how to call the API, is ProductHintService's job, which is why this stays pure and static.
 *
 * The response can be a page of several candidate hints; only the first one that actually names a category
 * is used; a candidate with no category id is not a wrong answer, it is InPost saying "no match."
 */
final class ProductHintNormalizer {

	/**
	 * The first usable hint in a response, if any.
	 *
	 * @param mixed $payload Response payload.
	 *
	 * @return array{category_id:string, product_name:string, attribute_count:int}|array{}
	 */
	public static function first( mixed $payload ): array {
		foreach ( self::entries( $payload ) as $entry ) {
			$hint = self::normalize( $entry );

			if ( array() !== $hint ) {
				return $hint;
			}
		}

		return array();
	}

	/**
	 * Every usable hint in a response, in the API's order (GOKINT-1144: the merchant picks one).
	 *
	 * @param mixed $payload Response payload.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( mixed $payload ): array {
		$hints = array();

		foreach ( self::entries( $payload ) as $entry ) {
			$hint = self::normalize( $entry );

			if ( array() !== $hint ) {
				$hints[] = $hint;
			}
		}

		return $hints;
	}

	/**
	 * Normalise one hint entry.
	 *
	 * Besides the category, carries what HintApplyService copies into an offer: product id (to pick a hint
	 * again), brand, model, super model, manufacturer number, EAN, dimensions, and the attribute values
	 * as `[{id, values[]}]`. Plain arrays only, so the result can be cached as JSON.
	 *
	 * @param mixed $entry Raw hint.
	 *
	 * @return array{category_id:string, product_name:string, attribute_count:int, product_id:string, brand:string, model:string, super_model:string, manufacturer_product_number:string, ean:string, attributes:array<int, array{id:string, values:array<int, string>}>, dimension:array<string, int>}|array{}
	 */
	public static function normalize( mixed $entry ): array {
		$data = self::to_array( $entry );

		// Some SDK revisions nest the product under `product`; others answer with the product fields
		// directly at the top level.
		$product = isset( $data['product'] ) ? self::to_array( $data['product'] ) : $data;

		$category_id = self::first_string( $product, array( 'categoryId', 'category_id' ) );

		if ( '' === $category_id ) {
			return array();
		}

		$attributes = array();

		foreach ( is_array( $product['attributes'] ?? null ) ? $product['attributes'] : array() as $raw ) {
			$attribute = self::to_array( $raw );
			$id        = self::first_string( $attribute, array( 'id' ) );
			$values    = $attribute['values'] ?? array();
			$values    = array_values(
				array_filter(
					array_map( static fn( $v ): string => is_scalar( $v ) ? trim( (string) $v ) : '', is_array( $values ) ? $values : array( $values ) ),
					static fn( string $v ): bool => '' !== $v
				)
			);

			if ( '' !== $id && array() !== $values ) {
				$attributes[] = array(
					'id'     => $id,
					'values' => $values,
				);
			}
		}

		$dimension = array();

		foreach ( self::to_array( $product['dimension'] ?? null ) as $key => $value ) {
			if ( in_array( $key, array( 'width', 'height', 'length', 'weight' ), true ) && is_numeric( $value ) && (int) $value > 0 ) {
				$dimension[ $key ] = (int) $value;
			}
		}

		return array(
			'category_id'                 => $category_id,
			'product_name'                => self::first_string( $product, array( 'name' ) ),
			'attribute_count'             => count( $attributes ),
			'product_id'                  => self::first_string( $product, array( 'productId', 'product_id', 'id' ) ),
			'brand'                       => self::first_string( $product, array( 'brand' ) ),
			'model'                       => self::first_string( $product, array( 'model' ) ),
			'super_model'                 => self::first_string( $product, array( 'superModel', 'super_model' ) ),
			'manufacturer_product_number' => self::first_string( $product, array( 'manufacturerProductNumber', 'manufacturer_product_number' ) ),
			'ean'                         => self::first_string( $product, array( 'ean' ) ),
			'attributes'                  => $attributes,
			'dimension'                   => $dimension,
		);
	}

	/**
	 * Pull the list of candidate hints out of a response envelope.
	 *
	 * @param mixed $payload Payload.
	 *
	 * @return array<int, mixed>
	 */
	private static function entries( mixed $payload ): array {
		$data = self::to_array( $payload );

		if ( array() === $data ) {
			return array();
		}

		if ( isset( $data[0] ) ) {
			return array_values( $data );
		}

		foreach ( array( 'data', 'hints', 'items', 'results' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				return array_values( $data[ $key ] );
			}
		}

		// A bare single hint, already unwrapped.
		return array( $data );
	}

	/**
	 * Coerce to an array, including OpenAPI-generated models.
	 *
	 * `get_object_vars()` only sees a model's protected `$container` when called from inside the model's
	 * own class — from here (an unrelated class) it always comes back empty, container or not. So the
	 * getter fallback below is not a rare edge case, it is the path every real SDK model actually takes;
	 * an array is only handed in directly by tests or an already-decoded JSON body.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return array<mixed>
	 */
	private static function to_array( mixed $value ): array {
		if ( is_array( $value ) ) {
			return $value;
		}

		if ( is_object( $value ) ) {
			$vars = get_object_vars( $value );

			if ( isset( $vars['container'] ) && is_array( $vars['container'] ) ) {
				return $vars['container'];
			}

			if ( array() !== $vars ) {
				return $vars;
			}

			return self::from_getters( $value );
		}

		if ( is_string( $value ) && '' !== trim( $value ) ) {
			$decoded = json_decode( $value, true );

			return is_array( $decoded ) ? $decoded : array();
		}

		return array();
	}

	/**
	 * Build an array from a hint/product-hint model's public getters.
	 *
	 * Covers `Hints` (getData), `Hint` (getProduct) and `ProductHint` (getCategoryId/getName/getAttributes)
	 * in one pass — a class that lacks a given method is simply skipped, rather than needing one map per
	 * model class.
	 *
	 * @param object $model Model instance.
	 *
	 * @return array<string, mixed>
	 */
	private static function from_getters( object $model ): array {
		$out = array();

		$map = array(
			'data'                        => 'getData',
			'product'                     => 'getProduct',
			'product_id'                  => 'getProductId',
			'category_id'                 => 'getCategoryId',
			'name'                        => 'getName',
			'brand'                       => 'getBrand',
			'model'                       => 'getModel',
			'super_model'                 => 'getSuperModel',
			'manufacturer_product_number' => 'getManufacturerProductNumber',
			'ean'                         => 'getEan',
			'attributes'                  => 'getAttributes',
			'dimension'                   => 'getDimension',
			'id'                          => 'getId',
			'values'                      => 'getValues',
			'width'                       => 'getWidth',
			'height'                      => 'getHeight',
			'length'                      => 'getLength',
			'weight'                      => 'getWeight',
		);

		foreach ( $map as $key => $method ) {
			if ( method_exists( $model, $method ) ) {
				$out[ $key ] = $model->{$method}();
			}
		}

		return array_filter( $out, static fn( $value ) => null !== $value );
	}

	/**
	 * First non-empty string among candidate keys.
	 *
	 * @param array<mixed> $data Data.
	 * @param string[]     $keys Candidate keys.
	 */
	private static function first_string( array $data, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$value = trim( (string) $data[ $key ] );

				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}
}
