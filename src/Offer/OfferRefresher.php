<?php
/**
 * Pull authoritative offer state from InPost.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Api\OffersService;
use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Re-reads an offer from InPost and writes back what it says.
 *
 * The API is the single source of truth for offer state, and this is the only place that state is written
 * from. Everything that learns an offer might have changed — an event arriving, a command finishing, the
 * staleness sweep — calls this rather than inferring a status itself.
 *
 * Both source modules converged on this independently, and the reasoning holds: an event payload tells you
 * *that* something happened, and re-fetching tells you *what is true now*. Applying event payloads directly
 * means every out-of-order or duplicated event is a chance to write a status that was already superseded.
 */
final class OfferRefresher {

	/**
	 * How long after a create a 404 still means "not readable yet" rather than "gone".
	 *
	 * InPost creates an offer asynchronously: on stage getOffersByIdV1 answered 404 for about two minutes
	 * after the create - once even after the create command had reported SUCCESS - and every refresh in that
	 * window marked the brand-new offer CLOSED.
	 */
	private const PROPAGATION_GRACE = 30 * MINUTE_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param OfferRepository $offers    Offer repository.
	 * @param OffersService   $api       Offers API.
	 * @param OfferValidator  $validator Validator, for decoding rejections.
	 * @param Logger          $logger    Logger.
	 */
	public function __construct(
		private OfferRepository $offers,
		private OffersService $api,
		private OfferValidator $validator,
		private Logger $logger
	) {}

	/**
	 * Refresh one offer by its local id.
	 *
	 * @param int $offer_id Offer id.
	 *
	 * @return bool Whether state was written.
	 */
	public function refresh( int $offer_id ): bool {
		$offer = $this->offers->find( $offer_id );

		if ( null === $offer ) {
			return false;
		}

		$inpost_offer_id = trim( (string) ( $offer['inpost_offer_id'] ?? '' ) );

		if ( '' === $inpost_offer_id ) {
			return false;
		}

		return $this->apply( $offer_id, $inpost_offer_id, (string) ( $offer['status'] ?? '' ) );
	}

	/**
	 * Refresh by InPost id, resolving the local offer first.
	 *
	 * Used by the event sync, which knows only the remote id.
	 *
	 * @param string $inpost_offer_id InPost offer id.
	 *
	 * @return bool Whether state was written.
	 */
	public function refresh_by_inpost_id( string $inpost_offer_id ): bool {
		$offer = $this->offers->find_by_inpost_id( $inpost_offer_id );

		if ( null === $offer ) {
			// An offer we do not know about. Not an error: it may belong to another integration or predate
			// this plugin, and inventing a local row for it would be worse than ignoring it.
			$this->logger->debug(
				'Refresh requested for an unknown offer.',
				array( 'inpost_offer_id' => $inpost_offer_id )
			);

			return false;
		}

		return $this->apply( (int) $offer['entity_id'], $inpost_offer_id, (string) ( $offer['status'] ?? '' ) );
	}

	/**
	 * Refresh several offers.
	 *
	 * @param int[] $offer_ids Offer ids.
	 *
	 * @return array{refreshed:int, failed:int}
	 */
	public function refresh_many( array $offer_ids ): array {
		$refreshed = 0;
		$failed    = 0;

		foreach ( array_unique( array_map( 'intval', $offer_ids ) ) as $offer_id ) {
			if ( $this->refresh( $offer_id ) ) {
				++$refreshed;
			} else {
				++$failed;
			}
		}

		return array(
			'refreshed' => $refreshed,
			'failed'    => $failed,
		);
	}

	/**
	 * Fetch and write.
	 *
	 * @param int    $offer_id        Local offer id.
	 * @param string $inpost_offer_id InPost offer id.
	 * @param string $previous        Status stored before this refresh.
	 */
	private function apply( int $offer_id, string $inpost_offer_id, string $previous ): bool {
		$response = $this->api->get_offer( $inpost_offer_id );

		if ( ! $response->success ) {
			// A new offer is not readable until InPost's create pipeline has caught up; see PROPAGATION_GRACE.
			if ( 404 === $response->status_code && $this->propagating( $offer_id ) ) {
				$this->logger->debug(
					'Offer is not readable at InPost yet; keeping its local status.',
					array(
						'offer_id'        => $offer_id,
						'inpost_offer_id' => $inpost_offer_id,
					)
				);

				return false;
			}

			// Otherwise a 404 is meaningful rather than transient: the offer is gone at InPost, so continuing to
			// treat it as live would leave a permanently wrong status on screen.
			if ( 404 === $response->status_code ) {
				$this->offers->save_remote(
					$offer_id,
					array(
						'status'           => OfferStatus::CLOSED,
						'synced_at'        => Query::now(),
						'last_api_sync_at' => Query::now(),
					)
				);

				$this->logger->info(
					'Offer no longer exists at InPost; marked closed locally.',
					array(
						'offer_id'        => $offer_id,
						'inpost_offer_id' => $inpost_offer_id,
					)
				);

				return true;
			}

			$this->logger->info(
				'Could not refresh an offer.',
				array(
					'offer_id' => $offer_id,
					'status'   => $response->status_code,
					'error'    => $response->error,
				)
			);

			return false;
		}

		$data = $response->array_data();

		$remote = array(
			'synced_at'        => Query::now(),
			'last_api_sync_at' => Query::now(),
		);

		$status = $this->extract_status( $data );

		if ( '' !== $status ) {
			$remote['status'] = $status;
		}

		// Rejection reasons only mean something while the offer is in a failed state; leaving stale ones
		// behind after a successful republish would keep showing a resolved problem.
		$reasons = $this->extract_rejections( $data );

		if ( array() !== $reasons ) {
			$issues = $this->validator->from_api_rejection( $reasons );

			$remote['inpost_rejection_reasons'] = wp_json_encode( $issues );
			$remote['inpost_validation_status'] = OfferStatus::VALIDATION_ERRORS;
		} elseif ( '' !== $status && ! OfferStatus::is_failed( $status ) ) {
			$remote['inpost_rejection_reasons'] = wp_json_encode( array() );
		}

		$this->offers->save_remote( $offer_id, $remote );

		$this->logger->debug(
			'Offer refreshed.',
			array(
				'offer_id' => $offer_id,
				'status'   => $status,
			)
		);

		/**
		 * Fires after an offer's state is refreshed from InPost.
		 *
		 * @param int    $offer_id Local offer id.
		 * @param string $status   New status, '' when the payload carried none.
		 * @param string $previous Status stored before this refresh.
		 */
		do_action( 'inpost_vh_offer_refreshed', $offer_id, $status, $previous );

		return true;
	}

