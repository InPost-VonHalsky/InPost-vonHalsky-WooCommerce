<?php
/**
 * Offer lifecycle operations (F10).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Api\OffersService;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Close, reopen and draft-toggle offers.
 *
 * Every operation re-checks legality against OfferStatus rather than trusting the caller, because the same
 * methods serve the row actions, the bulk actions and WP-CLI, and a stale list-table page is an ordinary way
 * to ask for something that was legal thirty seconds ago.
 *
 * Close and reopen refresh afterwards instead of writing the expected status. Both operations can be accepted
 * and then have a different effect than assumed — reopening a sold-out offer, for instance — and the API knows
 * what happened.
 */
final class OfferLifecycle {

	/**
	 * Constructor.
	 *
	 * @param OfferRepository $offers    Offer repository.
	 * @param OffersService   $api       Offers API.
	 * @param OfferRefresher  $refresher Refresher.
	 * @param Logger          $logger    Logger.
	 */
	public function __construct(
		private OfferRepository $offers,
		private OffersService $api,
		private OfferRefresher $refresher,
		private Logger $logger
	) {}

	/**
	 * Close an offer.
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function close( int $offer_id ): array {
		$offer = $this->offers->find( $offer_id );

		if ( null === $offer ) {
			return $this->result( false, __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ) );
		}

		$inpost_offer_id = trim( (string) ( $offer['inpost_offer_id'] ?? '' ) );

		if ( ! OfferStatus::can_close( (string) $offer['status'], $inpost_offer_id ) ) {
			return $this->result(
				false,
				__( 'Tej oferty nie można zamknąć — nie jest opublikowana w InPost albo jest już zamknięta.', 'inpost-vonhalsky' )
			);
		}

		$response = $this->api->close_offer( $inpost_offer_id );

		if ( ! $response->success ) {
			$this->logger->warning(
				'Closing an offer failed.',
				array(
					'offer_id' => $offer_id,
					'status'   => $response->status_code,
					'error'    => $response->error,
				)
			);

			return $this->result( false, (string) $response->error );
		}

		$refreshed = $this->refresher->refresh( $offer_id );
		$confirmed = $refreshed && $this->is_at_target( 'close', $offer_id );

		$this->logger->info( 'Offer close accepted.', array( 'offer_id' => $offer_id ) );

		return array(
			'ok'      => true,
			'pending' => ! $confirmed,
			'message' => $confirmed
				? __( 'Ofertę zamknięto.', 'inpost-vonhalsky' )
				: __( 'Zgłoszono zamknięcie do InPost; oczekiwanie na potwierdzenie.', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Reopen an offer.
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function reopen( int $offer_id ): array {
		$offer = $this->offers->find( $offer_id );

		if ( null === $offer ) {
			return $this->result( false, __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ) );
		}

		$inpost_offer_id = trim( (string) ( $offer['inpost_offer_id'] ?? '' ) );

		if ( ! OfferStatus::can_reopen( (string) $offer['status'], $inpost_offer_id ) ) {
			return $this->result(
				false,
				__( 'Wznowić można tylko zamkniętą ofertę z przypisanym identyfikatorem InPost.', 'inpost-vonhalsky' )
			);
		}

		$response = $this->api->reopen_offer( $inpost_offer_id );

		if ( ! $response->success ) {
			$this->logger->warning(
				'Reopening an offer failed.',
				array(
					'offer_id' => $offer_id,
					'status'   => $response->status_code,
					'error'    => $response->error,
				)
			);

			return $this->result( false, (string) $response->error );
		}

		$refreshed = $this->refresher->refresh( $offer_id );
		$confirmed = $refreshed && $this->is_at_target( 'reopen', $offer_id );

		$this->logger->info( 'Offer reopen accepted.', array( 'offer_id' => $offer_id ) );

		return array(
			'ok'      => true,
			'pending' => ! $confirmed,
			'message' => $confirmed
				? __( 'Ofertę wznowiono.', 'inpost-vonhalsky' )
				: __( 'Zgłoszono wznowienie do InPost; oczekiwanie na potwierdzenie.', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Mark or unmark an offer as a draft.
	 *
	 * Purely local: draft means "not ready to send", and InPost has no equivalent concept.
	 *
	 * @param int  $offer_id Offer id.
	 * @param bool $draft    Whether it is a draft.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function set_draft( int $offer_id, bool $draft ): array {
		$offer = $this->offers->find( $offer_id );

		if ( null === $offer ) {
			return $this->result( false, __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ) );
		}

		$this->offers->save_local( $offer_id, array( 'is_draft' => $draft ? 1 : 0 ) );

		// Marking an already-published offer as a draft must not silently leave it queued for a resend.
		if ( $draft ) {
			$this->offers->save_remote( $offer_id, array( 'require_api_sync' => 0 ) );
		}

		return $this->result(
			true,
			$draft
				? __( 'Oznaczono jako wersję roboczą.', 'inpost-vonhalsky' )
				: __( 'Oznaczono jako gotową do wysyłki.', 'inpost-vonhalsky' )
		);
	}

	/**
	 * Check whether a refreshed offer reached a lifecycle target.
	 *
	 * @param string $operation close or reopen.
	 * @param int    $offer_id  Offer id.
	 */
	public function is_at_target( string $operation, int $offer_id ): bool {
		$offer = $this->offers->find( $offer_id );
		if ( null === $offer ) {
			return true;
		}

		$status = strtoupper( (string) $offer['status'] );
		return 'close' === $operation
			? in_array( $status, array( OfferStatus::CLOSED, OfferStatus::EXPIRED ), true )
			: OfferStatus::is_live( $status );
	}

