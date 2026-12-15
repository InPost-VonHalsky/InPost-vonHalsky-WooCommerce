<?php
/**
 * Enumerates mappable WooCommerce product data (F06).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Mapping;

defined( 'ABSPATH' ) || exit;

/**
 * Lists every place on a WooCommerce product a value could come from, and reads it back.
 *
 * WooCommerce spreads product data across four unrelated mechanisms, and a merchant mapping an InPost
 * attribute may reasonably want any of them:
 *
 *   core:<field>   a first-class product property   (name, sku, weight, dimensions, price)
 *   tax:<taxonomy> a global attribute taxonomy      (pa_kolor, pa_rozmiar) — terms, so multi-valued
 *   attr:<name>    a per-product custom attribute   (not enumerable site-wide; matched by name)
 *   meta:<key>     a post meta key                  (the escape hatch for third-party plugins)
 *
 * Encoding the source type into the stored key is what makes one varchar column able to address all four.
 * Magento needs no such scheme because every product value there is an EAV attribute with a code; the cost
 * of WooCommerce's flexibility is that the mapping has to say *where* to look.
 *
 * `attr:` exists because custom product attributes cannot be listed without scanning every product — so the
 * merchant types the attribute's name and it is matched per product at send time. That is the only option
 * here that can silently resolve to nothing, which is why the offer validator reports unresolved mappings
 * rather than treating an empty value as "not required".
 */
final class ShopAttributeProvider {

	public const SOURCE_CORE = 'core';
	public const SOURCE_TAX  = 'tax';
	public const SOURCE_ATTR = 'attr';
	public const SOURCE_META = 'meta';

	/**
	 * Grouped options for a select control.
	 *
	 * @return array<string, array<string, string>> group label => [key => label]
	 */
	public function options(): array {
		$groups = array();

		$groups[ __( 'Pola produktu', 'inpost-vonhalsky' ) ] = $this->core_field_options();

		$taxonomies = $this->taxonomy_options();
		if ( array() !== $taxonomies ) {
			$groups[ __( 'Atrybuty globalne', 'inpost-vonhalsky' ) ] = $taxonomies;
		}

		$meta = $this->known_meta_options();
		if ( array() !== $meta ) {
			$groups[ __( 'Znane pola dodatkowe', 'inpost-vonhalsky' ) ] = $meta;
		}

		/**
		 * Filter the mappable product data sources.
		 *
		 * @param array<string, array<string, string>> $groups Grouped options.
		 */
		return (array) apply_filters( 'inpost_vh_shop_attribute_options', $groups );
	}

	/**
	 * A flat key => label map, for validating a submitted value.
	 *
	 * @return array<string, string>
	 */
	public function flat_options(): array {
		$flat = array();

		foreach ( $this->options() as $options ) {
			foreach ( $options as $key => $label ) {
				$flat[ (string) $key ] = (string) $label;
			}
		}

		return $flat;
	}

	/**
	 * Whether a stored key is one this provider understands.
	 *
	 * `attr:` and `meta:` keys are accepted even when absent from the option list, because both are
	 * free-text by design.
	 *
	 * @param string $key Stored key.
	 */
	public function is_valid_key( string $key ): bool {
		if ( '' === $key ) {
			return true;
		}

		[ $source, $name ] = $this->split( $key );

		if ( '' === $name ) {
			return false;
		}

		return match ( $source ) {
			self::SOURCE_CORE => array_key_exists( $key, $this->core_field_options() ),
			self::SOURCE_TAX  => taxonomy_exists( $name ),
			self::SOURCE_ATTR, self::SOURCE_META => true,
			default           => false,
		};
	}

	/**
	 * A human-readable label for a stored key.
	 *
	 * @param string $key Stored key.
	 */
	public function label_for( string $key ): string {
		if ( '' === $key ) {
			return __( '— nie zmapowano —', 'inpost-vonhalsky' );
		}

		$flat = $this->flat_options();

		if ( isset( $flat[ $key ] ) ) {
			return $flat[ $key ];
		}

		[ $source, $name ] = $this->split( $key );

		return match ( $source ) {
			self::SOURCE_ATTR => sprintf(
				/* translators: %s: attribute name */
				__( 'Atrybut produktu „%s”', 'inpost-vonhalsky' ),
				$name
			),
			self::SOURCE_META => sprintf(
				/* translators: %s: meta key */
				__( 'Pole dodatkowe „%s”', 'inpost-vonhalsky' ),
				$name
			),
			default           => $key,
		};
	}

