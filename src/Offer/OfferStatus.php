<?php
/**
 * Offer status vocabulary and lifecycle rules.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

defined( 'ABSPATH' ) || exit;

/**
 * The offer status vocabulary, and which lifecycle operations each status permits.
 *
 * Two vocabularies share one column, which is worth stating plainly because it is the source of most
 * confusion when reading the source modules:
 *
 *   LOCAL statuses  describe our side of the conversation — DRAFT, SENT, ERROR_NOT_CREATED
 *   API statuses    are whatever InPost last told us — PUBLISHED, REJECTED, CLOSED, SOLDOUT, …
 *
 * A local status is only ever a placeholder until the API answers. Once an offer has an InPost id, the API
 * is authoritative and our writes to `status` come from refreshing it, never from guessing.
 *
 * Pure and static: no WordPress, no database. The predicates here are what the list table, the row actions
 * and the bulk handlers all consult, so a disagreement about "can this be reopened?" is impossible.
 */
final class OfferStatus {

	// Local — set by this plugin.
	public const DRAFT             = 'DRAFT';
	public const SENT              = 'SENT';
	public const ERROR_NOT_CREATED = 'ERROR_NOT_CREATED';

	// Remote — mirrored from InPost.
	public const PENDING           = 'PENDING';
	public const CREATED           = 'CREATED';
	public const PUBLISHED         = 'PUBLISHED';
	public const ACTIVE            = 'ACTIVE';
	public const UPDATED           = 'UPDATED';
	public const REOPENED          = 'REOPENED';
	public const VALIDATION_FAILED = 'VALIDATION_FAILED';
	public const REJECTED          = 'REJECTED';
	public const CLOSED            = 'CLOSED';
	public const EXPIRED           = 'EXPIRED';
	public const SOLDOUT           = 'SOLDOUT';

	// Validation verdicts, stored alongside in inpost_validation_status.
	public const VALIDATION_PENDING = 'pending';
	public const VALIDATION_PASSED  = 'passed';
	public const VALIDATION_ERRORS  = 'errors';

	/**
	 * Statuses meaning the offer is live on the marketplace.
	 */
	private const LIVE = array( self::PUBLISHED, self::ACTIVE, self::UPDATED, self::REOPENED );

	/**
	 * Statuses meaning InPost refused the offer.
	 */
	private const FAILED = array( self::REJECTED, self::VALIDATION_FAILED, self::ERROR_NOT_CREATED );

	/**
	 * Statuses meaning the offer is no longer selling but could be revived.
	 */
	private const DORMANT = array( self::CLOSED, self::EXPIRED, self::SOLDOUT );

