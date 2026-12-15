<?php
/**
 * Product-hint lookups for bulk listing (F11).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Api\OffersService;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;

defined( 'ABSPATH' ) || exit;

/**
 * Asks InPost whether it already knows a product, for the one reason a merchant needs that on the bulk
 * listing screen: a product blocked for lacking a category mapping currently just says "map a category" and
 * leaves the merchant to search the tree themselves. If InPost's own catalogue already has this EAN, the
 * hint endpoint names the category directly, turning that into "map it to this one."
 *
 * Deliberately on-demand, one product at a time, triggered from the browser — never called from
 * ProductPreValidation::check_many(). That class is documented as HTTP-free on purpose so a 300-product
 * selection stays one page load; firing a hint lookup per row here would silently turn it into 300 blocking
 * HTTP calls.
 *
 * The suggestion is read-only. It never creates a category link itself — a wrong auto-mapping is worse than
 * none, because the merchant would have no reason to go check it — it only points at F05's mapping screen
 * with the suggested category pre-selected.
 */
final class ProductHintService {

	/**
	 * Constructor.
	 *
	 * @param Settings                 $settings   Settings.
	 * @param OffersService            $offers     Offers API.
	 * @param CategoryTreeReader       $categories Local category tree.
	 * @param EanResolver              $ean        EAN lookup shared with offer creation.
	 * @param HintCacheRepository|null $cache Cache of answers (GOKINT-1144); a fresh one when omitted.
	 */
	public function __construct(
		private Settings $settings,
		private OffersService $offers,
		private CategoryTreeReader $categories,
		private EanResolver $ean,
		?HintCacheRepository $cache = null
	) {
		$this->cache = $cache ?? new HintCacheRepository();
	}

	/**
	 * Cache of answers.
	 *
	 * @var HintCacheRepository
	 */
	private HintCacheRepository $cache;

	/**
	 * Hints for a product: by its EAN, or by its name when it has none and the name fallback is on.
	 *
	 * @param int $product_id Product id.
	 *
	 * @return array{ok:bool, hints:array<int, array<string, mixed>>, type:string, query:string, cached:bool, message:string}
	 */
	public function for_product( int $product_id ): array {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			return $this->search_failed( __( 'Produkt nie istnieje.', 'inpost-vonhalsky' ) );
		}

		$ean = $this->ean->resolve( $product );

		if ( '' !== $ean ) {
			return $this->search( HintCacheRepository::TYPE_EAN, $ean );
		}

		if ( ! $this->settings->get_bool( Settings::HINT_NAME_FALLBACK, true ) ) {
			return $this->search_failed( __( 'Brak EAN, a wyszukiwanie podpowiedzi po nazwie jest wyłączone.', 'inpost-vonhalsky' ) );
		}

