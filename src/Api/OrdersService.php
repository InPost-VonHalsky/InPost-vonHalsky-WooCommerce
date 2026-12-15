<?php
/**
 * Order endpoints.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and acknowledges marketplace orders.
 *
 * The page cap is the one hard constraint worth stating: the orders endpoint rejects `limit` above 30, unlike
 * events which allow 100. Both source modules clamp it, and a request over the cap fails rather than being
 * silently reduced — so the clamp lives here rather than in each caller.
 */
final class OrdersService extends ApiServiceAbstract {

	/**
	 * The API's hard page maximum for orders.
	 */
	public const MAX_PAGE_SIZE = 30;

	/**
	 * List orders.
	 *
	 * @param string|null $status Order status filter.
	 * @param int         $limit  Page size, clamped to MAX_PAGE_SIZE.
	 * @param int         $offset Offset.
	 */
	public function list_orders( ?string $status = null, int $limit = self::MAX_PAGE_SIZE, int $offset = 0 ): ApiResponse {
		$limit  = max( 1, min( $limit, self::MAX_PAGE_SIZE ) );
		$offset = max( 0, $offset );

		return $this->execute(
			'orders.list',
			function ( string $organization_id ) use ( $status, $limit, $offset ) {
				// Parameter order is (organization, language, status, paymentStatus, limit, offset, sort, updatedAtGte).
				return $this->send( $this->sdk->orders()->getOrdersV1Request( $organization_id, $this->language(), $status, null, $limit, $offset, null, null ) );
			},
			array(
				'status' => $status,
				'limit'  => $limit,
				'offset' => $offset,
			)
		);
	}

	/**
	 * Fetch one order.
	 *
	 * @param string $inpost_order_id InPost order id.
	 */
	public function get_order( string $inpost_order_id ): ApiResponse {
		return $this->execute(
			'orders.get',
			function ( string $organization_id ) use ( $inpost_order_id ) {
				return $this->send( $this->sdk->orders()->getOrdersByIdV1Request( $organization_id, $inpost_order_id, $this->language() ) );
			},
			array( 'order_id' => $inpost_order_id )
		);
	}

	/**
	 * Order events, newest first.
	 *
	 * @param string|null $until_id Walk backwards from this event.
	 * @param int         $limit    Page size; the events endpoint allows 100 even though orders do not.
	 */
	public function list_events( ?string $until_id = null, int $limit = 100 ): ApiResponse {
		$limit = max( 1, min( $limit, 100 ) );

		return $this->execute(
			'orders.events',
			function ( string $organization_id ) use ( $until_id, $limit ) {
				// Parameter order is (organization, language, until_id, event_type, limit).
				return $this->send( $this->sdk->orders()->getOrdersEventsV1Request( $organization_id, $this->language(), $until_id, null, $limit ) );
			},
			array(
				'until_id' => $until_id,
				'limit'    => $limit,
			)
		);
	}

	/**
	 * The delivery methods InPost offers.
	 *
	 * Unused by both source modules. Fetched here so the shipping-method mapping deferred from F14 has a real
	 * vocabulary to map from when it is built, rather than a hard-coded guess at InPost's terms.
	 */
	public function delivery_methods(): ApiResponse {
		return $this->execute_without_org(
			'orders.delivery_methods',
			function () {
				return $this->send( $this->sdk->orders()->getOrdersDeliveryMethodsV1Request( $this->language() ) );
			}
		);
	}
}