	/**
	 * Read the mapped value from a product.
	 *
	 * @param string      $key     Stored key.
	 * @param \WC_Product $product Product.
	 *
	 * @return string[] Zero, one or many values. Multi-valued sources (taxonomies) return all terms, because
	 *                  an InPost attribute may accept many.
	 */
	public function read( string $key, \WC_Product $product ): array {
		if ( '' === $key ) {
			return array();
		}

		[ $source, $name ] = $this->split( $key );

		$values = match ( $source ) {
			self::SOURCE_CORE => $this->read_core( $name, $product ),
			self::SOURCE_TAX  => $this->read_taxonomy( $name, $product ),
			self::SOURCE_ATTR => $this->read_custom_attribute( $name, $product ),
			self::SOURCE_META => $this->read_meta( $name, $product ),
			default           => array(),
		};

		$values = array_map( static fn( $v ): string => trim( (string) $v ), $values );

		return array_values( array_filter( $values, static fn( string $v ): bool => '' !== $v ) );
	}

	/**
	 * The distinct values a source holds across the shop, for mapping them to dictionary options (GOKINT-1138).
	 *
	 * Global attributes list their terms; custom attributes and meta keys are read from product meta. Product
	 * fields (name, SKU...) hold a different value per product and are not listed.
	 *
	 * @param string $key   Stored key.
	 * @param int    $limit Most values returned.
	 *
	 * @return array{values:string[], listable:bool, truncated:bool}
	 */
	public function distinct_values( string $key, int $limit = 500 ): array {
		global $wpdb;

		[ $source, $name ] = '' === $key ? array( '', '' ) : $this->split( $key );
		$values            = array();
		$listable          = true;

		switch ( $source ) {
			case self::SOURCE_TAX:
				$terms  = taxonomy_exists( $name )
					? get_terms(
						array(
							'taxonomy'   => $name,
							'hide_empty' => false,
							'fields'     => 'names',
							'number'     => $limit + 1,
						)
					)
					: array();
				$values = is_array( $terms ) ? array_map( 'strval', $terms ) : array();
				break;

			case self::SOURCE_META:
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only listing for the mapping screen.
				$values = (array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' LIMIT %d",
						$name,
						$limit + 1
					)
				);
				// Serialized arrays are not values a merchant can map.
				$values = array_filter( $values, static fn( $v ): bool => ! is_serialized( (string) $v ) );
				break;

			case self::SOURCE_ATTR:
				$values = $this->custom_attribute_values( $name, $limit + 1 );
				break;

			default:
				$listable = false;
		}

		$clean = array();

		foreach ( $values as $value ) {
			foreach ( explode( '|', (string) $value ) as $part ) {
				$part = trim( $part );

				if ( '' !== $part ) {
					$clean[ mb_strtolower( $part ) ] = $part;
				}
			}
		}

		natcasesort( $clean );

