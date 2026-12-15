<?php
/**
 * Matches shop values to InPost dictionary options (GOKINT-1138).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Mapping;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the InPost dictionary option for a shop value.
 *
 * In order: the merchant's own mapping for the value (shop value -> option), then the option whose label equals
 * the value, then the option whose id equals it (a value stored as the id itself). Comparison ignores case,
 * surrounding spaces and repeated spaces. Only active options count: an option InPost deactivated is neither
 * proposed nor sent.
 *
 * Kept free of WordPress and of the database; ValueMapRepository and AttributeMappingRepository feed it.
 */
final class DictionaryValueMatcher {

	public const MATCH_MANUAL = 'manual';
	public const MATCH_AUTO   = 'auto';

	/**
	 * Normalised form used for every comparison and as the stored key of a mapping.
	 *
	 * @param string $value Value.
	 */
	public static function normalize( string $value ): string {
		$collapsed = preg_replace( '/\s+/u', ' ', trim( $value ) );

		return mb_strtolower( is_string( $collapsed ) ? $collapsed : trim( $value ) );
	}

	/**
	 * A normalised value without Polish diacritics.
	 *
	 * @param string $normalized Output of normalize().
	 */
	private static function fold( string $normalized ): string {
		return strtr(
			$normalized,
			array(
				'ą' => 'a',
				'ć' => 'c',
				'ę' => 'e',
				'ł' => 'l',
				'ń' => 'n',
				'ó' => 'o',
				'ś' => 's',
				'ź' => 'z',
				'ż' => 'z',
			)
		);
	}

	/**
	 * Match one value.
	 *
	 * @param array<int, array{option_id:string, value:string}> $options Active dictionary options.
	 * @param string                                            $value   Shop value.
	 * @param array<string, string>                             $manual  Merchant mapping: normalised value => option id.
	 *
	 * @return array{option_id:string, label:string, how:string}|null Null when nothing matches.
	 */
	public static function match( array $options, string $value, array $manual = array() ): ?array {
		$needle = self::normalize( $value );

		if ( '' === $needle || array() === $options ) {
			return null;
		}

		$by_id = array();

		foreach ( $options as $option ) {
			$by_id[ (string) $option['option_id'] ] = (string) $option['value'];
		}

		// A mapping to an option InPost has since deactivated no longer resolves.
		if ( isset( $manual[ $needle ] ) && isset( $by_id[ $manual[ $needle ] ] ) ) {
			return array(
				'option_id' => $manual[ $needle ],
				'label'     => $by_id[ $manual[ $needle ] ],
				'how'       => self::MATCH_MANUAL,
			);
		}

		foreach ( $options as $option ) {
			if ( self::normalize( (string) $option['value'] ) === $needle ) {
				return array(
					'option_id' => (string) $option['option_id'],
					'label'     => (string) $option['value'],
					'how'       => self::MATCH_AUTO,
				);
			}
		}

		// The old lookup ran in SQL, whose collation also ignored Polish diacritics ("zolty" found "żółty");
		// that still matches, but only after an exact label match had its chance.
		$folded = self::fold( $needle );

		foreach ( $options as $option ) {
			if ( self::fold( self::normalize( (string) $option['value'] ) ) === $folded ) {
				return array(
					'option_id' => (string) $option['option_id'],
					'label'     => (string) $option['value'],
					'how'       => self::MATCH_AUTO,
				);
			}
		}

		foreach ( $options as $option ) {
			if ( mb_strtolower( (string) $option['option_id'] ) === $needle ) {
				return array(
					'option_id' => (string) $option['option_id'],
					'label'     => (string) $option['value'],
					'how'       => self::MATCH_AUTO,
				);
			}
		}

		return null;
	}
}
