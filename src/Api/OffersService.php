<?php
/**
 * Offer endpoints.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Log\Sanitizer;

defined( 'ABSPATH' ) || exit;

/**
 * Create, update and operate on offers.
 *
 * The generated SDK is used for every operation here. Its raw response models are intentionally bypassed in
 * ApiServiceAbstract::send(), because API payloads can contain fields/values outside the generated schemas.
 */
final class OffersService extends ApiServiceAbstract {


	/**
	 * Create an offer.
	 *
	 * The response carries BOTH an offerId and a commandId: the offer id is provisional until the command
	 * reports SUCCESS, which is what CommandDecision exists to track.
	 *
	 * @param array<string, mixed> $payload Offer payload.
	 */
	public function create_offer( array $payload ): ApiResponse {
		$this->logger->debug(
			'Creating an offer.',
			array( 'payload' => Sanitizer::summarise_offer( $payload ) )
		);

		return $this->execute(
			'offers.create',
			function ( string $organization_id ) use ( $payload ) {
				return $this->send( $this->sdk->offers()->postOffersV1Request( $organization_id, $payload, $this->language() ) );
			}
		);
	}

	/**
	 * Update an offer.
	 *
	 * The official generated client sets the required `application/merge-patch+json` content type, but it only
	 * JSON-encodes bodies whose content type contains `application/json`, so the payload is encoded here; an
	 * array would reach Guzzle unencoded. send() still bypasses response model deserialization.
	 *
	 * @param string               $inpost_offer_id InPost offer id.
	 * @param array<string, mixed> $payload         Partial payload.
	 */
	public function patch_offer( string $inpost_offer_id, array $payload ): ApiResponse {
		if ( '' === $inpost_offer_id ) {
			return ApiResponse::fail(
				__( 'Nie można zaktualizować oferty bez identyfikatora InPost.', 'inpost-vonhalsky' ),
				ApiErrorHandler::BAD_REQUEST
			);
		}

		return $this->execute(
			'offers.patch',
			function ( string $organization_id ) use ( $inpost_offer_id, $payload ) {
				$this->logger->debug(
					'Patching an offer.',
					array(
						'offer_id' => $inpost_offer_id,
						'payload'  => Sanitizer::summarise_offer( $payload ),
					)
				);

				$body = wp_json_encode( $payload );

				if ( false === $body ) {
					throw new \InvalidArgumentException( 'The offer payload could not be encoded as JSON.' );
				}

				return $this->send( $this->sdk->offers()->patchOffersByIdV1Request( $organization_id, $inpost_offer_id, $body, $this->language() ) );
			},
			array( 'offer_id' => $inpost_offer_id )
		);
	}

	/**
	 * Fetch one offer.
	 *
	 * @param string $inpost_offer_id InPost offer id.
	 */
	public function get_offer( string $inpost_offer_id ): ApiResponse {
		return $this->execute(
			'offers.get',
			function ( string $organization_id ) use ( $inpost_offer_id ) {
				return $this->send( $this->sdk->offers()->getOffersByIdV1Request( $organization_id, $inpost_offer_id, $this->language() ) );
			},
			array( 'offer_id' => $inpost_offer_id )
		);
	}

	/**
	 * Close an offer.
	 *
	 * @param string $inpost_offer_id InPost offer id.
	 */
	public function close_offer( string $inpost_offer_id ): ApiResponse {
		return $this->execute(
			'offers.close',
			function ( string $organization_id ) use ( $inpost_offer_id ) {
				return $this->send( $this->sdk->offers()->postOffersCloseByOfferIdV1Request( $organization_id, $inpost_offer_id, $this->language() ) );
			},
			array( 'offer_id' => $inpost_offer_id )
		);
	}

	/**
	 * Reopen an offer.
	 *
	 * @param string $inpost_offer_id InPost offer id.
	 */
	public function reopen_offer( string $inpost_offer_id ): ApiResponse {
		return $this->execute(
			'offers.reopen',
			function ( string $organization_id ) use ( $inpost_offer_id ) {
				return $this->send( $this->sdk->offers()->postOffersReopenByOfferIdV1Request( $organization_id, $inpost_offer_id, $this->language() ) );
			},
			array( 'offer_id' => $inpost_offer_id )
		);
	}