	/**
	 * Delete an offer locally.
	 *
	 * Deliberately does NOT close it at InPost first. Deleting our record of an offer that is still live would
	 * leave it selling with nothing tracking it, so a live offer must be closed explicitly before it can be
	 * removed — the refusal below is the guard.
	 *
	 * @param int  $offer_id Offer id.
	 * @param bool $force    Delete even when the offer is live at InPost.
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function delete( int $offer_id, bool $force = false ): array {
		$offer = $this->offers->find( $offer_id );

		if ( null === $offer ) {
			return $this->result( false, __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ) );
		}

		$status          = (string) $offer['status'];
		$inpost_offer_id = trim( (string) ( $offer['inpost_offer_id'] ?? '' ) );

		if ( ! $force && '' !== $inpost_offer_id && OfferStatus::is_live( $status ) ) {
			return $this->result(
				false,
				__( 'Oferta jest aktywna w InPost. Najpierw ją zamknij — usunięcie tylko lokalnie zostawiłoby ją w sprzedaży bez nadzoru.', 'inpost-vonhalsky' )
			);
		}

		$deleted = $this->offers->delete( $offer_id );

		if ( $deleted ) {
			$this->logger->info(
				'Offer deleted locally.',
				array(
					'offer_id'        => $offer_id,
					'inpost_offer_id' => '' !== $inpost_offer_id ? $inpost_offer_id : null,
				)
			);
		}

		return $this->result(
			$deleted,
			$deleted
				? __( 'Ofertę usunięto lokalnie.', 'inpost-vonhalsky' )
				: __( 'Nie udało się usunąć oferty.', 'inpost-vonhalsky' )
		);
	}

	/**
	 * Apply one operation to many offers.
	 *
	 * @param string $operation close|reopen|mark_draft|unmark_draft|delete.
	 * @param int[]  $offer_ids Offer ids.
	 *
	 * @return array{ok:int, failed:int, messages:array<int, string>}
	 */
	public function bulk( string $operation, array $offer_ids ): array {
		$ok       = 0;
		$failed   = 0;
		$messages = array();

		foreach ( array_unique( array_map( 'intval', $offer_ids ) ) as $offer_id ) {
			$result = match ( $operation ) {
				'close'        => $this->close( $offer_id ),
				'reopen'       => $this->reopen( $offer_id ),
				'mark_draft'   => $this->set_draft( $offer_id, true ),
				'unmark_draft' => $this->set_draft( $offer_id, false ),
				'delete'       => $this->delete( $offer_id ),
				default        => $this->result( false, __( 'Nieznana operacja.', 'inpost-vonhalsky' ) ),
			};

			if ( $result['ok'] ) {
				++$ok;
			} else {
				++$failed;
				// Keyed by offer id so the merchant can see which ones were refused and why, rather than a
				// bare count.
				$messages[ $offer_id ] = $result['message'];
			}
		}

		return array(
			'ok'       => $ok,
			'failed'   => $failed,
			'messages' => $messages,
		);
	}

	/**
	 * Build a result.
	 *
	 * @param bool   $ok      Success.
	 * @param string $message Message.
	 *
	 * @return array{ok:bool, message:string}
	 */
	private function result( bool $ok, string $message ): array {
		return array(
			'ok'      => $ok,
			'message' => $message,
		);
	}
}
