<?php
/**
 * Shared conversion for API and SDK model data.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Converts model values and nested model objects to arrays without decoding nested strings.
 */
final class ModelData {

	/**
	 * Convert an API/model value to an array.
	 *
	 * @param mixed $value Value to convert.
	 *
	 * @return array<mixed>
	 */
	public static function to_array( mixed $value ): array {
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : null;
		}

		if ( $value instanceof \JsonSerializable ) {
			$value = $value->jsonSerialize();
		}

		if ( is_object( $value ) ) {
			$properties = get_object_vars( $value );
			$value      = isset( $properties['container'] ) && is_array( $properties['container'] )
				? $properties['container']
				: $properties;
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) || is_object( $item ) ) {
				$value[ $key ] = self::to_array( $item );
			}
		}

		return $value;
	}
}
