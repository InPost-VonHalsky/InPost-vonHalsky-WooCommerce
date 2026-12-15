<?php
/**
 * Minimal WC_Product double: only what ImageCollector::collect(), EanResolver::resolve() and
 * OfferPriceResolver::resolve() call.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

class WC_Product {

	/**
	 * @param int                  $id               Product id.
	 * @param int                  $image_id         Featured image attachment id.
	 * @param int[]                $gallery          Gallery attachment ids.
	 * @param array<string, mixed> $meta             Post meta, by key.
	 * @param string               $global_unique_id WooCommerce 9.2+ GTIN/EAN field.
	 */
	public function __construct(
		private int $id = 0,
		private int $image_id = 0,
		private array $gallery = array(),
		private array $meta = array(),
		private string $global_unique_id = ''
	) {}

	public function get_id(): int { return $this->id; }
	public function get_image_id(): int { return $this->image_id; }
	/** @return int[] */
	public function get_gallery_image_ids(): array { return $this->gallery; }
	public function is_type( string $type ): bool { return false; }
	public function get_meta( string $key, bool $single = true ): mixed { return $this->meta[ $key ] ?? ''; }
	public function get_global_unique_id(): string { return $this->global_unique_id; }
	// OfferPriceResolver: the prices come from the _price / _regular_price meta.
	public function get_price(): string { return (string) ( $this->meta['_price'] ?? '' ); }
	public function get_regular_price(): string { return (string) ( $this->meta['_regular_price'] ?? '' ); }
}
