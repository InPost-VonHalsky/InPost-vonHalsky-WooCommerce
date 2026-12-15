<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Events;

use Inpost\VonHalsky\Events\EventNormalizer;
use InpostApi\ObjectSerializer;
use PHPUnit\Framework\TestCase;

/**
 * Events in the wire shape the API sends, through the SDK models the plugin receives.
 *
 * On stage every stored event had an empty type: the API names it offerEventType / orderEventType.
 */
final class EventNormalizerTest extends TestCase {

	public function test_offer_event_keeps_type_offer_id_and_external_id(): void {
		$event = ObjectSerializer::deserialize(
			json_decode( '{"id":"evt-1","offerEventType":"PUBLISHED","occurredAt":"2026-09-23T21:25:57Z","offer":{"id":"offer-1","externalId":"shop-7"}}' ),
			'\InpostApi\Model\OfferEvent'
		);

		$normalized = EventNormalizer::normalize( $event );

		self::assertSame( 'evt-1', $normalized['event_id'] );
		self::assertSame( 'PUBLISHED', $normalized['type'] );
		self::assertSame( 'offer-1', $normalized['entity_id'] );
		self::assertSame( 'shop-7', $normalized['external_id'] );
	}

	public function test_order_event_keeps_type_and_order_id(): void {
		$event = ObjectSerializer::deserialize(
			json_decode( '{"id":"evt-2","orderEventType":"CANCELLED","occurredAt":"2026-09-23T21:25:57Z","order":{"id":"order-1"}}' ),
			'\InpostApi\Model\OrderEvent'
		);

		$normalized = EventNormalizer::normalize( $event );

		self::assertSame( 'CANCELLED', $normalized['type'] );
		self::assertSame( 'order-1', $normalized['entity_id'] );
		self::assertSame( '', $normalized['external_id'] );
	}
}