	/**
	 * Every status, for a filter dropdown.
	 *
	 * @return array<string, string> status => label.
	 */
	public static function all(): array {
		return array(
			self::DRAFT             => __( 'Robocza', 'inpost-vonhalsky' ),
			self::SENT              => __( 'Wysłana', 'inpost-vonhalsky' ),
			self::PENDING           => __( 'W przetwarzaniu', 'inpost-vonhalsky' ),
			self::CREATED           => __( 'Utworzona', 'inpost-vonhalsky' ),
			self::PUBLISHED         => __( 'Opublikowana', 'inpost-vonhalsky' ),
			self::ACTIVE            => __( 'Aktywna', 'inpost-vonhalsky' ),
			self::UPDATED           => __( 'Zaktualizowana', 'inpost-vonhalsky' ),
			self::REOPENED          => __( 'Wznowiona', 'inpost-vonhalsky' ),
			self::SOLDOUT           => __( 'Wyprzedana', 'inpost-vonhalsky' ),
			self::CLOSED            => __( 'Zamknięta', 'inpost-vonhalsky' ),
			self::EXPIRED           => __( 'Wygasła', 'inpost-vonhalsky' ),
			self::REJECTED          => __( 'Odrzucona', 'inpost-vonhalsky' ),
			self::VALIDATION_FAILED => __( 'Błąd walidacji', 'inpost-vonhalsky' ),
			self::ERROR_NOT_CREATED => __( 'Nie utworzono', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * A label for one status.
	 *
	 * @param string $status Status.
	 */
	public static function label( string $status ): string {
		$all = self::all();

		return $all[ strtoupper( $status ) ] ?? $status;
	}

	/**
	 * The pill class for a status.
	 *
	 * @param string $status Status.
	 */
	public static function pill( string $status ): string {
		$status = strtoupper( $status );

		if ( self::is_live( $status ) ) {
			return 'ok';
		}

		if ( self::is_failed( $status ) ) {
			return 'error';
		}

		if ( in_array( $status, self::DORMANT, true ) ) {
			return 'warning';
		}

		return 'pending';
	}

	/**
	 * Whether the offer is selling.
	 *
	 * @param string $status Status.
	 */
	public static function is_live( string $status ): bool {
		return in_array( strtoupper( $status ), self::LIVE, true );
	}

	/**
	 * Whether InPost refused the offer.
	 *
	 * @param string $status Status.
	 */
	public static function is_failed( string $status ): bool {
		return in_array( strtoupper( $status ), self::FAILED, true );
	}

	/**
	 * Whether the offer exists on our side only.
	 *
	 * @param string|null $inpost_offer_id InPost id.
	 */
	public static function is_local_only( ?string $inpost_offer_id ): bool {
		return null === $inpost_offer_id || '' === $inpost_offer_id;
	}

	/**
	 * Whether "close" is a legal operation.
	 *
	 * @param string      $status          Status.
	 * @param string|null $inpost_offer_id InPost id.
	 */
	public static function can_close( string $status, ?string $inpost_offer_id ): bool {
		if ( self::is_local_only( $inpost_offer_id ) ) {
			return false;
		}

		// Closing something already closed is a no-op that the API rejects, so it is not offered.
		return ! in_array( strtoupper( $status ), array( self::CLOSED, self::EXPIRED ), true );
	}

	/**
	 * Whether "reopen" is a legal operation.
	 *
	 * Applies to any DORMANT offer (closed, expired or sold out) that already carries an InPost id — all
	 * three are terminal-but-still-tracked states InPost accepts a reopen against. Offering it more widely
	 * (e.g. a live or never-created offer) produces API errors the merchant cannot act on.
	 *
	 * @param string      $status          Status.
	 * @param string|null $inpost_offer_id InPost id.
	 */
	public static function can_reopen( string $status, ?string $inpost_offer_id ): bool {
		if ( self::is_local_only( $inpost_offer_id ) ) {
			return false;
		}

		return in_array( strtoupper( $status ), self::DORMANT, true );
	}

	/**
	 * Derive a validation verdict from the stored validation payload.
	 *
	 * Mirrors Magento's computeValidationStatus(): the verdict is a function of the errors recorded, not an
	 * independently-writable field, so it cannot drift out of step with them.
	 *
	 * @param array<int, array<string, mixed>> $issues Validation issues.
	 * @param bool                             $validated Whether validation has run at all.
	 */
	public static function validation_verdict( array $issues, bool $validated = true ): string {
		if ( ! $validated ) {
			return self::VALIDATION_PENDING;
		}

		foreach ( $issues as $issue ) {
			if ( 'error' === ( $issue['severity'] ?? '' ) ) {
				return self::VALIDATION_ERRORS;
			}
		}

		return self::VALIDATION_PASSED;
	}

	/**
	 * Validation verdict labels.
	 *
	 * @return array<string, string>
	 */
	public static function validation_labels(): array {
		return array(
			self::VALIDATION_PENDING => __( 'Niesprawdzona', 'inpost-vonhalsky' ),
			self::VALIDATION_PASSED  => __( 'Poprawna', 'inpost-vonhalsky' ),
			self::VALIDATION_ERRORS  => __( 'Błędy', 'inpost-vonhalsky' ),
		);
	}
}
