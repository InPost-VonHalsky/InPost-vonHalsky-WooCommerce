<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Mapping;

use Inpost\VonHalsky\Mapping\DictionaryValueMatcher;
use PHPUnit\Framework\TestCase;

/**
 * GOKINT-1138: a shop value to an InPost dictionary option.
 */
final class DictionaryValueMatcherTest extends TestCase {

	/**
	 * @var array<int, array{option_id:string, value:string}>
	 */
	private const OPTIONS = array(
		array(
			'option_id' => 'opt-blue',
			'value'     => 'Niebieski',
		),
		array(
			'option_id' => 'opt-yellow',
			'value'     => 'Żółty',
		),
		array(
			'option_id' => 'opt-dark-blue',
			'value'     => 'Ciemno niebieski',
		),
	);

	public function test_label_matches_ignoring_case_and_spaces(): void {
		self::assertSame( 'opt-blue', DictionaryValueMatcher::match( self::OPTIONS, '  NIEBIESKI ' )['option_id'] );
		self::assertSame( 'opt-dark-blue', DictionaryValueMatcher::match( self::OPTIONS, 'ciemno   niebieski' )['option_id'] );
	}

	public function test_label_matches_without_polish_diacritics(): void {
		self::assertSame( 'opt-yellow', DictionaryValueMatcher::match( self::OPTIONS, 'zolty' )['option_id'] );
	}

	public function test_option_id_itself_matches(): void {
		self::assertSame( 'opt-blue', DictionaryValueMatcher::match( self::OPTIONS, 'opt-blue' )['option_id'] );
	}

	/**
	 * The ticket's acceptance case: "granatowy" mapped to "niebieski" goes out as the "niebieski" option.
	 */
	public function test_manual_mapping_wins(): void {
		$match = DictionaryValueMatcher::match( self::OPTIONS, 'Granatowy', array( 'granatowy' => 'opt-blue' ) );

		self::assertSame( 'opt-blue', $match['option_id'] );
		self::assertSame( 'Niebieski', $match['label'] );
		self::assertSame( DictionaryValueMatcher::MATCH_MANUAL, $match['how'] );
	}

	public function test_manual_mapping_to_a_deactivated_option_does_not_resolve(): void {
		self::assertNull( DictionaryValueMatcher::match( self::OPTIONS, 'Granatowy', array( 'granatowy' => 'opt-gone' ) ) );
	}

	public function test_unknown_or_blank_value_has_no_match(): void {
		self::assertNull( DictionaryValueMatcher::match( self::OPTIONS, 'Granatowy' ) );
		self::assertNull( DictionaryValueMatcher::match( self::OPTIONS, '   ' ) );
		self::assertNull( DictionaryValueMatcher::match( array(), 'Niebieski' ) );
	}

	public function test_normalize_is_the_stored_key(): void {
		self::assertSame( 'ciemno niebieski', DictionaryValueMatcher::normalize( "  Ciemno\tNiebieski " ) );
	}
}