		return array(
			'values'    => array_slice( array_values( $clean ), 0, $limit ),
			'listable'  => $listable,
			'truncated' => count( $clean ) > $limit,
		);
	}

	/**
	 * Values of a custom (per-product) attribute: the variations' own values and the products' attribute lists.
	 *
	 * @param string $name  Attribute name.
	 * @param int    $limit Most rows read per query.
	 *
	 * @return string[]
	 */
	private function custom_attribute_values( string $name, int $limit ): array {
		global $wpdb;

		$slug = sanitize_title( $name );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only listing for the mapping screen.
		$values = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' LIMIT %d",
				'attribute_' . $slug,
				$limit
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only listing for the mapping screen.
		$lists = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_product_attributes' AND meta_value LIKE %s LIMIT %d",
				'%' . $wpdb->esc_like( $slug ) . '%',
				max( $limit, 2000 )
			)
		);

		foreach ( $lists as $list ) {
			$attributes = maybe_unserialize( (string) $list );

			if ( ! is_array( $attributes ) ) {
				continue;
			}

			foreach ( $attributes as $attribute_key => $attribute ) {
				$matches = sanitize_title( (string) $attribute_key ) === $slug
					|| ( is_array( $attribute ) && sanitize_title( (string) ( $attribute['name'] ?? '' ) ) === $slug );

				if ( $matches && is_array( $attribute ) && empty( $attribute['is_taxonomy'] ) ) {
					$values[] = (string) ( $attribute['value'] ?? '' );
				}
			}
		}

		return array_map( 'strval', $values );
	}

	/**
	 * Read a single value, or '' when absent.
	 *
	 * @param string      $key     Stored key.
	 * @param \WC_Product $product Product.
	 */
	public function read_single( string $key, \WC_Product $product ): string {
		$values = $this->read( $key, $product );

		return $values[0] ?? '';
	}

	/**
	 * Core product fields.
	 *
	 * @return array<string, string>
	 */
	private function core_field_options(): array {
		return array(
			'core:name'              => __( 'Nazwa', 'inpost-vonhalsky' ),
			'core:sku'               => __( 'SKU', 'inpost-vonhalsky' ),
			'core:global_unique_id'  => __( 'GTIN/EAN (pole WooCommerce)', 'inpost-vonhalsky' ),
			'core:description'       => __( 'Opis', 'inpost-vonhalsky' ),
			'core:short_description' => __( 'Krótki opis', 'inpost-vonhalsky' ),
			'core:price'             => __( 'Cena', 'inpost-vonhalsky' ),
			'core:weight'            => __( 'Waga', 'inpost-vonhalsky' ),
			'core:length'            => __( 'Długość', 'inpost-vonhalsky' ),
			'core:width'             => __( 'Szerokość', 'inpost-vonhalsky' ),
			'core:height'            => __( 'Wysokość', 'inpost-vonhalsky' ),
			'core:stock_quantity'    => __( 'Stan magazynowy', 'inpost-vonhalsky' ),
			'core:slug'              => __( 'Slug', 'inpost-vonhalsky' ),
		);
	}

	/**
	 * Global attribute taxonomies.
	 *
	 * @return array<string, string>
	 */
	private function taxonomy_options(): array {
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
			return array();
		}

		$options = array();

		foreach ( (array) wc_get_attribute_taxonomies() as $taxonomy ) {
			if ( ! isset( $taxonomy->attribute_name ) ) {
				continue;
			}

			$name = function_exists( 'wc_attribute_taxonomy_name' )
				? wc_attribute_taxonomy_name( $taxonomy->attribute_name )
				: 'pa_' . $taxonomy->attribute_name;

			$label = isset( $taxonomy->attribute_label ) && '' !== $taxonomy->attribute_label
				? (string) $taxonomy->attribute_label
				: (string) $taxonomy->attribute_name;

			$options[ self::SOURCE_TAX . ':' . $name ] = sprintf( '%s (%s)', $label, $name );
		}

		return $options;
	}

	/**
	 * Meta keys worth offering by name.
	 *
	 * EAN has no single home in WooCommerce: core added `global_unique_id` in 9.2, and before that every
	 * plugin invented its own meta key. Offering the common ones saves the merchant guessing, and the
	 * free-text `meta:` option covers the rest.
	 *
	 * @return array<string, string>
	 */
	private function known_meta_options(): array {
		$candidates = array(
			'_ean'           => __( 'EAN (_ean)', 'inpost-vonhalsky' ),
			'_gtin'          => __( 'GTIN (_gtin)', 'inpost-vonhalsky' ),
			'_wpm_gtin_code' => __( 'GTIN (Product GTIN plugin)', 'inpost-vonhalsky' ),
			'_alg_ean'       => __( 'EAN (Barcodes plugin)', 'inpost-vonhalsky' ),
			'_woosb_ids'     => __( 'Bundle (_woosb_ids)', 'inpost-vonhalsky' ),
			'_manufacturer'  => __( 'Producent (_manufacturer)', 'inpost-vonhalsky' ),
			'_brand'         => __( 'Marka (_brand)', 'inpost-vonhalsky' ),
			'_mpn'           => __( 'Numer producenta (_mpn)', 'inpost-vonhalsky' ),
		);

		$options = array();

		foreach ( $candidates as $key => $label ) {
			$options[ self::SOURCE_META . ':' . $key ] = $label;
		}

		return $options;
	}

	/**
	 * Read a core field.
	 *
	 * @param string      $field   Field name.
	 * @param \WC_Product $product Product.
	 *
	 * @return array<int, mixed>
	 */
	private function read_core( string $field, \WC_Product $product ): array {
		$value = match ( $field ) {
			'name'              => $product->get_name(),
			'sku'               => $product->get_sku(),
			'description'       => $product->get_description(),
			'short_description' => $product->get_short_description(),
			'price'             => $product->get_price(),
			'weight'            => $product->get_weight(),
			'length'            => $product->get_length(),
			'width'             => $product->get_width(),
			'height'            => $product->get_height(),
			'stock_quantity'    => $product->get_stock_quantity(),
			'slug'              => $product->get_slug(),
			// Added in WooCommerce 9.2; absent on older installs, hence the guard rather than a direct call.
			'global_unique_id'  => method_exists( $product, 'get_global_unique_id' ) ? $product->get_global_unique_id() : '',
			default             => '',
		};

		return null === $value ? array() : array( $value );
	}

	/**
	 * Read a global attribute taxonomy.
	 *
	 * @param string      $taxonomy Taxonomy name.
	 * @param \WC_Product $product  Product.
	 *
	 * @return array<int, string>
	 */
	private function read_taxonomy( string $taxonomy, \WC_Product $product ): array {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}

		// A variation carries its attribute as a single value rather than as terms, so read the parent's
		// terms and narrow to what the variation selected.
		$product_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();

		$terms = wp_get_post_terms( $product_id, $taxonomy, array( 'fields' => 'names' ) );

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		if ( $product->is_type( 'variation' ) ) {
			$selected = $product->get_attribute( $taxonomy );

			if ( '' !== $selected ) {
				return array( $selected );
			}
		}

		return array_map( 'strval', (array) $terms );
	}

	/**
	 * Read a per-product custom attribute by name.
	 *
	 * @param string      $name    Attribute name.
	 * @param \WC_Product $product Product.
	 *
	 * @return array<int, string>
	 */
	private function read_custom_attribute( string $name, \WC_Product $product ): array {
		$value = $product->get_attribute( $name );

		if ( '' === $value ) {
			// WC_Product::get_attribute() matches on the sanitised name, so try that too before giving up.
			$value = $product->get_attribute( sanitize_title( $name ) );
		}

		if ( '' === $value ) {
			return array();
		}

		// Multiple values come back pipe-separated.
		return array_map( 'trim', explode( '|', $value ) );
	}

	/**
	 * Read a meta value.
	 *
	 * @param string      $key     Meta key.
	 * @param \WC_Product $product Product.
	 *
	 * @return array<int, mixed>
	 */
	private function read_meta( string $key, \WC_Product $product ): array {
		$value = $product->get_meta( $key, true );

		if ( '' === $value || null === $value ) {
			// A variation may inherit the value from its parent.
			if ( $product->is_type( 'variation' ) ) {
				$parent = wc_get_product( $product->get_parent_id() );

				if ( $parent instanceof \WC_Product ) {
					$value = $parent->get_meta( $key, true );
				}
			}
		}

		if ( is_array( $value ) ) {
			return array_values( $value );
		}

		return '' === $value || null === $value ? array() : array( $value );
	}

	/**
	 * Split a stored key into source and name.
	 *
	 * @param string $key Stored key.
	 *
	 * @return array{0:string, 1:string}
	 */
	private function split( string $key ): array {
		$position = strpos( $key, ':' );

		if ( false === $position ) {
			// Legacy or hand-written value with no prefix: treat it as a meta key, which is what an
			// unqualified name almost always is.
			return array( self::SOURCE_META, $key );
		}

		return array( substr( $key, 0, $position ), substr( $key, $position + 1 ) );
	}
}
