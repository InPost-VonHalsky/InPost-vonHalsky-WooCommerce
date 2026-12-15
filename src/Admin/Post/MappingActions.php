<?php
/**
 * Mapping save/delete handlers (F05/F06).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Post;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Mapping\ValueMapRepository;
use Inpost\VonHalsky\Support\AdminNotices;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Writes category links and attribute mappings.
 *
 * Both forms post here rather than to admin-ajax, so a save survives a slow request and the merchant lands on
 * a page that shows the result. Every handler follows the same order without exception: capability, nonce,
 * validate, write, redirect, exit.
 */
final class MappingActions {

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings   Settings.
	 * @param CategoryTreeReader         $reader     Tree reader.
	 * @param CategoryLinkRepository     $links      Category links.
	 * @param AttributeMappingRepository $attributes Attribute mappings.
	 * @param ValueMapRepository|null    $value_map  Dictionary value mappings; a fresh one when omitted.
	 */
	public function __construct(
		private Settings $settings,
		private CategoryTreeReader $reader,
		private CategoryLinkRepository $links,
		private AttributeMappingRepository $attributes,
		?ValueMapRepository $value_map = null
	) {
		$this->value_map = $value_map ?? new ValueMapRepository();
	}

	/**
	 * Dictionary value mappings.
	 *
	 * @var ValueMapRepository
	 */
	private ValueMapRepository $value_map;

	/**
	 * Register the handlers.
	 */
	public function register(): void {
		add_action( 'admin_post_inpost_vh_save_category_links', array( $this, 'save_category_links' ) );
		add_action( 'admin_post_inpost_vh_delete_category_links', array( $this, 'delete_category_links' ) );
		add_action( 'admin_post_inpost_vh_save_attribute_mapping', array( $this, 'save_attribute_mapping' ) );
		add_action( 'admin_post_inpost_vh_copy_attribute_mapping', array( $this, 'copy_attribute_mapping' ) );
		add_action( 'admin_post_inpost_vh_save_value_map', array( $this, 'save_value_map' ) );

		// WordPress has no foreign keys, so the link table has to be told when a product category goes away.
		// pre_delete_term fires while the term still exists, which is what we need to identify it.
		add_action( 'pre_delete_term', array( $this, 'on_term_deleted' ), 10, 2 );
	}

	/**
	 * Store the shop categories linked to one InPost category.
	 */
	public function save_category_links(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_save_category_links' );
		// The sniff only recognises the WordPress nonce functions when they are called as global functions,
		// so it cannot see the Security::verify_nonce() call directly above.
		// phpcs:disable WordPress.Security.NonceVerification.Missing

		$mapping_id = isset( $_POST['mapping_id'] ) ? absint( wp_unslash( $_POST['mapping_id'] ) ) : 0;

		$category = $this->reader->find( $mapping_id );

		if ( null === $category ) {
			AdminNotices::error( __( 'Nie znaleziono wskazanej kategorii InPost.', 'inpost-vonhalsky' ) );

			$this->back_to_categories();
		}

		// Leaf-only, enforced server-side. The UI already hides branches, but a mapping to a branch would be
		// accepted here and then rejected by InPost at publication time with a message the merchant cannot
		// act on — so it is refused at the point where it can be explained.
		if ( 1 !== (int) $category['is_leaf'] ) {
			AdminNotices::error(
				__( 'Mapować można wyłącznie kategorie końcowe — ta ma podkategorie.', 'inpost-vonhalsky' )
			);

			$this->back_to_categories();
		}

		$raw_terms = isset( $_POST['term_ids'] )
			? array_map( 'absint', (array) wp_unslash( $_POST['term_ids'] ) )
			: array();
		$term_ids  = array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		foreach ( $raw_terms as $raw ) {
			$term_id = absint( $raw );

			if ( $term_id <= 0 ) {
				continue;
			}

			// Only real product categories. A term id from another taxonomy would otherwise be stored and then
			// silently never match anything.
			$term = get_term( $term_id, 'product_cat' );

			if ( $term instanceof \WP_Term ) {
				$term_ids[] = $term_id;
			}
		}

		$stored = $this->links->replace_links( $mapping_id, $term_ids );

		if ( false === $stored ) {
			AdminNotices::error( __( 'Nie udało się zapisać powiązań kategorii. Dotychczasowe powiązania nie zostały usunięte; spróbuj ponownie.', 'inpost-vonhalsky' ) );
		} elseif ( 0 === $stored ) {
			AdminNotices::success(
				sprintf(
					/* translators: %s: InPost category name */
					__( 'Usunięto wszystkie powiązania kategorii „%s”.', 'inpost-vonhalsky' ),
					(string) $category['name']
				)
			);
		} else {
			AdminNotices::success(
				sprintf(
					/* translators: 1: number of shop categories, 2: InPost category name */
					_n(
						'Powiązano %1$d kategorię sklepu z „%2$s”.',
						'Powiązano %1$d kategorii sklepu z „%2$s”.',
						$stored,
						'inpost-vonhalsky'
					),
					$stored,
					(string) $category['name']
				)
			);
		}

		$this->back_to_categories();
	}

