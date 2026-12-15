<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Integration\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Tests\Integration\Support\MockInpostApi;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;

/**
 * On stage every sent offer stayed PENDING for hours while the offer list showed "validation passed": InPost
 * reported why in metadata.validationErrors, next to the offer in getOffersByIdV1, and the refresh never
 * looked there.
 */
final class OfferRefresherTest extends \WP_UnitTestCase {

	private OfferRepository $offers;
	private MockInpostApi $api;

	public function setUp(): void {
		parent::setUp();

		$this->offers = new OfferRepository( new Transaction( new Logger( new Settings() ) ) );
		$this->api    = new MockInpostApi();
	}

	public function tearDown(): void {
		$this->api->uninstall();
		parent::tearDown();
	}

	public function test_inpost_validation_errors_next_to_the_offer_are_stored_on_it(): void {
		$offer_id = $this->offers->create( array( 'product_id' => 1 ) );
		$this->offers->save_remote( $offer_id, array( 'status' => 'PENDING', 'inpost_offer_id' => 'off-pending-1' ) );

		$this->api->queue_json(
			200,
			array(
				'metadata' => array(
					'validationErrors' => array(
						array(
							'validationCode'    => 'PRODUCT_DESCRIPTION_NOT_VALID',
							'validationMessage' => 'Opis produktu jest za krótki. Minimalna długość to 100 znaków.',
						),
					),
				),
				'offer'    => array(
					'id'     => 'off-pending-1',
					'status' => 'PENDING',
				),
			)
		);
		$this->api->install();

		self::assertTrue( ApiStackFactory::offer_refresher()->refresh( $offer_id ) );

		$offer = $this->offers->find( $offer_id );

		self::assertSame( 'PENDING', $offer['status'] );
		self::assertSame( OfferStatus::VALIDATION_ERRORS, $offer['inpost_validation_status'] );
		self::assertStringContainsString(
			'Minimalna długość to 100 znaków',
			(string) wp_json_encode( $offer['inpost_rejection_reasons'], JSON_UNESCAPED_UNICODE )
		);
	}

	/**
	 * An offer InPost rejected carries the reason in metadata.rejectionReasons[].reasonMessage (OpenAPI
	 * RejectionReason), possibly next to validationErrors.
	 */
	public function test_rejection_reasons_of_a_rejected_offer_are_stored_with_its_validation_errors(): void {
		$offer_id = $this->offers->create( array( 'product_id' => 1 ) );
		$this->offers->save_remote( $offer_id, array( 'status' => 'PUBLISHED', 'inpost_offer_id' => 'off-rejected-1' ) );

		$this->api->queue_json(
			200,
			array(
				'metadata' => array(
					'validationErrors' => array(
						array( 'validationCode' => 'IMAGE_NOT_VALID', 'validationMessage' => 'Zdjecie jest nieczytelne.' ),
					),
					'rejectionReasons' => array(
						array( 'reasonMessage' => 'Product is prohibited by policy.' ),
					),
				),
				'offer'    => array(
					'id'     => 'off-rejected-1',
					'status' => 'REJECTED',
				),
			)
		);
		$this->api->install();

		self::assertTrue( ApiStackFactory::offer_refresher()->refresh( $offer_id ) );

		$offer    = $this->offers->find( $offer_id );
		$messages = array_column( $offer['inpost_rejection_reasons'], 'message' );

		self::assertSame( OfferStatus::REJECTED, $offer['status'] );
		self::assertSame( array( 'Product is prohibited by policy.', 'Zdjecie jest nieczytelne.' ), $messages );
	}

	/**
	 * Stage: GET answered 404 for about two minutes after a create, and each refresh marked the new offer CLOSED.
	 */
	public function test_a_404_right_after_the_create_keeps_the_new_offer(): void {
		$offer_id = $this->sent_offer( gmdate( 'Y-m-d H:i:s' ), null );
		$this->api->queue_json( 404, array( 'message' => 'Offer not found' ) );
		$this->api->install();

		self::assertFalse( ApiStackFactory::offer_refresher()->refresh( $offer_id ) );
		self::assertSame( OfferStatus::SENT, $this->offers->find( $offer_id )['status'] );
	}

	public function test_a_404_for_an_offer_inpost_served_before_closes_it(): void {
		$offer_id = $this->sent_offer( gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) );
		$this->api->queue_json( 404, array( 'message' => 'Offer not found' ) );
		$this->api->install();

		self::assertTrue( ApiStackFactory::offer_refresher()->refresh( $offer_id ) );
		self::assertSame( OfferStatus::CLOSED, $this->offers->find( $offer_id )['status'] );
	}

	public function test_a_404_long_after_the_create_closes_an_offer_that_never_appeared(): void {
		$offer_id = $this->sent_offer( gmdate( 'Y-m-d H:i:s', time() - 2 * HOUR_IN_SECONDS ), null );
		$this->api->queue_json( 404, array( 'message' => 'Offer not found' ) );
		$this->api->install();

		self::assertTrue( ApiStackFactory::offer_refresher()->refresh( $offer_id ) );
		self::assertSame( OfferStatus::CLOSED, $this->offers->find( $offer_id )['status'] );
	}

	/**
	 * An offer the send path just created at InPost.
	 *
	 * @param string      $sent_at   When the create went out (last_api_sync_at, UTC).
	 * @param string|null $synced_at Last successful fetch, or null if InPost never served the offer.
	 */
	private function sent_offer( string $sent_at, ?string $synced_at ): int {
		$offer_id = $this->offers->create( array( 'product_id' => 1 ) );
		$this->offers->save_remote(
			$offer_id,
			array(
				'status'           => OfferStatus::SENT,
				'inpost_offer_id'  => 'off-new-' . $offer_id,
				'last_api_sync_at' => $sent_at,
				'synced_at'        => $synced_at,
			)
		);

		return $offer_id;
	}
}