	/**
	 * Whether an offer may still be on its way through InPost's create pipeline.
	 *
	 * True for an offer InPost has never served (synced_at is written only by a successful fetch) whose
	 * create went out within the grace period. An offer InPost served before, or one that never became
	 * readable, is genuinely gone on a 404.
	 *
	 * @param int $offer_id Local offer id.
	 */
	private function propagating( int $offer_id ): bool {
		$offer = $this->offers->find( $offer_id );

		$sent_at = is_array( $offer ) && empty( $offer['synced_at'] ) ? (string) ( $offer['last_api_sync_at'] ?? '' ) : '';

		// Without a send time there is no create in flight; strtotime( ' UTC' ) alone would read as "now".
		if ( '' === $sent_at ) {
			return false;
		}

		$sent = strtotime( $sent_at . ' UTC' );

		return false !== $sent && time() - $sent < self::PROPAGATION_GRACE;
	}

	/**
	 * Pull the status out of an offer payload.
	 *
	 * @param array<string, mixed> $data Offer payload.
	 */
	private function extract_status( array $data ): string {
		// getOffersByIdV1 wraps the offer in {"offer": {...}, "metadata": {...}} rather than returning its
		// fields at the top level.
		if ( isset( $data['offer'] ) && is_array( $data['offer'] ) ) {
			$data = $data['offer'];
		}

		foreach ( array( 'status', 'offerStatus', 'offer_status', 'state' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$value = strtoupper( trim( (string) $data[ $key ] ) );

				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		// Some revisions nest the status under metadata.
		foreach ( array( 'metadata', 'meta' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				foreach ( array( 'status', 'state' ) as $inner ) {
					if ( isset( $data[ $key ][ $inner ] ) && is_scalar( $data[ $key ][ $inner ] ) ) {
						return strtoupper( trim( (string) $data[ $key ][ $inner ] ) );
					}
				}
			}
		}

		return '';
	}

	/**
	 * Pull rejection reasons out of an offer payload.
	 *
	 * @param array<string, mixed> $data Offer payload.
	 *
	 * @return array<mixed>
	 */
	private function extract_rejections( array $data ): array {
		// getOffersByIdV1 answers {"offer": {...}, "metadata": {"validationErrors": [...]}}: InPost's own
		// validation sits next to the offer, not in it. On stage every offer stayed PENDING with its
		// validation errors there while the plugin kept showing "validation passed".
		$scopes = isset( $data['offer'] ) && is_array( $data['offer'] ) ? array( $data['offer'], $data ) : array( $data );

		foreach ( $scopes as $scope ) {
			foreach ( array( 'rejectionReasons', 'rejection_reasons', 'validationErrors', 'errors' ) as $key ) {
				if ( isset( $scope[ $key ] ) && is_array( $scope[ $key ] ) && array() !== $scope[ $key ] ) {
					return $scope[ $key ];
				}
			}

			// metadata carries validationErrors and rejectionReasons side by side; a rejected offer can have
			// both, and the rejection reason is the one that says why InPost blocked it.
			foreach ( array( 'metadata', 'meta' ) as $key ) {
				if ( ! isset( $scope[ $key ] ) || ! is_array( $scope[ $key ] ) ) {
					continue;
				}

				$found = array();

				foreach ( array( 'rejectionReasons', 'rejection_reasons', 'validationErrors', 'validation_errors' ) as $inner ) {
					if ( isset( $scope[ $key ][ $inner ] ) && is_array( $scope[ $key ][ $inner ] ) ) {
						$found = array_merge( $found, array_values( $scope[ $key ][ $inner ] ) );
					}
				}

				if ( array() !== $found ) {
					return $found;
				}
			}
		}

		return array();
	}
}