	/**
	 * Poll a command's status.
	 *
	 * @param string $command_id Command id.
	 */
	public function command_status( string $command_id ): ApiResponse {
		return $this->execute(
			'offers.command',
			function ( string $organization_id ) use ( $command_id ) {
				return $this->send( $this->sdk->offers()->getOffersCommandsByIdV1Request( $organization_id, $command_id, $this->language() ) );
			},
			array( 'command_id' => $command_id )
		);
	}

	/**
	 * Offer events, newest first.
	 *
	 * @param string|null $until_id Walk backwards from this event.
	 * @param int         $limit    Page size, capped at 100 by the API.
	 */
	public function list_events( ?string $until_id = null, int $limit = 100 ): ApiResponse {
		$limit = max( 1, min( $limit, 100 ) );

		return $this->execute(
			'offers.events',
			function ( string $organization_id ) use ( $until_id, $limit ) {
				// Parameter order is (organization, language, until_id, event_type, limit).
				return $this->send( $this->sdk->offers()->getOffersEventsV1Request( $organization_id, $this->language(), $until_id, null, $limit ) );
			},
			array(
				'until_id' => $until_id,
				'limit'    => $limit,
			)
		);
	}

	/**
	 * Look up InPost's own catalogue by EAN.
	 *
	 * The "productization" shortcut: InPost may already know the product, in which case its category and
	 * attributes can be pre-filled and the merchant's mapping work largely disappears.
	 *
	 * @param string $ean   EAN.
	 * @param string $name  Optional name to search by instead.
	 * @param int    $limit Result cap.
	 */
	public function hints( string $ean, string $name = '', int $limit = 5 ): ApiResponse {
		return $this->execute(
			'offers.hint',
			function ( string $organization_id ) use ( $ean, $name, $limit ) {
				$api  = $this->sdk->offers();
				$name = '' !== $name ? $name : null;

				// Parameter order is (organization, language, limit, offset, ean, mpn, name).
				return $this->send(
					$api->getOffersHintV1Request( $organization_id, $this->language(), $limit, 0, $ean, null, $name )
				);
			},
			array( 'ean' => $ean )
		);
	}

	/**
	 * Extract the offer id and command id from a create response.
	 *
	 * The SDK's model has changed shape before, so this reads defensively across object and array forms.
	 *
	 * @param ApiResponse $response Create response.
	 *
	 * @return array{offer_id:string, command_id:string}
	 */
	public function extract_create_ids( ApiResponse $response ): array {
		$data = $response->array_data();

		$offer_id   = '';
		$command_id = '';

		foreach ( array( 'offerId', 'offer_id', 'id' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$offer_id = trim( (string) $data[ $key ] );
				break;
			}
		}

		foreach ( array( 'commandId', 'command_id' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$command_id = trim( (string) $data[ $key ] );
				break;
			}
		}

		return array(
			'offer_id'   => $offer_id,
			'command_id' => $command_id,
		);
	}

	/**
	 * Extract a command status string from a poll response.
	 *
	 * Returns null when the payload carries no recognisable status — which CommandDecision treats as
	 * "keep waiting" rather than as failure.
	 *
	 * @param ApiResponse $response Poll response.
	 */
	public function extract_command_status( ApiResponse $response ): ?string {
		$data = $response->array_data();

		foreach ( array( 'status', 'commandStatus', 'command_status', 'state' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$value = trim( (string) $data[ $key ] );

				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		// Some revisions nest it under `command`.
		if ( isset( $data['command'] ) && is_array( $data['command'] ) ) {
			foreach ( array( 'status', 'state' ) as $key ) {
				if ( isset( $data['command'][ $key ] ) && is_scalar( $data['command'][ $key ] ) ) {
					return trim( (string) $data['command'][ $key ] );
				}
			}
		}

		return null;
	}
}
