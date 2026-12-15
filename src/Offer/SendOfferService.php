<?php
/**
 * Offer submission (F09).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Api\ApiResponse;
use Inpost\VonHalsky\Api\OffersService;
use Inpost\VonHalsky\Db\Query;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Sends an offer to InPost, and applies whatever comes back.
 *
 * The branch that matters: an offer with no InPost id is CREATED (asynchronous, returns a commandId that
 * CommandPoller then tracks), and an offer that has one is PATCHED (synchronous, merge-patch content type).
 * Getting that backwards produces either a duplicate listing or a 404, so it is decided in one place.
 *
 * On a create, `command_retry_count` is deliberately NOT reset — Magento notes the same thing. The poller may
 * have triggered this very resubmission after a failure, and resetting the counter here would make the retry
 * budget unbounded.
 *
 * Validation failures are recorded and the send abandoned, because sending an offer we know the API will
 * reject spends a request to receive an error we could already explain better ourselves.
 */
final class SendOfferService {

	/**
	 * Constructor.
	 *
	 * @param OfferRepository     $offers     Offer repository.
	 * @param OfferValidator      $validator  Validator.
	 * @param OfferPayloadBuilder $builder    Payload builder.
	 * @param OffersService       $api        Offers API.
	 * @param Logger              $logger     Logger.
	 */
	public function __construct(
		private OfferRepository $offers,
		private OfferValidator $validator,
		private OfferPayloadBuilder $builder,
		private OffersService $api,
		private Logger $logger
	) {}

	/**
	 * Send one offer.
	 *
	 * `$publish` marks an explicit merchant request to send this offer (the form's "Save and send", the list's
	 * row and bulk "Send"). Pressing send is the decision that the offer is ready, so a draft is not refused
	 * there: its draft flag is cleared once validation lets it go out. Automatic paths (resync, command
	 * retries, WP-CLI selections) leave `$publish` false and keep skipping drafts, which is what the flag is for.
	 *
	 * @param int  $offer_id Offer id.
	 * @param bool $force    Send even when validation reports blocking issues.
	 * @param bool $publish  Explicit merchant send: publish a draft instead of refusing it.
	 *
	 * @return array{sent:bool, action:string, message:string, issues:array<int, array<string, mixed>>}
	 */
	public function send( int $offer_id, bool $force = false, bool $publish = false ): array {
		$offer = $this->offers->load_aggregate( $offer_id );

		if ( null === $offer ) {
			return $this->outcome( false, 'missing', __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ) );
		}

		// Sending would publish, or reopen with fresh stock, a product the shop no longer sells (GOKINT-1146).
		if ( ! empty( $offer['product_removed'] ) ) {
			return $this->outcome(
				false,
				'product_removed',
				__( 'Produkt tej oferty został usunięty lub wycofany ze sklepu. Opublikuj go ponownie, aby wysłać ofertę.', 'inpost-vonhalsky' )
			);
		}

		$is_draft = ! empty( $offer['is_draft'] );

		if ( $is_draft && ! $publish ) {
			return $this->outcome(
				false,
				'draft',
				__( 'Oferta jest wersją roboczą — oznacz ją jako gotową, aby wysłać.', 'inpost-vonhalsky' )
			);
		}

		// A create already in flight must not be sent again, or InPost ends up with two listings.
		if ( CommandDecision::STATUS_PENDING === (string) ( $offer['command_status'] ?? '' ) ) {
			return $this->outcome(
				false,
				'in_flight',
				__( 'Poprzednie zgłoszenie tej oferty jest jeszcze przetwarzane przez InPost.', 'inpost-vonhalsky' )
			);
		}

		$product = $this->product_for( $offer );

		$issues = $this->validator->validate( $offer, $product );

		$this->offers->save_validation( $offer_id, $issues );

		if ( ! $this->validator->can_submit( $issues ) && ! $force ) {
			$blocking = $this->validator->group( $issues )[ OfferValidator::ERROR ];

			$this->logger->info(
				'Offer not sent: validation blocked it.',
				array(
					'offer_id' => $offer_id,
					'errors'   => array_map( static fn( array $i ): string => (string) $i['code'], $blocking ),
				)
			);

			return $this->outcome(
				false,
				'invalid',
				sprintf(
					/* translators: 1: number of blocking problems, 2: the problems, separated by semicolons */
					_n(
						'Oferta ma %1$d błąd blokujący wysyłkę: %2$s',
						'Oferta ma %1$d błędów blokujących wysyłkę: %2$s',
						count( $blocking ),
						'inpost-vonhalsky'
					),
					count( $blocking ),
					implode( '; ', array_map( static fn( array $i ): string => (string) $i['message'], $blocking ) )
				),
				$issues
			);
		}

