<?php
/**
 * Mapping AJAX endpoints (F05/F06).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Ajax;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategorySearchIndex;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the lazily-loaded category tree and the search box.
 *
 * Both endpoints exist because the catalogue is too large to ship to the browser. The tree returns one level
 * per request; search returns at most fifty hits with their paths. Neither can be used to enumerate the
 * catalogue in bulk: the tree needs a parent id per call and search needs a term of at least two characters.
 */
final class MappingAjax {

	/**
	 * Constructor.
	 *
	 * @param Settings               $settings Settings.
	 * @param CategoryTreeReader     $reader   Tree reader.
	 * @param CategorySearchIndex    $search   Search.
	 * @param CategoryLinkRepository $links    Links.
	 */
	public function __construct(
		private Settings $settings,
		private CategoryTreeReader $reader,
		private CategorySearchIndex $search,
		private CategoryLinkRepository $links
	) {}

	/**
	 * Register the endpoints.
	 */
	public function register(): void {
		add_action( 'wp_ajax_inpost_vh_category_tree', array( $this, 'tree' ) );
		add_action( 'wp_ajax_inpost_vh_category_search', array( $this, 'search_categories' ) );
		add_action( 'wp_ajax_inpost_vh_category_links', array( $this, 'links_for_category' ) );
	}

	/**
	 * One level of the tree.
	 */
	public function tree(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$parent_id = isset( $_REQUEST['parent'] ) ? absint( wp_unslash( $_REQUEST['parent'] ) ) : 0;

		$language = $this->settings->api_language();

		$nodes = 0 === $parent_id
			? $this->reader->roots( $language )
			: $this->reader->children( $parent_id, $language );

		wp_send_json_success(
			array(
				'parent' => $parent_id,
				'nodes'  => array_map( array( $this, 'shape_node' ), $nodes ),
			)
		);
	}

	/**
	 * Search leaf categories.
	 */
	public function search_categories(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$query = isset( $_REQUEST['q'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['q'] ) ) : '';

		if ( mb_strlen( trim( $query ) ) < CategorySearchIndex::MIN_QUERY_LENGTH ) {
			wp_send_json_success(
				array(
					'results' => array(),
					'message' => sprintf(
						/* translators: %d: minimum number of characters */
						_n(
							'Wpisz co najmniej %d znak.',
							'Wpisz co najmniej %d znaki.',
							CategorySearchIndex::MIN_QUERY_LENGTH,
							'inpost-vonhalsky'
						),
						CategorySearchIndex::MIN_QUERY_LENGTH
					),
				)
			);
		}

		$results = $this->search->search( $query, $this->settings->api_language() );

		wp_send_json_success(
			array(
				'results' => $results,
				'capped'  => count( $results ) >= CategorySearchIndex::MAX_RESULTS,
				'message' => array() === $results
					? __( 'Brak kategorii końcowych pasujących do zapytania.', 'inpost-vonhalsky' )
					: '',
			)
		);
	}

	/**
	 * Which shop categories an InPost category is linked to.
	 */
	public function links_for_category(): void {
		Security::verify_ajax_nonce();
		Security::require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$mapping_id = isset( $_REQUEST['mapping'] ) ? absint( wp_unslash( $_REQUEST['mapping'] ) ) : 0;

		$category = $this->reader->find( $mapping_id );

		if ( null === $category ) {
			wp_send_json_error( array( 'message' => __( 'Nie znaleziono kategorii InPost.', 'inpost-vonhalsky' ) ), 404 );
		}

		$term_ids = $this->links->term_ids_for( $mapping_id );
		$terms    = array();

		foreach ( $term_ids as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );

			if ( ! $term instanceof \WP_Term ) {
				// The term was deleted without the cleanup hook firing (a direct SQL delete, or an import).
				// Reporting it lets the UI show it as stale instead of rendering a blank row.
				$terms[] = array(
					'term_id' => $term_id,
					'name'    => sprintf(
						/* translators: %d: term id */
						__( 'usunięta kategoria (#%d)', 'inpost-vonhalsky' ),
						$term_id
					),
					'path'    => '',
					'missing' => true,
				);

				continue;
			}

			$terms[] = array(
				'term_id' => $term_id,
				'name'    => $term->name,
				'path'    => $this->term_path( $term ),
				'missing' => false,
			);
		}

		wp_send_json_success(
			array(
				'mapping_id' => $mapping_id,
				'name'       => (string) $category['name'],
				'path'       => $this->reader->path( $mapping_id ),
				'is_leaf'    => 1 === (int) $category['is_leaf'],
				'terms'      => $terms,
			)
		);
	}

	/**
	 * Shape a tree node for JSON.
	 *
	 * @param array<string, mixed> $node Node.
	 *
	 * @return array<string, mixed>
	 */
	private function shape_node( array $node ): array {
		return array(
			'id'          => (int) $node['entity_id'],
			'inpostId'    => (string) $node['inpost_category_id'],
			'name'        => (string) $node['name'],
			'level'       => (int) $node['level'],
			'isLeaf'      => (bool) $node['is_leaf'],
			'hasChildren' => (bool) $node['has_children'],
			'linkCount'   => (int) $node['link_count'],
		);
	}

	/**
	 * A product category's full path.
	 *
	 * @param \WP_Term $term Term.
	 */
	private function term_path( \WP_Term $term ): string {
		$ancestors = get_ancestors( $term->term_id, 'product_cat', 'taxonomy' );

		if ( array() === $ancestors ) {
			return $term->name;
		}

		$names = array();

		foreach ( array_reverse( $ancestors ) as $ancestor_id ) {
			$ancestor = get_term( (int) $ancestor_id, 'product_cat' );

			if ( $ancestor instanceof \WP_Term ) {
				$names[] = $ancestor->name;
			}
		}

		$names[] = $term->name;

		return implode( ' › ', $names );
	}
}