	/**
	 * Remove every link for an InPost category.
	 */
	public function delete_category_links(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_delete_category_links' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		$mapping_id = isset( $_REQUEST['mapping_id'] ) ? absint( wp_unslash( $_REQUEST['mapping_id'] ) ) : 0;

		$deleted = $this->links->delete_for_mapping( $mapping_id );

		AdminNotices::success(
			sprintf(
				/* translators: %d: number of links removed */
				_n( 'Usunięto %d powiązanie.', 'Usunięto %d powiązań.', $deleted, 'inpost-vonhalsky' ),
				$deleted
			)
		);

		$this->back_to_categories();
	}

	/**
	 * Store the attribute mapping for one category.
	 */
	public function save_attribute_mapping(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_save_attribute_mapping' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified by Security::verify_nonce() above.

		$inpost_category_id = isset( $_POST['inpost_category_id'] )
			? sanitize_text_field( wp_unslash( (string) $_POST['inpost_category_id'] ) )
			: '';

		$raw = isset( $_POST['mapping'] )
			? map_deep( (array) wp_unslash( $_POST['mapping'] ), 'sanitize_text_field' )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$mappings = array();

		foreach ( $raw as $relation_id => $key ) {
			$mappings[ absint( $relation_id ) ] = sanitize_text_field( (string) $key );
		}

		$result = $this->attributes->set_mappings( $mappings );

		if ( $result['rejected'] > 0 ) {
			AdminNotices::warning(
				sprintf(
					/* translators: 1: saved count, 2: rejected count */
					__( 'Zapisano %1$d mapowań, %2$d odrzucono — wskazywały na nieistniejące pole produktu.', 'inpost-vonhalsky' ),
					$result['saved'],
					$result['rejected']
				)
			);
		} else {
			AdminNotices::success(
				sprintf(
					/* translators: %d: number of mappings */
					_n( 'Zapisano %d mapowanie atrybutu.', 'Zapisano %d mapowań atrybutów.', $result['saved'], 'inpost-vonhalsky' ),
					$result['saved']
				)
			);
		}

		$this->back_to_attributes( $inpost_category_id );
	}

