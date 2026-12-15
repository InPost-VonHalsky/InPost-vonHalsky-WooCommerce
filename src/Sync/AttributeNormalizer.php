<?php
/**
 * Attribute payload normalisation.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Sync;

use Inpost\VonHalsky\Support\ModelData;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises one category-attribute payload, including its embedded dictionary.
 *
 * Pure and static, for the same reason as CategoryTreeCollector: the `expectedValue` -> `required`
 * derivation and the dictionary extraction are one-line decisions with wide consequences, and in Magento
 * they are inline ternaries inside a 695-line service.
 *
 * There is no separate dictionary endpoint — options arrive nested inside the attribute, which is why
 * this class returns both in one pass.
 */
final class AttributeNormalizer {

	/**
	 * The expectedValue codes that mean the attribute must be supplied.
	 *
	 * The API (AttributeExpectedValueType) defines NULL_OR_ONE (optional), ONE (required), AT_LEAST_ONE
	 * (required) and ANY (the default: none, one or many values — optional). MANY and NULL_OR_MANY appear in
	 * no API version; they are only recognised defensively.
	 * Everything else, including ANY and any code added later, is optional: a false "required" blocks every
	 * offer in the category with an error the merchant cannot resolve, while a missed requirement surfaces as
	 * an API validation message that names the field.
	 */
	private const REQUIRED_CODES = array( 'ONE', 'AT_LEAST_ONE', 'MANY' );

	/**
	 * The expectedValue codes that permit more than one value: AT_LEAST_ONE and ANY in the API.
	 */
	private const MULTI_CODES = array( 'AT_LEAST_ONE', 'ANY', 'NULL_OR_MANY', 'MANY' );

	/**
	 * Normalise one attribute.
	 *
	 * @param mixed $item Raw attribute, or a category-attribute relation wrapping one.
	 *
	 * @return array{
	 *     inpost_attribute_id:string, name:string, type:string, expected_value:string,
	 *     description:string, required:bool, multi:bool, has_dictionary:bool,
	 *     dictionary:array<int, array{option_id:string, value:string}>
	 * }|array{} Empty array when the payload carries no attribute id.
	 */
	public static function normalize( mixed $item ): array {
		$data = self::to_array( $item );

		if ( array() === $data ) {
			return array();
		}

		// The relation shape wraps the attribute: { attribute: {...}, expectedValue: "ONE" }. Merge so the
		// relation's own fields (which carry the per-category requiredness) win over the attribute's.
		$attribute = $data;
		foreach ( array( 'attribute', 'categoryAttribute', 'definition' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$inner = self::to_array( $data[ $key ] );
				if ( array() !== $inner ) {
					$attribute = array_merge( $inner, array_filter( $data, static fn( $v ) => ! is_array( $v ) && null !== $v ) );
					break;
				}
			}
		}

		$id = self::first_string( $attribute, array( 'id', 'attributeId', 'attribute_id', 'inpost_attribute_id', 'uuid' ) );

		if ( '' === $id ) {
			return array();
		}

		$expected = strtoupper( self::first_string( $attribute, array( 'expectedValue', 'expected_value', 'cardinality' ) ) );
		$type     = strtoupper( self::first_string( $attribute, array( 'type', 'attributeType', 'valueType' ) ) );

		$dictionary = self::dictionary_of( $data, $attribute );

		return array(
			'inpost_attribute_id' => $id,
			'name'                => self::first_string( $attribute, array( 'name', 'attributeName', 'label', 'title' ) ),
			'type'                => $type,
			'expected_value'      => $expected,
			'description'         => self::first_string( $attribute, array( 'description', 'hint', 'help' ) ),
			'required'            => self::is_required( $expected, $attribute ),
			'multi'               => self::is_multi( $expected ),
			'has_dictionary'      => array() !== $dictionary,
			'dictionary'          => $dictionary,
		);
	}