		return $this->search( HintCacheRepository::TYPE_NAME, $this->search_name( $product ) );
	}

	/**
	 * Ask the InPost catalogue by EAN or by name, through the cache.
	 *
	 * A 404 is InPost saying it does not know the product: a miss, cached like a hit.
	 *
	 * @param string $type  ean|name.
	 * @param string $query EAN or name.
	 * @param int    $limit Most hints.
	 *
	 * @return array{ok:bool, hints:array<int, array<string, mixed>>, type:string, query:string, cached:bool, message:string}
	 */
	public function search( string $type, string $query, int $limit = 10 ): array {
		$type     = HintCacheRepository::TYPE_NAME === $type ? HintCacheRepository::TYPE_NAME : HintCacheRepository::TYPE_EAN;
		$query    = trim( $query );
		$language = $this->settings->api_language();

		if ( '' === $query ) {
			return $this->search_failed( __( 'Podaj EAN albo nazwę produktu.', 'inpost-vonhalsky' ) );
		}

		$cached = $this->cache->get( $type, $query, $language );

		if ( null !== $cached ) {
			return $this->searched( $type, $query, $cached['hints'], true );
		}

		$response = HintCacheRepository::TYPE_EAN === $type
			? $this->offers->hints( $query, '', $limit )
			: $this->offers->hints( '', $query, $limit );

		if ( ! $response->success && 404 !== $response->status_code ) {
			return $this->search_failed(
				'' !== (string) $response->error
					? (string) $response->error
					: __( 'InPost nie odpowiedział na zapytanie o podpowiedź.', 'inpost-vonhalsky' )
			);
		}

		$hints = $response->success ? ProductHintNormalizer::all( $response->items() ) : array();

		$this->cache->put( $type, $query, $language, $hints, $this->settings->get_int( Settings::HINT_CACHE_TTL, 86400 ) );

		return $this->searched( $type, $query, $hints, false );
	}

	/**
	 * A search result.
	 *
	 * @param string                           $type   ean|name.
	 * @param string                           $query  Query.
	 * @param array<int, array<string, mixed>> $hints  Hints.
	 * @param bool                             $cached From the cache.
	 *
	 * @return array{ok:bool, hints:array<int, array<string, mixed>>, type:string, query:string, cached:bool, message:string}
	 */
	private function searched( string $type, string $query, array $hints, bool $cached ): array {
		return array(
			'ok'      => true,
			'hints'   => $hints,
			'type'    => $type,
			'query'   => $query,
			'cached'  => $cached,
			'message' => array() === $hints ? __( 'InPost nie zna tego produktu — brak podpowiedzi.', 'inpost-vonhalsky' ) : '',
		);
	}

	/**
	 * A failed search.
	 *
	 * @param string $message Why.
	 *
	 * @return array{ok:bool, hints:array<int, array<string, mixed>>, type:string, query:string, cached:bool, message:string}
	 */
	private function search_failed( string $message ): array {
		return array(
			'ok'      => false,
			'hints'   => array(),
			'type'    => '',
			'query'   => '',
			'cached'  => false,
			'message' => $message,
		);
	}

	/**
	 * Suggest a category for one product.
	 *
	 * @param int $product_id Product id.
	 *
	 * @return array{available:bool, mapping_id:int, category_name:string, category_path:string, attribute_count:int, message:string}
	 */
	public function suggest( int $product_id ): array {
		$found = $this->for_product( $product_id );

		if ( ! $found['ok'] ) {
			return $this->unavailable( $found['message'] );
		}

		$hint = $found['hints'][0] ?? array();

		if ( array() === $hint ) {
			return $this->unavailable( __( 'InPost nie zna tego produktu — brak podpowiedzi.', 'inpost-vonhalsky' ) );
		}

		$local = $this->categories->find_by_inpost_id( $hint['category_id'], $this->settings->api_language() );

		if ( null === $local ) {
			// InPost's own catalogue is ahead of the locally synced tree — plausible right after InPost
			// adds a category and before the next sync run. Naming the gap beats a silent no-suggestion.
			return $this->unavailable(
				__( 'InPost zasugerował kategorię, której nie ma jeszcze w lokalnym drzewie — uruchom synchronizację kategorii.', 'inpost-vonhalsky' )
			);
		}

		return array(
			'available'       => true,
			'mapping_id'      => (int) $local['entity_id'],
			'category_name'   => (string) $local['name'],
			'category_path'   => $this->categories->path( (int) $local['entity_id'] ),
			'attribute_count' => $hint['attribute_count'],
			'message'         => '',
		);
	}

	/**
	 * The name to search the InPost catalogue by.
	 *
	 * A variation's own name carries its attribute values ("Koszulka - Czerwony, XL"), which the catalogue
	 * does not list, so its parent's name is used instead. Stored titles may hold HTML entities and tags,
	 * which would otherwise be sent to the API literally.
	 *
	 * @param \WC_Product $product Product.
	 */
	private function search_name( \WC_Product $product ): string {
		$name = $product->get_name();

		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );

			if ( $parent instanceof \WC_Product ) {
				$name = $parent->get_name();
			}
		}

		return trim( html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * No suggestion, with a reason the merchant can act on.
	 *
	 * @param string $message Reason.
	 *
	 * @return array{available:bool, mapping_id:int, category_name:string, category_path:string, attribute_count:int, message:string}
	 */
	private function unavailable( string $message ): array {
		return array(
			'available'       => false,
			'mapping_id'      => 0,
			'category_name'   => '',
			'category_path'   => '',
			'attribute_count' => 0,
			'message'         => $message,
		);
	}
}
