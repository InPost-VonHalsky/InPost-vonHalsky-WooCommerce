<?php
/**
 * Service and hook registration.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky;

use Inpost\VonHalsky\Admin\Ajax\BulkListingAjax;
use Inpost\VonHalsky\Admin\Ajax\ConnectionAjax;
use Inpost\VonHalsky\Admin\Ajax\MappingAjax;
use Inpost\VonHalsky\Admin\Ajax\OfferCategoryAjax;
use Inpost\VonHalsky\Admin\Ajax\OfferHintAjax;
use Inpost\VonHalsky\Admin\Post\BulkAttributeActions;
use Inpost\VonHalsky\Admin\Screen\BulkAttributeScreen;
use Inpost\VonHalsky\Offer\BulkAttributeEditService;
use Inpost\VonHalsky\Admin\Assets;
use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Admin\Post\AuthActions;
use Inpost\VonHalsky\Admin\Post\MappingActions;
use Inpost\VonHalsky\Admin\Post\OfferActions;
use Inpost\VonHalsky\Admin\Post\OfferFormActions;
use Inpost\VonHalsky\Admin\Post\SyncActions;
use Inpost\VonHalsky\Admin\Product\BulkListing;
use Inpost\VonHalsky\Admin\Screen\AttributeMappingScreen;
use Inpost\VonHalsky\Admin\Screen\CategoryMappingScreen;
use Inpost\VonHalsky\Admin\Screen\EventsScreen;
use Inpost\VonHalsky\Admin\Screen\OfferFormScreen;
use Inpost\VonHalsky\Admin\Screen\OffersScreen;
use Inpost\VonHalsky\Admin\Screen\OrdersScreen;
use Inpost\VonHalsky\Admin\Screen\SettingsScreen;
use Inpost\VonHalsky\Admin\Screen\StatusScreen;
use Inpost\VonHalsky\Api\ApiConnectionValidator;
use Inpost\VonHalsky\Api\ApiErrorHandler;
use Inpost\VonHalsky\Api\CategoriesService;
use Inpost\VonHalsky\Api\HttpClient;
use Inpost\VonHalsky\Api\OffersService;
use Inpost\VonHalsky\Api\OrdersService;
use Inpost\VonHalsky\Api\RateLimitGate;
use Inpost\VonHalsky\Api\SdkFactory;
use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Auth\OAuth2Service;
use Inpost\VonHalsky\Auth\PkceStore;
use Inpost\VonHalsky\Auth\Rest\CallbackController;
use Inpost\VonHalsky\Auth\TokenStore;
use Inpost\VonHalsky\Cli\AttributeSyncCommand;
use Inpost\VonHalsky\Cli\RefreshOfferCommand;
use Inpost\VonHalsky\Cli\RefreshOffersCommand;
use Inpost\VonHalsky\Cli\SendOfferCommand;
use Inpost\VonHalsky\Cli\SendOffersCommand;
use Inpost\VonHalsky\Cli\StatusCommand;
use Inpost\VonHalsky\Cli\SyncCategoriesCommand;
use Inpost\VonHalsky\Cli\SyncEventsCommand;
use Inpost\VonHalsky\Cli\SyncOrdersCommand;
use Inpost\VonHalsky\Cli\SyncOrganizationsCommand;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Db\Integrity;
use Inpost\VonHalsky\Db\Transaction;
use Inpost\VonHalsky\Emails\EmailControl;
use Inpost\VonHalsky\Events\EventCursor;
use Inpost\VonHalsky\Events\EventStore;
use Inpost\VonHalsky\Events\EventSyncService;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategorySearchIndex;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Mapping\ValueMapRepository;
use Inpost\VonHalsky\Offer\CommandPoller;
use Inpost\VonHalsky\Offer\EanResolver;
use Inpost\VonHalsky\Offer\ImageCollector;
use Inpost\VonHalsky\Offer\OfferCreationService;
use Inpost\VonHalsky\Offer\OfferJobs;
use Inpost\VonHalsky\Offer\HintApplyService;
use Inpost\VonHalsky\Offer\HintAttributeMapper;
use Inpost\VonHalsky\Offer\HintCacheRepository;
use Inpost\VonHalsky\Offer\OfferCategoryChangeService;
use Inpost\VonHalsky\Offer\OfferLifecycle;
use Inpost\VonHalsky\Offer\OfferPriceRecalculator;
use Inpost\VonHalsky\Offer\OfferPriceResolver;
use Inpost\VonHalsky\Offer\OfferPayloadBuilder;
use Inpost\VonHalsky\Offer\OfferRefresher;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferValidationPreview;
use Inpost\VonHalsky\Offer\OfferValidator;
use Inpost\VonHalsky\Offer\ProductHintService;
use Inpost\VonHalsky\Offer\ProductHooks;
use Inpost\VonHalsky\Offer\ProductPreValidation;
use Inpost\VonHalsky\Offer\SendOfferService;
use Inpost\VonHalsky\Orders\MarketplaceGateway;
use Inpost\VonHalsky\Orders\OrderImporter;
use Inpost\VonHalsky\Orders\OrderInvoiceDetails;
use Inpost\VonHalsky\Orders\OrderRepository;
use Inpost\VonHalsky\Orders\OrderSyncService;
use Inpost\VonHalsky\Organization\OrganizationApiClient;
use Inpost\VonHalsky\Organization\OrganizationRepository;
use Inpost\VonHalsky\Organization\OrganizationService;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Support\Health;
use Inpost\VonHalsky\Support\Lock;
use Inpost\VonHalsky\Support\SiteHealth;
use Inpost\VonHalsky\Sync\AttributeSyncService;
use Inpost\VonHalsky\Sync\AttributeUpserter;
use Inpost\VonHalsky\Sync\CategoryFrontier;
use Inpost\VonHalsky\Sync\CategorySyncService;
use Inpost\VonHalsky\Sync\CategoryUpserter;
use Inpost\VonHalsky\Sync\SyncRunRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Wires every service and hook outside the bootstrap core.
 *
 * Attaches to the two extension points Plugin fires, so the boot sequence in Plugin stays readable as
 * more subsystems land.
 */