		// Cleared only now, when the offer is actually going out: a send that validation blocked leaves the
		// draft flag as it was, so a refused attempt does not turn work in progress into a "ready" offer.
		if ( $is_draft && ! $this->offers->save_local( $offer_id, array( 'is_draft' => 0 ) ) ) {
			$this->logger->error( 'Draft flag could not be cleared before sending.', array( 'offer_id' => $offer_id ) );

			return $this->outcome(
				false,
				'draft',
				__( 'Nie udało się zdjąć oznaczenia wersji roboczej. Nie wysłano oferty do InPost.', 'inpost-vonhalsky' ),
				$issues
			);
		}

		$inpost_offer_id = trim( (string) ( $offer['inpost_offer_id'] ?? '' ) );
		$payload         = $this->builder->build( $offer, $product, '' !== $inpost_offer_id );

		return '' === $inpost_offer_id
			? $this->create( $offer_id, $payload, $issues )
			: $this->update( $offer_id, $inpost_offer_id, $payload, $issues );
	}

	/**
	 * Send several offers.
	 *
	 * @param int[] $offer_ids Offer ids.
	 * @param bool  $force     Bypass validation blocking.
	 *
	 * @return array{sent:int, failed:int, results:array<int, array<string, mixed>>}
	 */
	public function send_many( array $offer_ids, bool $force = false ): array {
		$sent    = 0;
		$failed  = 0;
		$results = array();

		foreach ( array_unique( array_map( 'intval', $offer_ids ) ) as $offer_id ) {
			$result               = $this->send( $offer_id, $force );
			$results[ $offer_id ] = $result;

			if ( $result['sent'] ) {
				++$sent;
			} else {
				++$failed;
			}
		}

		return array(
			'sent'    => $sent,
			'failed'  => $failed,
			'results' => $results,
		);
	}

	/**
	 * Create a new offer.
	 *
	 * @param int                              $offer_id Offer id.
	 * @param array<string, mixed>             $payload  Payload.
	 * @param array<int, array<string, mixed>> $issues   Validation issues already recorded.
	 *
	 * @return array<string, mixed>
	 */
	private function create( int $offer_id, array $payload, array $issues ): array {
		$response = $this->api->create_offer( $payload );

		if ( ! $response->success ) {
			return $this->handle_failure( $offer_id, $response, 'create', $issues );
		}

		$ids = $this->api->extract_create_ids( $response );

		if ( '' === $ids['offer_id'] ) {
			// Without an offer id we cannot track anything, and a later send could create a duplicate.
			$error = __( 'InPost przyjął ofertę, ale nie zwrócił jej identyfikatora. Sprawdź logi i spróbuj ponownie.', 'inpost-vonhalsky' );
			$this->offers->save_remote( $offer_id, array( 'last_api_error' => $error ) );

			$this->logger->error(
				'InPost accepted the offer but returned no offer id.',
				array(
					'offer_id' => $offer_id,
					'status'   => $response->status_code,
				)
			);

			return $this->outcome( false, 'no_offer_id', $error, $issues );
		}

		$remote = array(
			'inpost_offer_id'  => $ids['offer_id'],
			'status'           => OfferStatus::SENT,
			'require_api_sync' => 0,
			'last_api_sync_at' => Query::now(),
			'last_api_error'   => '',
		);

		if ( '' !== $ids['command_id'] ) {
			$remote['inpost_command_id'] = $ids['command_id'];
			$remote['command_status']    = CommandDecision::STATUS_PENDING;
			// command_retry_count is intentionally left alone — see the class docblock.
		} else {
			// A create with no command id is synchronous as far as we can tell; nothing to poll.
			$remote['inpost_command_id'] = null;
			$remote['command_status']    = null;
		}

		$this->offers->save_remote( $offer_id, $remote );

		$this->logger->info(
			'Offer created.',
			array(
				'offer_id'        => $offer_id,
				'inpost_offer_id' => $ids['offer_id'],
				'command_id'      => '' !== $ids['command_id'] ? $ids['command_id'] : null,
			)
		);

		/**
		 * Fires after an offer is created at InPost.
		 *
		 * @param int    $offer_id        Local offer id.
		 * @param string $inpost_offer_id InPost offer id.
		 */
		do_action( 'inpost_vh_offer_created', $offer_id, $ids['offer_id'] );

		return $this->outcome(
			true,
			'created',
			'' !== $ids['command_id']
				? __( 'Ofertę zgłoszono. InPost potwierdzi utworzenie w ciągu kilku minut.', 'inpost-vonhalsky' )
				: __( 'Ofertę utworzono.', 'inpost-vonhalsky' ),
			$issues
		);
	}

	/**
	 * Update an existing offer.
	 *
	 * @param int                              $offer_id        Offer id.
	 * @param string                           $inpost_offer_id InPost offer id.
	 * @param array<string, mixed>             $payload         Payload.
	 * @param array<int, array<string, mixed>> $issues          Validation issues.
	 *
	 * @return array<string, mixed>
	 */
	private function update( int $offer_id, string $inpost_offer_id, array $payload, array $issues ): array {
		$response = $this->api->patch_offer( $inpost_offer_id, $payload );

		if ( ! $response->success ) {
			return $this->handle_failure( $offer_id, $response, 'update', $issues );
		}

		$this->offers->save_remote(
			$offer_id,
			array(
				'require_api_sync'         => 0,
				'last_api_sync_at'         => Query::now(),
				'inpost_rejection_reasons' => wp_json_encode( array() ),
				'last_api_error'           => '',
			)
		);
		$this->logger->info(
			'Offer updated.',
			array(
				'offer_id'        => $offer_id,
				'inpost_offer_id' => $inpost_offer_id,
			)
		);

		/**
		 * Fires after an offer is updated at InPost.
		 *
		 * @param int    $offer_id        Local offer id.
		 * @param string $inpost_offer_id InPost offer id.
		 */
		do_action( 'inpost_vh_offer_updated', $offer_id, $inpost_offer_id );

		return $this->outcome( true, 'updated', __( 'Ofertę zaktualizowano.', 'inpost-vonhalsky' ), $issues );
	}

	/**
	 * Record a failed send.
	 *
	 * @param int                              $offer_id Offer id.
	 * @param ApiResponse                      $response Failed response.
	 * @param string                           $action   'create' or 'update'.
	 * @param array<int, array<string, mixed>> $issues   Validation issues.
	 *
	 * @return array<string, mixed>
	 */
	private function handle_failure( int $offer_id, ApiResponse $response, string $action, array $issues ): array {
		// A failed response has no data; the error handler keeps the API's field errors in error_details.
		$api_issues = $this->validator->from_api_rejection(
			array() !== $response->error_details ? array( 'details' => $response->error_details ) : $response->data
		);

		// The reason InPost gave, not only "HTTP 400": on stage every rejection read "InPost returned HTTP error
		// 400." on the list while the actual cause sat in the log. Offer rejections describe the merchant's own
		// payload, never buyer data, so their messages are safe to keep; they are still bounded and sanitized.
		$reasons = array_slice(
			array_values( array_filter( array_map( static fn( array $issue ): string => trim( (string) ( $issue['message'] ?? '' ) ), $api_issues ) ) ),
			0,
			3
		);
		$error   = sanitize_text_field(
			wp_html_excerpt(
				trim( (string) ( $response->error ?? '' ) . ( array() !== $reasons ? ' ' . implode( ' | ', $reasons ) : '' ) ),
				1000,
				''
			)
		);
		if ( '' === $error ) {
			$error = __( 'Nieznany błąd komunikacji z InPost.', 'inpost-vonhalsky' );
		}

		$remote = array(
			'last_api_sync_at' => Query::now(),
			'last_api_error'   => $error,
		);

		if ( array() !== $api_issues ) {
			// The API named specific fields: merge them into the stored validation so the offer screen shows
			// them next to our own findings rather than only in a log.
			$merged = array_merge( $issues, $api_issues );

			$remote['inpost_validation']        = wp_json_encode( $merged );
			$remote['inpost_validation_status'] = OfferStatus::validation_verdict( $merged );
			$remote['inpost_rejection_reasons'] = wp_json_encode( $api_issues );

			$issues = $merged;
		}

		// A retryable failure keeps the resync flag so the scheduled job picks it up again; a permanent one
		// clears it, because retrying an unfixable payload just burns requests.
		$remote['require_api_sync'] = $response->is_retryable() ? 1 : 0;

		$this->offers->save_remote( $offer_id, $remote );

		$this->logger->warning(
			'Offer send failed.',
			// error_type, not code: the log sanitizer masks any "code" key as an OAuth secret ("***(11)").
			array(
				'offer_id'   => $offer_id,
				'action'     => $action,
				'status'     => $response->status_code,
				'error_type' => $response->error_type,
				'retryable'  => $response->is_retryable(),
				'error'      => $response->error,
			)
		);
		return $this->outcome( false, $action . '_failed', $error, $issues );
	}

	/**
	 * The WooCommerce product behind an offer, if it still exists.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function product_for( array $offer ): ?\WC_Product {
		$product_id = (int) ( $offer['product_id'] ?? 0 );

		if ( $product_id <= 0 ) {
			return null;
		}

		$product = wc_get_product( $product_id );

		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * Build a result.
	 *
	 * @param bool                             $sent    Whether the send happened.
	 * @param string                           $action  Machine-readable outcome.
	 * @param string                           $message Human message.
	 * @param array<int, array<string, mixed>> $issues  Validation issues.
	 *
	 * @return array{sent:bool, action:string, message:string, issues:array<int, array<string, mixed>>}
	 */
	private function outcome( bool $sent, string $action, string $message, array $issues = array() ): array {
		return array(
			'sent'    => $sent,
			'action'  => $action,
			'message' => $message,
			'issues'  => $issues,
		);
	}
}