	/**
	 * Store the shop value -> dictionary option mapping of one attribute (GOKINT-1138).
	 *
	 * Only options of the attribute's own dictionary are accepted; anything else is dropped, so a crafted
	 * request cannot map a value to a foreign option.
	 */
	public function save_value_map(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_save_value_map' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified by Security::verify_nonce() above.

		$category     = isset( $_POST['inpost_category_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['inpost_category_id'] ) ) : '';
		$attribute_id = isset( $_POST['attribute_id'] ) ? absint( wp_unslash( $_POST['attribute_id'] ) ) : 0;
		$raw          = isset( $_POST['value_map'] ) && is_array( $_POST['value_map'] )
			? map_deep( wp_unslash( $_POST['value_map'] ), 'sanitize_text_field' )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$options = array_column( $this->attributes->options( $attribute_id, $this->settings->api_language() ), 'value', 'option_id' );
		$mapping = array();

		foreach ( (array) $raw as $row ) {
			$shop   = is_array( $row ) ? trim( (string) ( $row['shop'] ?? '' ) ) : '';
			$option = is_array( $row ) ? (string) ( $row['option'] ?? '' ) : '';

			if ( '' === $shop || ( '' !== $option && ! isset( $options[ $option ] ) ) ) {
				continue;
			}

			$mapping[ $shop ] = $option;
		}

		$result = array() === $options ? false : $this->value_map->save( $attribute_id, $mapping );

		if ( false === $result ) {
			AdminNotices::error( __( 'Nie udało się zapisać mapowania wartości.', 'inpost-vonhalsky' ) );
		} else {
			AdminNotices::success(
				sprintf(
					/* translators: 1: values mapped, 2: mappings removed */
					__( 'Zapisano mapowanie wartości: %1$d ustawionych, %2$d usuniętych. Oferty użyją go przy najbliższej wysyłce.', 'inpost-vonhalsky' ),
					$result['saved'],
					$result['removed']
				)
			);
		}

		$args = array(
			'category' => $category,
			'values'   => $attribute_id,
		);

		wp_safe_redirect( Menu::url( Menu::PAGE_ATTRIBUTE_MAPPING, $args ) );
		exit;
	}

	/**
	 * Copy one category's attribute mapping onto another.
	 */
	public function copy_attribute_mapping(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_copy_attribute_mapping' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified by Security::verify_nonce() above.

		$to   = isset( $_POST['to_category'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['to_category'] ) ) : '';
		$from = isset( $_POST['from_category'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['from_category'] ) ) : '';

		$overwrite = ! empty( $_POST['overwrite'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $from || '' === $to || $from === $to ) {
			AdminNotices::error( __( 'Wskaż inną kategorię źródłową.', 'inpost-vonhalsky' ) );

			$this->back_to_attributes( $to );
		}

		$result = $this->attributes->copy_mappings( $from, $to, $this->settings->api_language(), $overwrite );

		if ( 0 === $result['copied'] && 0 === $result['skipped'] ) {
			AdminNotices::warning(
				__( 'Nie skopiowano nic — kategorie nie mają wspólnych atrybutów albo źródło nie jest zmapowane.', 'inpost-vonhalsky' )
			);
		} else {
			AdminNotices::success(
				sprintf(
					/* translators: 1: copied count, 2: skipped count */
					__( 'Skopiowano %1$d mapowań, pominięto %2$d już ustawionych.', 'inpost-vonhalsky' ),
					$result['copied'],
					$result['skipped']
				)
			);
		}

		$this->back_to_attributes( $to );
	}

	/**
	 * Drop links to a product category being deleted.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy.
	 */
	public function on_term_deleted( $term_id, $taxonomy ): void {
		if ( 'product_cat' !== $taxonomy ) {
			return;
		}

		$this->links->delete_for_term( (int) $term_id );
	}

	/**
	 * Back to the category mapping screen.
	 */
	private function back_to_categories(): never {
		wp_safe_redirect( Menu::url( Menu::PAGE_CATEGORY_MAPPING ) );
		exit;
	}

	/**
	 * Back to the attribute mapping screen.
	 *
	 * @param string $inpost_category_id Category to reopen.
	 */
	private function back_to_attributes( string $inpost_category_id ): never {
		$args = '' !== $inpost_category_id ? array( 'category' => $inpost_category_id ) : array();

		wp_safe_redirect( Menu::url( Menu::PAGE_ATTRIBUTE_MAPPING, $args ) );
		exit;
	}
}
