<?php
/**
 * Test helper: inert instances of the SDK/Auth service graph.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Support;

use Inpost\VonHalsky\Api\ApiErrorHandler;
use Inpost\VonHalsky\Api\CategoriesService;
use Inpost\VonHalsky\Api\OffersService;
use Inpost\VonHalsky\Api\OrdersService;
use Inpost\VonHalsky\Api\RateLimitGate;
use Inpost\VonHalsky\Api\SdkFactory;
use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Auth\OAuth2Service;
use Inpost\VonHalsky\Auth\PkceStore;
use Inpost\VonHalsky\Auth\TokenStore;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\ImageCollector;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRefresher;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferValidator;
use Inpost\VonHalsky\Offer\SendOfferService;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Support\Lock;
use Inpost\VonHalsky\Sync\AttributeSyncService;
use Inpost\VonHalsky\Sync\AttributeUpserter;
use Inpost\VonHalsky\Sync\CategoryFrontier;
use Inpost\VonHalsky\Sync\CategorySyncService;
use Inpost\VonHalsky\Sync\CategoryUpserter;
use Inpost\VonHalsky\Sync\SyncRunRepository;

/**
 * Builds real SDK/Auth service graphs for higher-level tests.
 *
 * Constructors perform no I/O. Tests can exercise returned services after installing a MockInpostApi
 * handler, without subclassing the SDK/Auth classes, which are final.
 */
final class ApiStackFactory {

	public static function settings(): Settings {
		return new Settings();
	}

	public static function logger(): Logger {
		return new Logger( self::settings() );
	}

	public static function offer_repository(): OfferRepository {
		return new OfferRepository( new Transaction( self::logger() ) );
	}

	public static function offers_service(): OffersService {
		$settings = self::settings();
		$logger   = self::logger();

		$connection = new ConnectionManager(
			$settings,
			new TokenStore(),
			new OAuth2Service( $settings, new TokenStore(), new PkceStore(), $logger ),
			new Lock(),
			$logger
		);

		return new OffersService(
			$settings,
			new SdkFactory( $settings, $connection, $logger ),
			new ApiErrorHandler( $logger ),
			new RateLimitGate( $logger ),
			$logger
		);
	}

	public static function attribute_sync_service(): AttributeSyncService {
		$settings = self::settings();
		$logger   = self::logger();

		$connection = new ConnectionManager(
			$settings,
			new TokenStore(),
			new OAuth2Service( $settings, new TokenStore(), new PkceStore(), $logger ),
			new Lock(),
			$logger
		);

		return new AttributeSyncService(
			$settings,
			new CategoriesService( $settings, new SdkFactory( $settings, $connection, $logger ), new ApiErrorHandler( $logger ), new RateLimitGate( $logger ), $logger ),
			new AttributeUpserter( $logger ),
			new SyncRunRepository(),
			new Scheduler( $settings, $logger ),
			$logger
		);
	}

	public static function category_sync_service(): CategorySyncService {
		$settings = self::settings();
		$logger   = self::logger();

		$connection = new ConnectionManager(
			$settings,
			new TokenStore(),
			new OAuth2Service( $settings, new TokenStore(), new PkceStore(), $logger ),
			new Lock(),
			$logger
		);

		return new CategorySyncService(
			$settings,
			new CategoriesService( $settings, new SdkFactory( $settings, $connection, $logger ), new ApiErrorHandler( $logger ), new RateLimitGate( $logger ), $logger ),
			new CategoryUpserter( $logger ),
			new CategoryFrontier(),
			new SyncRunRepository(),
			self::attribute_sync_service(),
			new Scheduler( $settings, $logger ),
			$logger
		);
	}

	public static function offer_validator(): OfferValidator {
		$settings = self::settings();

		return new OfferValidator(
			$settings,
			new AttributeMappingRepository( new ShopAttributeProvider() ),
			new ImageCollector( $settings, self::logger() )
		);
	}

	public static function offer_refresher(): OfferRefresher {
		return new OfferRefresher( self::offer_repository(), self::offers_service(), self::offer_validator(), self::logger() );
	}

	public static function offer_payload_builder(): OfferPayloadBuilder {
		$settings = self::settings();

		return new OfferPayloadBuilder(
			$settings,
			new AttributeMappingRepository( new ShopAttributeProvider() ),
			new ImageCollector( $settings, self::logger() )
		);
	}

	public static function send_offer_service(): SendOfferService {
		return new SendOfferService(
			self::offer_repository(),
			self::offer_validator(),
			self::offer_payload_builder(),
			self::offers_service(),
			self::logger()
		);
	}

	public static function orders_service(): OrdersService {
		$settings = self::settings();
		$logger   = self::logger();

		$connection = new ConnectionManager(
			$settings,
			new TokenStore(),
			new OAuth2Service( $settings, new TokenStore(), new PkceStore(), $logger ),
			new Lock(),
			$logger
		);

		return new OrdersService(
			$settings,
			new SdkFactory( $settings, $connection, $logger ),
			new ApiErrorHandler( $logger ),
			new RateLimitGate( $logger ),
			$logger
		);
	}
}
