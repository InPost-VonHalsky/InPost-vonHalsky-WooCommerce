<?php
/**
 * Category and attribute endpoints.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the InPost category tree and per-category attributes.
 *
 * Caching mirrors Magento's, including the deliberate asymmetry: the tree is cached because a sync walks
 * the same nodes repeatedly, while per-category attributes are NOT, because those payloads are large,
 * are fetched exactly once per leaf per run, and caching them would only inflate the options table.
 */
final class CategoriesService extends ApiServiceAbstract {

	/**
	 * The API refuses depth greater than 3.
	 *
	 * The sync walks deeper than this by repeatedly re-fetching frontier nodes; the constant exists so
	 * that logic can never accidentally ask for 4.
	 */
	public const MAX_API_DEPTH = 3;

	private const CACHE_LIST_TTL   = 1800;
	private const CACHE_SINGLE_TTL = 3600;
	private const CACHE_PREFIX     = 'inpost_vh_cats_';

	/**
	 * List categories, optionally from a subtree.
	 *
	 * @param string|null $category_id Root of the subtree, or null for the whole tree.
	 * @param int         $depth       Requested depth, clamped to MAX_API_DEPTH.
	 * @param string|null $language    Language override.
	 * @param bool        $use_cache   Whether the cache may be used.
	 */
	public function list_categories( ?string $category_id = null, int $depth = self::MAX_API_DEPTH, ?string $language = null, bool $use_cache = true ): ApiResponse {
		$language = $language ?? $this->language();
		$depth    = $this->clamp_depth( $depth );

		$cache_key = $this->cache_key( 'list', array( $category_id, $depth, $language ) );

		if ( $use_cache ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return ApiResponse::ok( $cached, 200 );
			}
		}

		$response = $this->execute_without_org(
			'categories.list',
			function () use ( $category_id, $depth, $language ) {
				// Argument order: language, category id, depth.
				return $this->send( $this->sdk->categories()->getCategoriesV1Request( $language, $category_id, $depth ) );
			},
			array(
				'category_id' => $category_id,
				'depth'       => $depth,
				'language'    => $language,
			)
		);

		if ( $response->success && $use_cache ) {
			set_transient( $cache_key, $response->array_data(), self::CACHE_LIST_TTL );
		}

		return $response;
	}

	/**
	 * Fetch one category and its children.
	 *
	 * @param string      $category_id Category UUID.
	 * @param int         $depth       Requested depth, clamped.
	 * @param string|null $language    Language override.
	 * @param bool        $use_cache   Whether the cache may be used.
	 */
	public function get_category( string $category_id, int $depth = self::MAX_API_DEPTH, ?string $language = null, bool $use_cache = true ): ApiResponse {
		$language = $language ?? $this->language();
		$depth    = $this->clamp_depth( $depth );

		$cache_key = $this->cache_key( 'single', array( $category_id, $depth, $language ) );

		if ( $use_cache ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return ApiResponse::ok( $cached, 200 );
			}
		}

		$response = $this->execute_without_org(
			'categories.get',
			function () use ( $category_id, $depth, $language ) {
				// Argument order: category id, language, depth.
				return $this->send( $this->sdk->categories()->getCategoriesByIdV1Request( $category_id, $language, $depth ) );
			},
			array(
				'category_id' => $category_id,
				'depth'       => $depth,
				'language'    => $language,
			)
		);

		if ( $response->success && $use_cache ) {
			set_transient( $cache_key, $response->array_data(), self::CACHE_SINGLE_TTL );
		}

		return $response;
	}

	/**
	 * Attributes for one category, with their dictionary options embedded.
	 *
	 * There is no separate dictionary endpoint — the options arrive inside this response, which is why
	 * the attribute sync reads both from one call.
	 *
	 * Not cached, deliberately: see the class docblock.
	 *
	 * @param string      $category_id Category UUID.
	 * @param string|null $language     Language override.
	 */
	public function list_category_attributes( string $category_id, ?string $language = null ): ApiResponse {
		$language = $language ?? $this->language();

		return $this->execute_without_org(
			'categories.attributes',
			function () use ( $category_id, $language ) {
				// getCategoriesAttributesByCategoryIdV1($categoryId, $acceptLanguage) takes no limit/offset: the
				// endpoint returns the full attribute list in one response.
				return $this->send( $this->sdk->categories()->getCategoriesAttributesByCategoryIdV1Request( $category_id, $language ) );
			},
			array(
				'category_id' => $category_id,
				'language'    => $language,
			)
		);
	}

	/**
	 * Drop every cached category response.
	 *
	 * Called by the Refresh button and at the start of each sync run, so a run never builds on a stale
	 * tree.
	 *
	 * @return int Transients removed.
	 */
	public function flush_cache(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk transient cleanup has no core API.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::CACHE_PREFIX ) . '%'
			)
		);

		$removed = 0;
		foreach ( (array) $names as $name ) {
			$key = substr( (string) $name, strlen( '_transient_' ) );
			if ( delete_transient( $key ) ) {
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Clamp a requested depth into what the API accepts.
	 *
	 * @param int $depth Requested depth.
	 */
	private function clamp_depth( int $depth ): int {
		return max( 0, min( $depth, self::MAX_API_DEPTH ) );
	}

	/**
	 * Build a transient key.
	 *
	 * @param string       $kind  Cache bucket.
	 * @param array<mixed> $parts Key components.
	 */
	private function cache_key( string $kind, array $parts ): string {
		// Transient keys are limited to 172 characters, so a hash rather than the raw components.
		return self::CACHE_PREFIX . $kind . '_' . substr( hash( 'sha256', (string) wp_json_encode( $parts ) ), 0, 32 );
	}
}
