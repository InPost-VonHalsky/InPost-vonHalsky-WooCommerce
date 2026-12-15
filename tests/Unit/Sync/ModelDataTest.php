<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Sync;

use Inpost\VonHalsky\Support\ModelData;
use Inpost\VonHalsky\Sync\AttributeNormalizer;
use InpostApi\ObjectSerializer;
use PHPUnit\Framework\TestCase;

final class ModelDataTest extends TestCase {
	public function test_attribute_normalizer_reads_sdk_models_deserialized_from_api_fixture(): void {
		$fixture = file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/scoped-sdk/attribute-definitions.json' );
		self::assertIsString( $fixture );

		$models = ObjectSerializer::deserialize( $fixture, '\\InpostApi\\Model\\AttributeDefinition[]' );
		$rows   = AttributeNormalizer::normalize_list( $models );

		self::assertCount( 1, $rows );
		self::assertSame( '1745777e-c34d-40b3-bb94-6451abf7aca7', $rows[0]['inpost_attribute_id'] );
		self::assertSame( 'NUMERIC_FLOAT', $rows[0]['type'] );
	}

	public function test_nested_models_are_converted_but_nested_strings_are_not_decoded(): void {
		$model = new class implements \JsonSerializable {
			public function jsonSerialize(): mixed {
				return (object) array(
					'child'  => (object) array( 'value' => 'kept' ),
					'string' => '{"value":"not-decoded"}',
				);
			}
		};

		self::assertSame(
			array(
				'child'  => array( 'value' => 'kept' ),
				'string' => '{"value":"not-decoded"}',
			),
			ModelData::to_array( $model )
		);
	}
}
