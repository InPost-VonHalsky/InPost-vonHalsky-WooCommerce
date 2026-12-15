<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\ImageCollector;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Offer\OfferValidator;
use Inpost\VonHalsky\Offer\SendOfferService;
use Inpost\VonHalsky\Tests\Support\ApiStackFactory;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers how send() treats the draft flag: automatic sends refuse a draft, an explicit merchant send
 * (`$publish`) does not — but a publish that validation blocks must leave the offer a draft and say why.
 *
 * Only paths that stop before the API are covered here; the publish-and-create path needs the HTTP stack and
 * lives in the integration SendOfferServiceTest.
 */
final class SendOfferServiceTest extends TestCase {

	private FakeWpdb $wpdb;
	private OfferValidator $validator;
	private SendOfferService $sender;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();

		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;

		$settings        = new Settings();
		$attributes      = new AttributeMappingRepository( new ShopAttributeProvider() );
		$images          = new ImageCollector( $settings, new Logger( $settings ) );
		$this->validator = new OfferValidator( $settings, $attributes, $images );

		$this->sender = new SendOfferService(
			new OfferRepository( new Transaction( new Logger( $settings ) ) ),
			$this->validator,
			new OfferPayloadBuilder( $settings, $attributes, $images ),
			ApiStackFactory::offers_service(),
			new Logger( $settings )
		);
	}

	/**
	 * A draft with no category and empty satellites: validation is certain to block it.
	 */
	private function seed_invalid_draft(): void {
		$this->wpdb->next_get_row = array(
			'entity_id'                => '1',
			'product_id'               => '0',
			'status'                   => OfferStatus::DRAFT,
			'inpost_offer_id'          => null,
			'is_draft'                 => '1',
			'require_api_sync'         => '0',
			'command_retry_count'      => '0',
			'inpost_validation'        => '',
			'inpost_rejection_reasons' => '',
		);
	}

	public function test_an_automatic_send_refuses_a_draft_without_validating_or_writing(): void {
		$this->seed_invalid_draft();

		$result = $this->sender->send( 1 );

		self::assertFalse( $result['sent'] );
		self::assertSame( 'draft', $result['action'] );
		self::assertEmpty( $this->wpdb->calls_to( 'update' ) );
	}

	public function test_a_blocked_publish_keeps_the_draft_unsent_and_lists_the_reasons(): void {
		$this->seed_invalid_draft();

		$result = $this->sender->send( 1, publish: true );

		self::assertFalse( $result['sent'] );
		self::assertSame( 'invalid', $result['action'], 'A draft must not be refused as a draft when the merchant asked to send it.' );
		self::assertNotEmpty( $result['issues'] );

		foreach ( $this->validator->group( $result['issues'] )[ OfferValidator::ERROR ] as $issue ) {
			self::assertStringContainsString( (string) $issue['message'], $result['message'], 'Every blocking reason must reach the merchant.' );
		}

		foreach ( $this->wpdb->calls_to( 'update' ) as $update ) {
			self::assertArrayNotHasKey( 'is_draft', $update['args'][1], 'A blocked send must leave the draft flag alone.' );
		}
	}
}
