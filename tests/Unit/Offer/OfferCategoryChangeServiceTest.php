<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Offer\OfferCategoryChangeService;
use PHPUnit\Framework\TestCase;

/**
 * GOKINT-1136: which attributes of the old category carry over to the new one.
 */
final class OfferCategoryChangeServiceTest extends TestCase {

	public function test_same_attribute_id_carries_over(): void {
		$pairs = OfferCategoryChangeService::pair(
			array( $this->definition( 'a-1', 'Kolor', 'DICTIONARY', 1 ) ),
			array( $this->definition( 'a-1', 'Barwa', 'DICTIONARY', 1 ) )
		);

		self::assertSame( array( 'a-1' => array( 'id' => 'a-1', 'attribute_id' => 1 ) ), $pairs );
	}

	/**
	 * InPost defines "Kolor" separately in every category, under its own id.
	 */
	public function test_same_name_and_type_carries_over_across_ids(): void {
		$pairs = OfferCategoryChangeService::pair(
			array( $this->definition( 'old-colour', 'Kolor ', 'DICTIONARY', 1 ) ),
			array( $this->definition( 'new-colour', 'kolor', 'dictionary', 2 ) )
		);

		self::assertSame( array( 'old-colour' => array( 'id' => 'new-colour', 'attribute_id' => 2 ) ), $pairs );
	}

	public function test_same_name_with_another_type_is_dropped(): void {
		$pairs = OfferCategoryChangeService::pair(
			array( $this->definition( 'old-size', 'Rozmiar', 'DICTIONARY', 1 ) ),
			array( $this->definition( 'new-size', 'Rozmiar', 'NUMBER', 2 ) )
		);

		self::assertSame( array(), $pairs );
	}

	public function test_id_match_wins_over_a_name_match(): void {
		$pairs = OfferCategoryChangeService::pair(
			array( $this->definition( 'a-1', 'Kolor', 'DICTIONARY', 1 ) ),
			array(
				$this->definition( 'a-2', 'Kolor', 'DICTIONARY', 2 ),
				$this->definition( 'a-1', 'Kolor główny', 'DICTIONARY', 1 ),
			)
		);

		self::assertSame( 'a-1', $pairs['a-1']['id'] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function definition( string $id, string $name, string $type, int $attribute_id ): array {
		return array(
			'inpost_attribute_id' => $id,
			'attribute_id'        => $attribute_id,
			'name'                => $name,
			'type'                => $type,
		);
	}
}