final class Providers {

	/**
	 * Register.
	 */
	public static function init(): void {
		add_action( 'inpost_vh_register_services', array( self::class, 'services' ) );
		add_action( 'inpost_vh_register_hooks', array( self::class, 'hooks' ) );
	}

	/**
	 * Service factories.
	 *
	 * @param Container $c Container.
	 */
	public static function services( Container $c ): void {
		// ------------------------------------------------------------------ support
		$c->set( Lock::class, static fn(): Lock => new Lock() );

		$c->set(
			Integrity::class,
			static fn( Container $c ): Integrity => new Integrity(
				$c->get( Logger::class ),
				$c->get( Transaction::class )
			)
		);

		$c->set(
			Scheduler::class,
			static fn( Container $c ): Scheduler => new Scheduler(
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		// ------------------------------------------------------------------ auth
		$c->set( TokenStore::class, static fn(): TokenStore => new TokenStore() );
		$c->set( PkceStore::class, static fn(): PkceStore => new PkceStore() );

		$c->set(
			OAuth2Service::class,
			static fn( Container $c ): OAuth2Service => new OAuth2Service(
				$c->get( Settings::class ),
				$c->get( TokenStore::class ),
				$c->get( PkceStore::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			ConnectionManager::class,
			static fn( Container $c ): ConnectionManager => new ConnectionManager(
				$c->get( Settings::class ),
				$c->get( TokenStore::class ),
				$c->get( OAuth2Service::class ),
				$c->get( Lock::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			CallbackController::class,
			static fn( Container $c ): CallbackController => new CallbackController(
				$c->get( OAuth2Service::class ),
				$c->get( Logger::class )
			)
		);

		// ------------------------------------------------------------------ api
		$c->set(
			ApiErrorHandler::class,
			static fn( Container $c ): ApiErrorHandler => new ApiErrorHandler( $c->get( Logger::class ) )
		);

		$c->set(
			RateLimitGate::class,
			static fn( Container $c ): RateLimitGate => new RateLimitGate( $c->get( Logger::class ) )
		);

		$c->set(
			HttpClient::class,
			static fn( Container $c ): HttpClient => new HttpClient(
				$c->get( Settings::class ),
				$c->get( ConnectionManager::class ),
				$c->get( ApiErrorHandler::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			SdkFactory::class,
			static fn( Container $c ): SdkFactory => new SdkFactory(
				$c->get( Settings::class ),
				$c->get( ConnectionManager::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			CategoriesService::class,
			static fn( Container $c ): CategoriesService => new CategoriesService(
				$c->get( Settings::class ),
				$c->get( SdkFactory::class ),
				$c->get( ApiErrorHandler::class ),
				$c->get( RateLimitGate::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			ApiConnectionValidator::class,
			static fn( Container $c ): ApiConnectionValidator => new ApiConnectionValidator(
				$c->get( Settings::class ),
				$c->get( ConnectionManager::class ),
				$c->get( CategoriesService::class )
			)
		);

		// ------------------------------------------------------------------ organizations
		$c->set( OrganizationRepository::class, static fn(): OrganizationRepository => new OrganizationRepository() );

		$c->set(
			OrganizationApiClient::class,
			static fn( Container $c ): OrganizationApiClient => new OrganizationApiClient(
				$c->get( Settings::class ),
				$c->get( HttpClient::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			OrganizationService::class,
			static fn( Container $c ): OrganizationService => new OrganizationService(
				$c->get( Settings::class ),
				$c->get( OrganizationApiClient::class ),
				$c->get( OrganizationRepository::class ),
				$c->get( Logger::class )
			)
		);

		// ------------------------------------------------------------------ sync (F03/F04)
		$c->set( SyncRunRepository::class, static fn(): SyncRunRepository => new SyncRunRepository() );
		$c->set( CategoryFrontier::class, static fn(): CategoryFrontier => new CategoryFrontier() );

		$c->set(
			CategoryUpserter::class,
			static fn( Container $c ): CategoryUpserter => new CategoryUpserter( $c->get( Logger::class ) )
		);

		$c->set(
			AttributeUpserter::class,
			static fn( Container $c ): AttributeUpserter => new AttributeUpserter( $c->get( Logger::class ) )
		);

		$c->set(
			AttributeSyncService::class,
			static fn( Container $c ): AttributeSyncService => new AttributeSyncService(
				$c->get( Settings::class ),
				$c->get( CategoriesService::class ),
				$c->get( AttributeUpserter::class ),
				$c->get( SyncRunRepository::class ),
				$c->get( Scheduler::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			CategorySyncService::class,
			static fn( Container $c ): CategorySyncService => new CategorySyncService(
				$c->get( Settings::class ),
				$c->get( CategoriesService::class ),
				$c->get( CategoryUpserter::class ),
				$c->get( CategoryFrontier::class ),
				$c->get( SyncRunRepository::class ),
				$c->get( AttributeSyncService::class ),
				$c->get( Scheduler::class ),
				$c->get( Logger::class )
			)
		);

		// ------------------------------------------------------------------ mapping (F05/F06)
		$c->set( CategoryTreeReader::class, static fn(): CategoryTreeReader => new CategoryTreeReader() );
		$c->set( CategoryLinkRepository::class, static fn(): CategoryLinkRepository => new CategoryLinkRepository() );
		$c->set( ShopAttributeProvider::class, static fn(): ShopAttributeProvider => new ShopAttributeProvider() );

		$c->set(
			CategorySearchIndex::class,
			static fn(): CategorySearchIndex => new CategorySearchIndex()
		);

		$c->set(
			AttributeMappingRepository::class,
			static fn( Container $c ): AttributeMappingRepository => new AttributeMappingRepository(
				$c->get( ShopAttributeProvider::class ),
				$c->get( ValueMapRepository::class )
			)
		);

		$c->set( ValueMapRepository::class, static fn(): ValueMapRepository => new ValueMapRepository() );

		// ------------------------------------------------------------------ offers (F07-F11)
		$c->set(
			OffersService::class,
			static fn( Container $c ): OffersService => new OffersService(
				$c->get( Settings::class ),
				$c->get( SdkFactory::class ),
				$c->get( ApiErrorHandler::class ),
				$c->get( RateLimitGate::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			OfferRepository::class,
			static fn( Container $c ): OfferRepository => new OfferRepository( $c->get( Transaction::class ) )
		);

		$c->set(
			ImageCollector::class,
			static fn( Container $c ): ImageCollector => new ImageCollector(
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			OfferValidator::class,
			static fn( Container $c ): OfferValidator => new OfferValidator(
				$c->get( Settings::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( ImageCollector::class )
			)
		);

		$c->set(
			OfferPayloadBuilder::class,
			static fn( Container $c ): OfferPayloadBuilder => new OfferPayloadBuilder(
				$c->get( Settings::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( ImageCollector::class )
			)
		);

		$c->set(
			OfferRefresher::class,
			static fn( Container $c ): OfferRefresher => new OfferRefresher(
				$c->get( OfferRepository::class ),
				$c->get( OffersService::class ),
				$c->get( OfferValidator::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			SendOfferService::class,
			static fn( Container $c ): SendOfferService => new SendOfferService(
				$c->get( OfferRepository::class ),
				$c->get( OfferValidator::class ),
				$c->get( OfferPayloadBuilder::class ),
				$c->get( OffersService::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			CommandPoller::class,
			static fn( Container $c ): CommandPoller => new CommandPoller(
				$c->get( OfferRepository::class ),
				$c->get( OffersService::class ),
				$c->get( OfferRefresher::class ),
				$c->get( SendOfferService::class ),
				$c->get( Logger::class ),
				max( 0, (int) $c->get( Settings::class )->get( Settings::CREATE_MAX_RETRIES, 3 ) )
			)
		);

		$c->set(
			OfferLifecycle::class,
			static fn( Container $c ): OfferLifecycle => new OfferLifecycle(
				$c->get( OfferRepository::class ),
				$c->get( OffersService::class ),
				$c->get( OfferRefresher::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			OfferPriceResolver::class,
			static fn( Container $c ): OfferPriceResolver => new OfferPriceResolver( $c->get( Settings::class ) )
		);

		$c->set(
			OfferPriceRecalculator::class,
			static fn( Container $c ): OfferPriceRecalculator => new OfferPriceRecalculator(
				$c->get( OfferRepository::class ),
				$c->get( OfferPriceResolver::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			ProductHooks::class,
			static fn( Container $c ): ProductHooks => new ProductHooks(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( Logger::class ),
				$c->get( ImageCollector::class ),
				$c->get( OfferPriceResolver::class )
			)
		);

		$c->set(
			OfferCategoryChangeService::class,
			static fn( Container $c ): OfferCategoryChangeService => new OfferCategoryChangeService(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( CategoryTreeReader::class ),
				$c->get( CategoryLinkRepository::class ),
				$c->get( AttributeSyncService::class ),
				$c->get( Transaction::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			BulkAttributeEditService::class,
			static fn( Container $c ): BulkAttributeEditService => new BulkAttributeEditService(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( ShopAttributeProvider::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			BulkAttributeScreen::class,
			static fn( Container $c ): BulkAttributeScreen => new BulkAttributeScreen(
				$c->get( BulkAttributeEditService::class ),
				$c->get( ShopAttributeProvider::class )
			)
		);

		$c->set(
			BulkAttributeActions::class,
			static fn( Container $c ): BulkAttributeActions => new BulkAttributeActions( $c->get( BulkAttributeEditService::class ) )
		);

		$c->set(
			OfferHintAjax::class,
			static fn( Container $c ): OfferHintAjax => new OfferHintAjax(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( ProductHintService::class ),
				$c->get( HintApplyService::class ),
				$c->get( CategoryTreeReader::class )
			)
		);

		$c->set(
			OfferCategoryAjax::class,
			static fn( Container $c ): OfferCategoryAjax => new OfferCategoryAjax( $c->get( OfferCategoryChangeService::class ) )
		);

		$c->set(
			EanResolver::class,
			static fn( Container $c ): EanResolver => new EanResolver(
				$c->get( Settings::class ),
				$c->get( ShopAttributeProvider::class )
			)
		);

		$c->set(
			OfferCreationService::class,
			static fn( Container $c ): OfferCreationService => new OfferCreationService(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( CategoryLinkRepository::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( ShopAttributeProvider::class ),
				$c->get( EanResolver::class ),
				$c->get( Logger::class ),
				$c->get( OfferPriceResolver::class ),
				$c->get( ProductHintService::class ),
				$c->get( HintApplyService::class ),
				$c->get( CategoryTreeReader::class )
			)
		);

		$c->set( HintCacheRepository::class, static fn(): HintCacheRepository => new HintCacheRepository() );

		$c->set(
			HintAttributeMapper::class,
			static fn( Container $c ): HintAttributeMapper => new HintAttributeMapper(
				$c->get( Settings::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			HintApplyService::class,
			static fn( Container $c ): HintApplyService => new HintApplyService(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( HintAttributeMapper::class ),
				$c->get( CategoryTreeReader::class ),
				$c->get( Logger::class ),
				$c->get( OfferCategoryChangeService::class )
			)
		);

		$c->set(
			ProductPreValidation::class,
			static fn( Container $c ): ProductPreValidation => new ProductPreValidation(
				$c->get( Settings::class ),
				$c->get( CategoryLinkRepository::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( OfferRepository::class ),
				$c->get( EanResolver::class )
			)
		);

		$c->set(
			ProductHintService::class,
			static fn( Container $c ): ProductHintService => new ProductHintService(
				$c->get( Settings::class ),
				$c->get( OffersService::class ),
				$c->get( CategoryTreeReader::class ),
				$c->get( EanResolver::class ),
				$c->get( HintCacheRepository::class )
			)
		);

		$c->set(
			OfferJobs::class,
			static fn( Container $c ): OfferJobs => new OfferJobs(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( CommandPoller::class ),
				$c->get( SendOfferService::class ),
				$c->get( OfferRefresher::class ),
				$c->get( ProductHooks::class ),
				$c->get( Scheduler::class ),
				$c->get( Logger::class ),
				$c->get( OfferLifecycle::class ),
				$c->get( OfferPriceRecalculator::class )
			)
		);

		// ------------------------------------------------------------------ events (F12)
		$c->set( EventCursor::class, static fn(): EventCursor => new EventCursor() );
		$c->set( EventStore::class, static fn(): EventStore => new EventStore() );

		$c->set(
			EventSyncService::class,
			static fn( Container $c ): EventSyncService => new EventSyncService(
				$c->get( Settings::class ),
				$c->get( OffersService::class ),
				$c->get( EventCursor::class ),
				$c->get( EventStore::class ),
				$c->get( OfferRefresher::class ),
				$c->get( Scheduler::class ),
				$c->get( Logger::class )
			)
		);

		// ------------------------------------------------------------------ orders (F13/F14)
		$c->set(
			OrdersService::class,
			static fn( Container $c ): OrdersService => new OrdersService(
				$c->get( Settings::class ),
				$c->get( SdkFactory::class ),
				$c->get( ApiErrorHandler::class ),
				$c->get( RateLimitGate::class ),
				$c->get( Logger::class )
			)
		);

		$c->set( OrderRepository::class, static fn(): OrderRepository => new OrderRepository() );

		$c->set(
			OrderInvoiceDetails::class,
			static fn( Container $c ): OrderInvoiceDetails => new OrderInvoiceDetails( $c->get( OrderRepository::class ) )
		);

		$c->set(
			OrderImporter::class,
			static fn( Container $c ): OrderImporter => new OrderImporter(
				$c->get( Settings::class ),
				$c->get( OrderRepository::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			OrderSyncService::class,
			static fn( Container $c ): OrderSyncService => new OrderSyncService(
				$c->get( Settings::class ),
				$c->get( OrdersService::class ),
				$c->get( OrderRepository::class ),
				$c->get( OrderImporter::class ),
				$c->get( EventStore::class ),
				$c->get( Scheduler::class ),
				$c->get( Logger::class )
			)
		);

		// ------------------------------------------------------------------ emails (F15)
		$c->set(
			EmailControl::class,
			static fn( Container $c ): EmailControl => new EmailControl(
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			Health::class,
			static fn( Container $c ): Health => new Health(
				$c->get( Settings::class ),
				$c->get( ConnectionManager::class ),
				$c->get( ApiConnectionValidator::class ),
				$c->get( OrganizationService::class ),
				$c->get( SdkFactory::class ),
				$c->get( Scheduler::class ),
				$c->get( SyncRunRepository::class ),
				$c->get( CategoryUpserter::class ),
				$c->get( AttributeUpserter::class )
			)
		);

		$c->set(
			SiteHealth::class,
			static fn( Container $c ): SiteHealth => new SiteHealth( $c->get( Health::class ) )
		);

		// ------------------------------------------------------------------ admin
		$c->set( Menu::class, static fn(): Menu => new Menu() );
		$c->set( Assets::class, static fn(): Assets => new Assets() );

		$c->set(
			SettingsScreen::class,
			static fn( Container $c ): SettingsScreen => new SettingsScreen(
				$c->get( Settings::class ),
				$c->get( Config\SettingsSanitizer::class ),
				$c->get( ConnectionManager::class ),
				$c->get( OrganizationService::class ),
				$c->get( SdkFactory::class ),
				$c->get( Scheduler::class ),
				$c->get( ShopAttributeProvider::class )
			)
		);

		$c->set(
			AuthActions::class,
			static fn( Container $c ): AuthActions => new AuthActions(
				$c->get( OAuth2Service::class ),
				$c->get( ConnectionManager::class ),
				$c->get( OrganizationService::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			CategoryMappingScreen::class,
			static fn( Container $c ): CategoryMappingScreen => new CategoryMappingScreen(
				$c->get( Settings::class ),
				$c->get( CategoryLinkRepository::class ),
				$c->get( CategoryTreeReader::class ),
				$c->get( ApiConnectionValidator::class ),
				$c->get( SyncRunRepository::class )
			)
		);

		$c->set(
			AttributeMappingScreen::class,
			static fn( Container $c ): AttributeMappingScreen => new AttributeMappingScreen(
				$c->get( Settings::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( ShopAttributeProvider::class ),
				$c->get( CategoryTreeReader::class ),
				$c->get( ApiConnectionValidator::class ),
				$c->get( ValueMapRepository::class )
			)
		);

		$c->set(
			MappingAjax::class,
			static fn( Container $c ): MappingAjax => new MappingAjax(
				$c->get( Settings::class ),
				$c->get( CategoryTreeReader::class ),
				$c->get( CategorySearchIndex::class ),
				$c->get( CategoryLinkRepository::class )
			)
		);

		$c->set(
			MappingActions::class,
			static fn( Container $c ): MappingActions => new MappingActions(
				$c->get( Settings::class ),
				$c->get( CategoryTreeReader::class ),
				$c->get( CategoryLinkRepository::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( ValueMapRepository::class )
			)
		);

		$c->set(
			StatusScreen::class,
			static fn( Container $c ): StatusScreen => new StatusScreen(
				$c->get( Health::class ),
				$c->get( SyncRunRepository::class ),
				$c->get( Scheduler::class )
			)
		);

		$c->set(
			EventsScreen::class,
			static fn( Container $c ): EventsScreen => new EventsScreen( $c->get( EventStore::class ) )
		);

		$c->set(
			OrdersScreen::class,
			static fn( Container $c ): OrdersScreen => new OrdersScreen(
				$c->get( OrderRepository::class )
			)
		);

		$c->set(
			SyncActions::class,
			static fn( Container $c ): SyncActions => new SyncActions(
				$c->get( CategorySyncService::class ),
				$c->get( AttributeSyncService::class ),
				$c->get( SyncRunRepository::class )
			)
		);

		$c->set(
			OfferActions::class,
			static fn( Container $c ): OfferActions => new OfferActions(
				$c->get( SendOfferService::class ),
				$c->get( OfferLifecycle::class ),
				$c->get( OfferRefresher::class ),
				$c->get( Scheduler::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			OfferFormScreen::class,
			static fn( Container $c ): OfferFormScreen => new OfferFormScreen(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( OfferValidator::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( CategoryLinkRepository::class ),
				$c->get( CategoryTreeReader::class ),
				$c->get( ImageCollector::class ),
				$c->get( OfferPriceResolver::class ),
				$c->get( OfferCategoryChangeService::class )
			)
		);

		$c->set(
			OfferFormActions::class,
			static fn( Container $c ): OfferFormActions => new OfferFormActions(
				$c->get( Settings::class ),
				$c->get( OfferRepository::class ),
				$c->get( OfferValidator::class ),
				$c->get( AttributeMappingRepository::class ),
				$c->get( SendOfferService::class ),
				$c->get( Logger::class ),
				$c->get( OfferPriceResolver::class ),
				$c->get( OfferCategoryChangeService::class )
			)
		);

		$c->set(
			OffersScreen::class,
			static fn( Container $c ): OffersScreen => new OffersScreen(
				$c->get( OfferActions::class ),
				$c->get( ApiConnectionValidator::class ),
				$c->get( Scheduler::class )
			)
		);

		$c->set(
			BulkListing::class,
			static fn( Container $c ): BulkListing => new BulkListing(
				$c->get( Settings::class ),
				$c->get( ProductPreValidation::class ),
				$c->get( OfferCreationService::class ),
				$c->get( OfferRepository::class ),
				$c->get( OrganizationService::class ),
				$c->get( Scheduler::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			ConnectionAjax::class,
			static fn( Container $c ): ConnectionAjax => new ConnectionAjax(
				$c->get( ConnectionManager::class ),
				$c->get( CategoriesService::class ),
				$c->get( ApiConnectionValidator::class )
			)
		);

		// ------------------------------------------------------------------ cli (F17)
		$c->set(
			AttributeSyncCommand::class,
			static fn( Container $c ): AttributeSyncCommand => new AttributeSyncCommand(
				$c->get( AttributeSyncService::class ),
				$c->get( SyncRunRepository::class )
			)
		);

		$c->set(
			SyncCategoriesCommand::class,
			static fn( Container $c ): SyncCategoriesCommand => new SyncCategoriesCommand(
				$c->get( CategorySyncService::class ),
				$c->get( SyncRunRepository::class )
			)
		);

		$c->set(
			SyncEventsCommand::class,
			static fn( Container $c ): SyncEventsCommand => new SyncEventsCommand(
				$c->get( EventSyncService::class ),
				$c->get( EventCursor::class ),
				$c->get( Settings::class )
			)
		);

		$c->set(
			SyncOrdersCommand::class,
			static fn( Container $c ): SyncOrdersCommand => new SyncOrdersCommand( $c->get( OrderSyncService::class ) )
		);

		$c->set(
			SyncOrganizationsCommand::class,
			static fn( Container $c ): SyncOrganizationsCommand => new SyncOrganizationsCommand(
				$c->get( OrganizationService::class )
			)
		);

		$c->set(
			OfferValidationPreview::class,
			static fn( Container $c ): OfferValidationPreview => new OfferValidationPreview(
				$c->get( OfferRepository::class ),
				$c->get( OfferValidator::class )
			)
		);

		$c->set(
			SendOfferCommand::class,
			static fn( Container $c ): SendOfferCommand => new SendOfferCommand(
				$c->get( OfferActions::class ),
				$c->get( OfferRepository::class ),
				$c->get( OfferValidationPreview::class )
			)
		);

		$c->set(
			SendOffersCommand::class,
			static fn( Container $c ): SendOffersCommand => new SendOffersCommand(
				$c->get( SendOfferService::class ),
				$c->get( OfferRepository::class ),
				$c->get( OfferValidationPreview::class )
			)
		);

		$c->set(
			RefreshOfferCommand::class,
			static fn( Container $c ): RefreshOfferCommand => new RefreshOfferCommand( $c->get( OfferActions::class ) )
		);

		$c->set(
			RefreshOffersCommand::class,
			static fn( Container $c ): RefreshOffersCommand => new RefreshOffersCommand(
				$c->get( OfferRefresher::class ),
				$c->get( OfferRepository::class )
			)
		);

		$c->set(
			StatusCommand::class,
			static fn( Container $c ): StatusCommand => new StatusCommand(
				$c->get( Health::class ),
				$c->get( EventCursor::class ),
				$c->get( SyncRunRepository::class ),
				$c->get( Scheduler::class ),
				$c->get( Settings::class )
			)
		);

		$c->set(
			BulkListingAjax::class,
			static fn( Container $c ): BulkListingAjax => new BulkListingAjax(
				$c->get( ProductHintService::class )
			)
		);
	}

	/**
	 * Hook registration.
	 *
	 * @param Container $c Container.
	 */
	public static function hooks( Container $c ): void {
		// REST callback. Registered unconditionally: the redirect can arrive at any time.
		add_action( 'rest_api_init', array( $c->get( CallbackController::class ), 'register' ) );

		// Action Scheduler reconciliation. On init, behind a cheap fingerprint compare, so a truncated
		// queue table or a changed interval self-heals on the next request.
		add_action(
			'init',
			static function () use ( $c ): void {
				$scheduler = $c->get( Scheduler::class );
				if ( $scheduler->available() && $scheduler->needs_sync() ) {
					$scheduler->sync_all();
				}
			},
			20
		);

		// A settings save can change intervals and invalidate the API probe.
		add_action(
			'update_option_' . Settings::OPTION,
			static function () use ( $c ): void {
				$c->get( Scheduler::class )->sync_all();
				$c->get( ApiConnectionValidator::class )->flush_probe();
			},
			20
		);

		// Reconnecting or disconnecting changes what the probe would return.
		foreach ( array( 'inpost_vh_connected', 'inpost_vh_disconnected', 'inpost_vh_reauth_required' ) as $event ) {
			add_action(
				$event,
				static function () use ( $c ): void {
					$c->get( ApiConnectionValidator::class )->flush_probe();
				}
			);
		}

		// Registered outside the admin gate: MappingActions hooks pre_delete_term, and a term can be
		// deleted by WP-CLI or by another plugin on a front-end request.
		$c->get( MappingActions::class )->register();

		$c->get( EventSyncService::class )->register();

		// Passed the event sync so the order stream attaches to the same cursor, lease and dedup machinery the
		// offer stream uses, rather than reimplementing them.
		$c->get( OrderSyncService::class )->register( $c->get( EventSyncService::class ) );

		// Outside the admin gate as well: WooCommerce reduces stock on an imported order's status transition,
		// wherever the import runs.
		$c->get( OrderImporter::class )->register();

		// Email suppression must be registered outside the admin: WooCommerce sends mail from front-end requests
		// and from Action Scheduler workers, which is exactly where an imported order is created.
		$c->get( EmailControl::class )->register();

		// The order screen names an order's payment method only from a registered gateway; MarketplaceGateway is
		// never available at checkout.
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways   = is_array( $gateways ) ? $gateways : array();
				$gateways[] = MarketplaceGateway::class;

				return $gateways;
			}
		);

		// Orders imported before the gateway was renamed still store the old title. WooCommerce applies this
		// filter only to 'view' reads, so the list, 'Paid via', emails and REST show the current name while the
		// stored value stays untouched.
		add_filter(
			'woocommerce_order_get_payment_method_title',
			static function ( $title, $order ) {
				return $order instanceof \WC_Order && MarketplaceGateway::ID === $order->get_payment_method( 'edit' )
					? MarketplaceGateway::title()
					: $title;
			},
			10,
			2
		);

		// Lets the order importer resolve a product from an InPost offer id without depending on the offers
		// subsystem directly.
		add_filter(
			'inpost_vh_product_id_for_offer',
			static function ( $product_id, string $offer_id ) use ( $c ) {
				if ( (int) $product_id > 0 || '' === $offer_id ) {
					return $product_id;
				}

				$offer = $c->get( OfferRepository::class )->find_by_inpost_id( $offer_id );

				return null !== $offer ? (int) $offer['product_id'] : $product_id;
			},
			10,
			2
		);

		$c->get( OfferActions::class )->register();

		// BulkListing registers both admin-only filters AND an Action Scheduler handler for its queued batches.
		// Gating it on is_admin() would leave those batches with no listener, so the queued drafts would silently
		// never be created. The admin filters simply do not fire on front-end requests.
		$c->get( BulkListing::class )->register();

		// Offer jobs and product tracking. Outside the admin gate: Action Scheduler workers run on
		// front-end requests, and a stock decrement happens at checkout.
		$c->get( OfferJobs::class )->register();
		$c->get( ProductHooks::class )->register();

		// Sync batch handlers. Registered unconditionally — an Action Scheduler worker runs on a plain
		// front-end request where is_admin() is false, so gating these on the admin would silently break
		// every background sync.
		$c->get( CategorySyncService::class )->register();
		$c->get( AttributeSyncService::class )->register();

		// Housekeeping.
		add_action(
			'inpost_vh_housekeeping',
			static function () use ( $c ): void {
				$c->get( PkceStore::class )->sweep();
				$c->get( Lock::class )->sweep_expired();
				$c->get( Integrity::class )->sweep_all();
				$c->get( SyncRunRepository::class )->reclaim_stale();
				$c->get( SyncRunRepository::class )->purge_older_than( 30 );
				$c->get( EventStore::class )->purge_older_than( 90 );
				$c->get( HintCacheRepository::class )->purge_expired();
			}
		);

		// A deleted WooCommerce order must not leave a dangling link, or the marketplace order would
		// never be re-imported. Both hooks: HPOS fires the first, the posts table the second.
		$unlink = static function ( $order_id ) use ( $c ): void {
			$c->get( Integrity::class )->unlink_deleted_order( (int) $order_id );
		};
		add_action( 'woocommerce_delete_order', $unlink );
		add_action( 'woocommerce_trash_order', $unlink );

		// ------------------------------------------------------------------ WP-CLI (F17)
		// Registered before the is_admin() gate below, not after it: a WP-CLI request never satisfies
		// is_admin(), so a block placed after that early return would simply never run. WP-CLI's own
		// bootstrap runs ahead of plugins_loaded:20 (where this method fires), so the WP_CLI constant is
		// already defined here.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'inpost-vh sync-attributes', $c->get( AttributeSyncCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh sync-categories', $c->get( SyncCategoriesCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh sync-events', $c->get( SyncEventsCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh sync-orders', $c->get( SyncOrdersCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh sync-organizations', $c->get( SyncOrganizationsCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh send-offer', $c->get( SendOfferCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh send-offers', $c->get( SendOffersCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh refresh-offer', $c->get( RefreshOfferCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh refresh-offers', $c->get( RefreshOffersCommand::class ) );
			\WP_CLI::add_command( 'inpost-vh status', $c->get( StatusCommand::class ) );
		}

		// ------------------------------------------------------------------ Site Health (F18)

		/*
		 * Site Health (F18). Sits above the admin gate so WP-CLI, which is not an admin request, sees the
		 * same tests — `wp cron event run wp_site_health_scheduled_check` is what refreshes the dashboard
		 * Site Health widget on shops whose cron is driven from the shell.
		 *
		 * Plain front-end requests are deliberately excluded. Tools → Zdrowie witryny always gets the
		 * checks; a scheduled run spawned by wp-cron.php does not, and that is the trade we want: no shop
		 * page view should build the diagnostics graph for a filter it never applies.
		 *
		 * The container is touched inside the callback rather than outside, so the Health service and the
		 * services it pulls in are only built when the filter actually fires.
		 */
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_filter(
				'site_status_tests',
				static fn( array $tests ): array => $c->get( SiteHealth::class )->add_tests( $tests )
			);
		}

		if ( ! is_admin() ) {
			return;
		}

		// ------------------------------------------------------------------ admin-only

		/*
		 * Screens declare their pages on admin_menu at priority 5, NOT on admin_init.
		 *
		 * wp-admin/admin.php requires wp-admin/menu.php (which fires admin_menu) at line 163 and only fires
		 * admin_init at line 180 — so admin_menu runs FIRST. Declaring pages on admin_init meant Menu::register()
		 * read an empty inpost_vh_admin_pages filter, registered no subpages, and every subpage answered 403.
		 *
		 * Priority 5 puts the declarations before Menu::register() (priority 10) reads them. It is also late
		 * enough for the Settings API: wp-admin/includes/admin.php, which defines add_settings_section(), is
		 * loaded at line 102.
		 *
		 * The admin-post and admin-ajax handlers stay on admin_init, because admin-post.php and admin-ajax.php
		 * fire admin_init but never fire admin_menu.
		 */
		add_action( 'admin_menu', array( $c->get( Menu::class ), 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $c->get( Assets::class ), 'enqueue' ) );
		add_action( 'admin_menu', array( $c->get( SettingsScreen::class ), 'register' ), 5 );
		add_action( 'admin_init', array( $c->get( AuthActions::class ), 'register' ) );
		add_action( 'admin_init', array( $c->get( ConnectionAjax::class ), 'register' ) );
		add_action( 'admin_init', array( $c->get( BulkListingAjax::class ), 'register' ) );
		add_action( 'admin_menu', array( $c->get( StatusScreen::class ), 'register' ), 5 );
		add_action( 'admin_menu', array( $c->get( EventsScreen::class ), 'register' ), 5 );
		add_action( 'admin_menu', array( $c->get( OrdersScreen::class ), 'register' ), 5 );
		add_action( 'admin_init', array( $c->get( SyncActions::class ), 'register' ) );
		add_action( 'admin_menu', array( $c->get( CategoryMappingScreen::class ), 'register' ), 5 );
		add_action( 'admin_menu', array( $c->get( AttributeMappingScreen::class ), 'register' ), 5 );
		add_action( 'admin_init', array( $c->get( MappingAjax::class ), 'register' ) );
		add_action( 'admin_init', array( $c->get( OfferCategoryAjax::class ), 'register' ) );
		add_action( 'admin_init', array( $c->get( OfferHintAjax::class ), 'register' ) );
		add_action( 'admin_menu', array( $c->get( OffersScreen::class ), 'register' ), 5 );
		add_action( 'admin_menu', array( $c->get( BulkAttributeScreen::class ), 'register' ), 5 );
		add_action( 'admin_init', array( $c->get( BulkAttributeActions::class ), 'register' ) );
		add_action( 'admin_menu', array( $c->get( OfferFormScreen::class ), 'register' ), 5 );
		add_action( 'admin_init', array( $c->get( OfferFormActions::class ), 'register' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $c->get( OrderInvoiceDetails::class ), 'render' ) );
	}
}
