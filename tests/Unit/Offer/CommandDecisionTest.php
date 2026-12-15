<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Offer\CommandDecision;
use Inpost\VonHalsky\Offer\OfferStatus;
use PHPUnit\Framework\TestCase;

/**
 * PHPUnit coverage for the async command retry/give-up state machine — the "ponawianie komend" (command
 * retrying) the offer names as something its unit/functional test matrix must demonstrate. The class is
 * pure (no HTTP, no database), so every case is a direct assertion on decide()'s output; the two the class
 * docblock flags as the ones a naive port gets wrong are marked below.
 */
final class CommandDecisionTest extends TestCase {

	public function test_success_finalises_and_resets_the_retry_counter(): void {
		$decision = CommandDecision::decide( 'SUCCESS', 2 );

		self::assertSame( CommandDecision::FINALISE, $decision['action'] );
		self::assertSame( 0, $decision['retry_count'] );
		self::assertFalse( $decision['clear_offer_id'] );
		self::assertFalse( $decision['counts_attempt'] );
		self::assertSame( CommandDecision::STATUS_SUCCESS, CommandDecision::persisted_status( $decision['action'] ) );
		// FINALISE must not guess an offer status — the refresh that follows it is authoritative.
		self::assertNull( CommandDecision::offer_status( $decision['action'] ) );
	}

	public function test_pending_waits_and_changes_nothing(): void {
		$decision = CommandDecision::decide( 'PENDING', 1 );

		self::assertSame( CommandDecision::WAIT, $decision['action'] );
		self::assertSame( 1, $decision['retry_count'] );
		self::assertFalse( $decision['clear_offer_id'] );
	}

	public function test_failure_within_budget_retries_and_clears_the_optimistic_offer_id(): void {
		$decision = CommandDecision::decide( 'FAILURE', 0, 3 );

		self::assertSame( CommandDecision::RETRY, $decision['action'] );
		self::assertSame( 1, $decision['retry_count'] );
		self::assertTrue( $decision['clear_offer_id'] );
		self::assertTrue( $decision['counts_attempt'] );
	}

	public function test_the_last_attempt_inside_budget_still_retries(): void {
		self::assertSame( CommandDecision::RETRY, CommandDecision::decide( 'FAILURE', 2, 3 )['action'] );
	}

	public function test_exhausting_the_budget_gives_up_and_parks_the_offer(): void {
		$decision = CommandDecision::decide( 'FAILURE', 3, 3 );

		self::assertSame( CommandDecision::GIVE_UP, $decision['action'] );
		self::assertSame( 4, $decision['retry_count'] );
		self::assertSame( OfferStatus::ERROR_NOT_CREATED, CommandDecision::offer_status( CommandDecision::GIVE_UP ) );
	}

	public function test_zero_budget_gives_up_immediately(): void {
		self::assertSame( CommandDecision::GIVE_UP, CommandDecision::decide( 'FAILURE', 0, 0 )['action'] );
	}

	public function test_a_failed_poll_must_not_consume_retry_budget(): void {
		// The docblock names this as the case worth being careful about: a network blip while polling is
		// not the offer failing, so it must not count toward the retry budget even if a stale FAILURE body
		// happens to be present.
		$decision = CommandDecision::decide( 'FAILURE', 2, 3, false );

		self::assertSame( CommandDecision::WAIT, $decision['action'] );
		self::assertSame( 2, $decision['retry_count'] );
		self::assertFalse( $decision['counts_attempt'] );
		self::assertFalse( $decision['clear_offer_id'] );
		self::assertSame( 'poll_failed', $decision['reason'] );
	}

	/**
	 * @dataProvider absent_or_unknown_status_provider
	 */
	public function test_absent_and_unknown_statuses_wait_rather_than_fail( ?string $status, string $expected_reason ): void {
		$decision = CommandDecision::decide( $status, 1 );

		self::assertSame( CommandDecision::WAIT, $decision['action'] );
		self::assertSame( $expected_reason, $decision['reason'] );
		self::assertFalse( $decision['clear_offer_id'], 'An unknown status must not discard a live offer id.' );
	}

	/**
	 * @return array<string, array{0:?string, 1:string}>
	 */
	public static function absent_or_unknown_status_provider(): array {
		return array(
			'empty string' => array( '', 'status_absent' ),
			'null'         => array( null, 'status_absent' ),
			'unrecognised' => array( 'WOBBLE', 'unknown_status' ),
		);
	}

	public function test_status_matching_is_case_and_whitespace_tolerant(): void {
		self::assertSame( CommandDecision::FINALISE, CommandDecision::decide( 'success', 0 )['action'] );
		self::assertSame( CommandDecision::RETRY, CommandDecision::decide( '  FAILURE  ', 0, 3 )['action'] );
	}

	public function test_a_negative_stored_count_is_normalised_before_incrementing(): void {
		self::assertSame( 1, CommandDecision::decide( 'FAILURE', -5, 3 )['retry_count'] );
	}

	public function test_is_terminal_covers_finalise_give_up_and_abandon_only(): void {
		self::assertTrue( CommandDecision::is_terminal( CommandDecision::FINALISE ) );
		self::assertTrue( CommandDecision::is_terminal( CommandDecision::GIVE_UP ) );
		self::assertTrue( CommandDecision::is_terminal( CommandDecision::ABANDON ) );
		self::assertFalse( CommandDecision::is_terminal( CommandDecision::WAIT ) );
		self::assertFalse( CommandDecision::is_terminal( CommandDecision::RETRY ) );
	}

	public function test_persisted_status_maps_every_action(): void {
		self::assertSame( CommandDecision::STATUS_SUCCESS, CommandDecision::persisted_status( CommandDecision::FINALISE ) );
		self::assertSame( CommandDecision::STATUS_FAILURE, CommandDecision::persisted_status( CommandDecision::GIVE_UP ) );
		self::assertSame( CommandDecision::STATUS_FAILURE, CommandDecision::persisted_status( CommandDecision::RETRY ) );
		self::assertNull( CommandDecision::persisted_status( CommandDecision::ABANDON ) );
		self::assertSame( CommandDecision::STATUS_PENDING, CommandDecision::persisted_status( CommandDecision::WAIT ) );
	}

	public function test_explain_mentions_the_retry_budget_when_exhausted(): void {
		$decision = CommandDecision::decide( 'FAILURE', 3, 3 );

		self::assertStringContainsString( '3', CommandDecision::explain( $decision, 3 ) );
	}

	public function test_explain_returns_something_for_every_reason_decide_can_produce(): void {
		foreach ( array( 'SUCCESS', 'PENDING', '', 'FAILURE', 'WOBBLE' ) as $status ) {
			$decision = CommandDecision::decide( $status, 0, 3 );
			self::assertNotSame( '', CommandDecision::explain( $decision ) );
		}

		$decision = CommandDecision::decide( null, 0, 3, false );
		self::assertNotSame( '', CommandDecision::explain( $decision ) );
	}
}