	/**
	 * Normalise a list of attributes, dropping anything unusable.
	 *
	 * @param mixed $payload List, or a response envelope containing one.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function normalize_list( mixed $payload ): array {
		$data = self::to_array( $payload );

		foreach ( array( 'data', 'attributes', 'items', 'content', 'results' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				$data = $data[ $key ];
				break;
			}
		}

		if ( ! isset( $data[0] ) && array() !== $data ) {
			// A single attribute rather than a list.
			$data = array( $data );
		}

		$out  = array();
		$seen = array();

		foreach ( $data as $entry ) {
			$normalised = self::normalize( $entry );

			if ( array() === $normalised ) {
				continue;
			}

			$id = $normalised['inpost_attribute_id'];

			// The same attribute can legitimately appear twice in one category payload; keep the first, but
			// let a later occurrence contribute a dictionary the first one lacked.
			if ( isset( $seen[ $id ] ) ) {
				$index = $seen[ $id ];
				if ( array() === $out[ $index ]['dictionary'] && array() !== $normalised['dictionary'] ) {
					$out[ $index ]['dictionary']     = $normalised['dictionary'];
					$out[ $index ]['has_dictionary'] = true;
				}
				continue;
			}

			$seen[ $id ] = count( $out );
			$out[]       = $normalised;
		}

		return $out;
	}

	/**
	 * Whether an expectedValue code means the attribute is mandatory.
	 *
	 * @param string               $expected  Normalised expectedValue.
	 * @param array<string, mixed> $attribute Attribute data, for an explicit `required` flag.
	 */
	public static function is_required( string $expected, array $attribute = array() ): bool {
		// An explicit flag, when present, is authoritative.
		foreach ( array( 'required', 'isRequired', 'mandatory' ) as $key ) {
			if ( array_key_exists( $key, $attribute ) && null !== $attribute[ $key ] ) {
				return (bool) $attribute[ $key ];
			}
		}

		return in_array( $expected, self::REQUIRED_CODES, true );
	}

	/**
	 * Whether more than one value may be supplied.
	 *
	 * @param string $expected Normalised expectedValue.
	 */
	public static function is_multi( string $expected ): bool {
		return in_array( $expected, self::MULTI_CODES, true );
	}

	/**
	 * Normalise one dictionary option.
	 *
	 * @param mixed $option Raw option.
	 *
	 * @return array{option_id:string, value:string}|array{}
	 */
	public static function normalize_dictionary_option( mixed $option ): array {
		$data = self::to_array( $option );

		if ( array() === $data ) {
			// A bare string is a valid option: the value doubles as its own identifier.
			if ( is_scalar( $option ) && '' !== trim( (string) $option ) ) {
				$value = trim( (string) $option );

				return array(
					'option_id' => $value,
					'value'     => $value,
				);
			}

			return array();
		}

		$value = self::first_string( $data, array( 'value', 'name', 'label', 'text', 'displayValue' ) );
		$id    = self::first_string( $data, array( 'id', 'optionId', 'option_id', 'code', 'key', 'uuid' ) );

		if ( '' === $id ) {
			$id = $value;
		}

		if ( '' === $value ) {
			$value = $id;
		}

		if ( '' === $id ) {
			return array();
		}

		return array(
			'option_id' => $id,
			'value'     => $value,
		);
	}

	/**
	 * Extract the dictionary options from either the relation or the attribute.
	 *
	 * @param array<string, mixed> $relation  The outer payload.
	 * @param array<string, mixed> $attribute The merged attribute payload.
	 *
	 * @return array<int, array{option_id:string, value:string}>
	 */
	private static function dictionary_of( array $relation, array $attribute ): array {
		$candidates = array();

		foreach ( array( $relation, $attribute ) as $source ) {
			// Nested shape: the option list sits inside a dictionary object.
			foreach ( array( 'dictionary', 'valueDictionary' ) as $key ) {
				if ( isset( $source[ $key ] ) ) {
					$dictionary = self::to_array( $source[ $key ] );

					foreach ( array( 'options', 'values', 'data', 'items' ) as $inner ) {
						if ( isset( $dictionary[ $inner ] ) && is_array( $dictionary[ $inner ] ) ) {
							$candidates = $dictionary[ $inner ];
							break 3;
						}
					}

					// Or a bare list under `dictionary`.
					if ( isset( $dictionary[0] ) ) {
						$candidates = $dictionary;
						break 2;
					}
				}
			}

			// Flat shape: the option list sits directly on the payload.
			foreach ( array( 'options', 'dictionaryOptions', 'allowedValues', 'values' ) as $key ) {
				if ( isset( $source[ $key ] ) && is_array( $source[ $key ] ) && array() !== $source[ $key ] ) {
					$candidates = $source[ $key ];
					break 2;
				}
			}
		}

		$out  = array();
		$seen = array();

		foreach ( $candidates as $candidate ) {
			$option = self::normalize_dictionary_option( $candidate );

			if ( array() === $option || isset( $seen[ $option['option_id'] ] ) ) {
				continue;
			}

			$seen[ $option['option_id'] ] = true;
			$out[]                        = $option;
		}

		return $out;
	}

	/**
	 * Coerce to an array, including OpenAPI-generated models.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return array<mixed>
	 */
	private static function to_array( mixed $value ): array {
		return ModelData::to_array( $value );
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
