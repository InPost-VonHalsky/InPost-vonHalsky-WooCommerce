<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\OfferLifecycle;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers the class docblock's stated rule: every operation re-checks legality against OfferStatus rather
 * than trusting the caller (row action, bulk action, and WP-CLI all funnel through the same methods, and a
 * stale list-table page can ask for something that was legal thirty seconds ago), plus delete()'s refusal
 * to remove a still-live offer without an explicit force.
 *
 * Only the guard/early-return paths are covered — the success paths of close()/reopen() call the InPost
 * API via OffersService, which is a `final` class with a real HTTP/SDK chain underneath it and cannot be
 * mocked (Mockery cannot subclass a final class); see ApiStackFactory for why an inert instance is safe to
 * pass in here regardless.
 */
final class OfferLifecycleTest extends TestCase {

	private FakeWpdb $wpdb;
	private OfferRepository $offers;
	private OfferLifecycle $lifecycle;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();

		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->offers    = new OfferRepository( new Transaction( new Logger( new Settings() ) ) );

		$this->lifecycle = new OfferLifecycle(
			$this->offers,
			ApiStackFactory::offers_service(),
			ApiStackFactory::offer_refresher(),
			new Logger( new Settings() )
		);
	}

	private function seed_offer( array $overrides = array() ): void {
		$this->wpdb->next_get_row = array_replace(
			array(
				'entity_id'                => '1',
				'product_id'               => '10',
				'status'                   => OfferStatus::DRAFT,
				'inpost_offer_id'          => null,
				'is_draft'                 => '1',
				'require_api_sync'         => '0',
				'command_retry_count'      => '0',
				'inpost_validation'        => '',
				'inpost_rejection_reasons' => '',
			),
			$overrides
		);
	}

	public function test_close_refuses_an_unknown_offer(): void {
		$this->wpdb->next_get_row = null;

		$result = $this->lifecycle->close( 999 );

		self::assertFalse( $result['ok'] );
		self::assertStringContainsString( 'Nie znaleziono', $result['message'] );
	}

	public function test_close_refuses_a_draft_offer_without_calling_the_api(): void {
		$this->seed_offer( array( 'status' => OfferStatus::DRAFT, 'inpost_offer_id' => null ) );

		$result = $this->lifecycle->close( 1 );

		self::assertFalse( $result['ok'] );
		// No update() call means the guard returned before any write, let alone an API call.
		self::assertEmpty( $this->wpdb->calls_to( 'update' ) );
	}

	public function test_close_refuses_an_already_closed_offer(): void {
		$this->seed_offer( array( 'status' => OfferStatus::CLOSED, 'inpost_offer_id' => 'off-9' ) );

		self::assertFalse( $this->lifecycle->close( 1 )['ok'] );
	}

	public function test_reopen_refuses_an_offer_that_is_still_live(): void {
		$this->seed_offer( array( 'status' => OfferStatus::PUBLISHED, 'inpost_offer_id' => 'off-9' ) );

		$result = $this->lifecycle->reopen( 1 );

		self::assertFalse( $result['ok'] );
		self::assertStringContainsString( 'zamkniętą', $result['message'] );
	}

	public function test_reopen_refuses_a_closed_offer_with_no_inpost_id(): void {
		$this->seed_offer( array( 'status' => OfferStatus::CLOSED, 'inpost_offer_id' => null ) );

		self::assertFalse( $this->lifecycle->reopen( 1 )['ok'] );
	}

	public function test_set_draft_marks_a_published_offer_as_draft_and_clears_the_resync_flag(): void {
		$this->wpdb->next_update_result = 1;
		$this->seed_offer( array( 'status' => OfferStatus::PUBLISHED ) );

		$result = $this->lifecycle->set_draft( 1, true );

		self::assertTrue( $result['ok'] );

		$updates = $this->wpdb->calls_to( 'update' );
		self::assertSame( 1, $updates[0]['args'][1]['is_draft'] );
		// The second write clears require_api_sync so a just-drafted offer does not get resent behind the
		// merchant's back.
		self::assertSame( 0, $updates[1]['args'][1]['require_api_sync'] );
	}

	public function test_set_draft_false_does_not_touch_the_resync_flag(): void {
		$this->wpdb->next_update_result = 1;
		$this->seed_offer();

		$this->lifecycle->set_draft( 1, false );

		self::assertCount( 1, $this->wpdb->calls_to( 'update' ), 'Un-drafting must not write require_api_sync at all.' );
	}

	public function test_delete_refuses_a_live_offer_without_force(): void {
		$this->seed_offer( array( 'status' => OfferStatus::PUBLISHED, 'inpost_offer_id' => 'off-9' ) );

		$result = $this->lifecycle->delete( 1 );

		self::assertFalse( $result['ok'] );
		self::assertStringContainsString( 'aktywna w InPost', $result['message'] );
	}

	public function test_delete_allows_a_live_offer_when_forced(): void {
		update_option( \Inpost\VonHalsky\Db\SchemaInspector::ENGINE_OPTION, 'InnoDB' );
		$this->seed_offer( array( 'status' => OfferStatus::PUBLISHED, 'inpost_offer_id' => 'off-9' ) );
		$this->wpdb->next_get_var      = 0;
		$this->wpdb->next_query_result = 1;

		self::assertTrue( $this->lifecycle->delete( 1, true )['ok'] );
	}

	public function test_delete_allows_a_non_live_offer_without_force(): void {
		update_option( \Inpost\VonHalsky\Db\SchemaInspector::ENGINE_OPTION, 'InnoDB' );
		$this->seed_offer( array( 'status' => OfferStatus::DRAFT, 'inpost_offer_id' => null ) );
		$this->wpdb->next_get_var      = 0;
		$this->wpdb->next_query_result = 1;

		self::assertTrue( $this->lifecycle->delete( 1 )['ok'] );
	}

	public function test_bulk_aggregates_ok_and_failed_and_keys_messages_by_offer_id(): void {
		// Every id in this batch hits a guard path (unknown offer), so none of them ever reaches the API.
		$this->wpdb->next_get_row = null;

		$result = $this->lifecycle->bulk( 'close', array( 1, 2, 2 ) );

		self::assertSame( 0, $result['ok'] );
		self::assertSame( 2, $result['failed'], 'Duplicate ids must be de-duplicated before processing.' );
		self::assertArrayHasKey( 1, $result['messages'] );
		self::assertArrayHasKey( 2, $result['messages'] );
	}

	public function test_bulk_refuses_an_unknown_operation(): void {
		$this->wpdb->next_get_row = null;

		$result = $this->lifecycle->bulk( 'not_a_real_operation', array( 1 ) );

		self::assertSame( 1, $result['failed'] );
		self::assertStringContainsString( 'Nieznana operacja', $result['messages'][1] );
	}
}
