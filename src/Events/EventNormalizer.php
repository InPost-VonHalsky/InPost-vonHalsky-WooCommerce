<?php
/**
 * Event payload normalisation (F12).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Events;

use Inpost\VonHalsky\Support\ModelData;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an event payload into a canonical shape.
 *
 * Every field here has been observed under more than one name across the SDK revisions the two source modules
 * were written against — the PrestaShop port reads `$event['order_id']` and `$event['type']` from what its own
 * SDK models expose as camelCase, which is why its order-event processing quietly does nothing.
 *
 * An event without an id is dropped rather than processed: the id is the deduplication key, so an event without
 * one would be re-processed on every sweep forever.
 *
 * Pure and static.
 */
final class EventNormalizer {

	/**
	 * Normalise a list of events, newest first as the API returns them.
	 *
	 * @param mixed $payload Response payload.
	 *
	 * @return array<int, array{event_id:string, type:string, entity_id:string, external_id:string, occurred_at:?string}>
	 */
	public static function normalize_list( mixed $payload ): array {
		$entries = self::entries( $payload );

		$events = array();
		$seen   = array();

		foreach ( $entries as $entry ) {
			$event = self::normalize( $entry );

			if ( array() === $event ) {
				continue;
			}

			// A page can repeat an event; keeping the first occurrence preserves the newest-first ordering.
			if ( isset( $seen[ $event['event_id'] ] ) ) {
				continue;
			}

			$seen[ $event['event_id'] ] = true;
			$events[]                   = $event;
		}

		return $events;
	}

	/**
	 * Normalise one event.
	 *
	 * @param mixed $entry Raw event.
	 *
	 * @return array{event_id:string, type:string, entity_id:string, external_id:string, occurred_at:?string}|array{}
	 */
	public static function normalize( mixed $entry ): array {
		$data = self::to_array( $entry );

		if ( array() === $data ) {
			return array();
		}

		$event_id = self::first_string( $data, array( 'id', 'eventId', 'event_id', 'uuid' ) );

		if ( '' === $event_id ) {
			return array();
		}

		return array(
			'event_id'    => $event_id,
			// The API names the type after the stream (OfferEvent.offerEventType, OrderEvent.orderEventType);
			// without those keys every stored event had an empty type.
			'type'        => strtoupper(
				self::first_string( $data, array( 'offerEventType', 'orderEventType', 'type', 'eventType', 'event_type', 'name', 'status' ) )
			),
			'entity_id'   => self::entity_id( $data ),
			'external_id' => self::external_id( $data ),
			'occurred_at' => self::occurred_at( $data ),
		);
	}

	/**
	 * The seller's own id of the offer an event refers to.
	 *
	 * The API nests it with the subject ({ offer: { id, externalId } }); a top-level key is kept for older shapes.
	 *
	 * @param array<string, mixed> $data Event data.
	 */
	private static function external_id( array $data ): string {
		$keys   = array( 'externalId', 'external_id', 'sellerOfferId' );
		$direct = self::first_string( $data, $keys );

		if ( '' !== $direct ) {
			return $direct;
		}

		foreach ( array( 'offer', 'order' ) as $key ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}

			$nested = self::first_string( self::to_array( $data[ $key ] ), $keys );

			if ( '' !== $nested ) {
				return $nested;
			}
		}

		return '';
	}

	/**
	 * The id of the offer or order an event refers to.
	 *
	 * @param array<string, mixed> $data Event data.
	 */
	private static function entity_id( array $data ): string {
		$direct = self::first_string(
			$data,
			array(
				'offerId',
				'offer_id',
				'orderId',
				'order_id',
				'entityId',
				'entity_id',
				'resourceId',
				'subjectId',
			)
		);

		if ( '' !== $direct ) {
			return $direct;
		}

		// Some revisions nest the subject: { offer: { id: … } } or { order: { id: … } }.
		foreach ( array( 'offer', 'order', 'resource', 'subject', 'data' ) as $key ) {
			if ( ! isset( $data[ $key ] ) ) {
				continue;
			}

			$nested = self::to_array( $data[ $key ] );

			if ( array() === $nested ) {
				continue;
			}

			$id = self::first_string( $nested, array( 'id', 'offerId', 'orderId', 'uuid' ) );

			if ( '' !== $id ) {
				return $id;
			}
		}

		return '';
	}

	/**
	 * When the event happened.
	 *
	 * Returns the raw string; converting to a storage format is Query::to_utc()'s job, and doing it here would
	 * make this class depend on WordPress.
	 *
	 * @param array<string, mixed> $data Event data.
	 */
	private static function occurred_at( array $data ): ?string {
		// `occuredAt` is the API's own spelling; it is not a typo on our side.
		$value = self::first_string(
			$data,
			array( 'occuredAt', 'occurredAt', 'occured_at', 'occurred_at', 'createdAt', 'created_at', 'timestamp', 'date' )
		);

		return '' !== $value ? $value : null;
	}

	/**
	 * Pull the event list out of a response.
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

		foreach ( array( 'data', 'events', 'items', 'content', 'results' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				$inner = $data[ $key ];

				if ( isset( $inner[0] ) ) {
					return array_values( $inner );
				}

				// A single event wrapped in an envelope.
				return array() !== $inner ? array( $inner ) : array();
			}
		}

		// A bare single event.
		return '' !== self::first_string( $data, array( 'id', 'eventId', 'event_id' ) ) ? array( $data ) : array();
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
