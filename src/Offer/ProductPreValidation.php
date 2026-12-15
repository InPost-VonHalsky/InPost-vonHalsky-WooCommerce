<?php
/**
 * Batch pre-validation for bulk listing (F11).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Offer\Validation\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Judges whether products can be listed, before any offer is created.
 *
 * Three verdicts, and the distinction is the whole point of the screen it feeds:
 *
 *   blocked  cannot proceed — no category mapping, or the product is not a sellable unit
 *   warning  will be created, but the offer will not publish until something is fixed
 *   ready    nothing known to be wrong
 *
 * A merchant selecting four hundred products needs to know which twelve are hopeless and which forty will
 * create drafts that then sit there failing validation. Reporting one undifferentiated list of complaints —
 * which is what a plain per-offer validation pass produces — is the thing that makes bulk listing feel
 * unusable.
 *
 * Deliberately cheaper than OfferValidator: no image collection, no HTTP. It runs against hundreds of products
 * in one page load, so it checks only what can be answered from the database and the product object.
 */
final class ProductPreValidation {

	public const READY   = 'ready';
	public const WARNING = 'warning';
	public const BLOCKED = 'blocked';

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings   Settings.
	 * @param CategoryLinkRepository     $links      Category links.
	 * @param AttributeMappingRepository $attributes Attribute mappings.
	 * @param OfferRepository            $offers     Offer repository.
	 * @param EanResolver                $ean        EAN lookup.
	 */
	public function __construct(
		private Settings $settings,
		private CategoryLinkRepository $links,
		private AttributeMappingRepository $attributes,
		private OfferRepository $offers,
		private EanResolver $ean
	) {}

	/**
	 * Judge one product.
	 *
	 * @param int $product_id Product id.
	 *
	 * @return array{product_id:int, name:string, verdict:string, reasons:array<int, string>, category:string, category_name:string}
	 */
	public function check( int $product_id ): array {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof \WC_Product ) {
			return $this->verdict( $product_id, '', self::BLOCKED, array( __( 'Produkt nie istnieje.', 'inpost-vonhalsky' ) ) );
		}

		$name    = $product->get_name();
		$reasons = array();
		$blocked = array();

		if ( $product->is_type( 'variable' ) ) {
			$blocked[] = __( 'Produkt z wariantami — wystaw poszczególne warianty.', 'inpost-vonhalsky' );
		}

		if ( array() !== $this->offers->find_by_product( $product_id ) ) {
			$blocked[] = __( 'Ma już ofertę InPost.', 'inpost-vonhalsky' );
		}

		$language   = $this->settings->api_language();
		$candidates = $this->links->resolve_for_product( $product_id, $language );

		$category      = '';
		$category_name = '';

		if ( array() === $candidates ) {
			// The requirement is explicit: products without a category mapping are blocked. With productization
			// on, a product with an EAN may still get its category from the InPost catalogue when the draft is
			// created (GOKINT-1144); that needs an API call, so here it is only announced, never checked.
			if ( $this->settings->get_bool( Settings::PRODUCTIZATION, true ) && '' !== $this->ean->resolve( $product ) ) {
				$reasons[] = __( 'Brak zmapowanej kategorii InPost — przy tworzeniu oferty kategoria zostanie zmapowana z katalogu InPost, jeśli katalog zna ten produkt. W przeciwnym razie produkt zostanie pominięty.', 'inpost-vonhalsky' );
			} else {
				$blocked[] = __( 'Brak zmapowanej kategorii InPost.', 'inpost-vonhalsky' );
			}
		} else {
			$category      = (string) $candidates[0]['inpost_category_id'];
			$category_name = (string) $candidates[0]['name'];

			if ( count( $candidates ) > 1 ) {
				$reasons[] = sprintf(
					/* translators: %d: number of candidate categories */
					__( 'Pasuje %d kategorii InPost — wybrana zostanie najbardziej szczegółowa.', 'inpost-vonhalsky' ),
					count( $candidates )
				);
			}
		}

		// Everything below is a warning: the draft is still worth creating, and the merchant can fix these on
		// the offer form before sending.
		$ean = $this->ean->resolve( $product );

		if ( '' === $ean ) {
			$allow_alt = (bool) $this->settings->get( Settings::ALLOW_ALT_IDENTIFICATION, false );

			$reasons[] = $allow_alt
				? __( 'Brak EAN — publikacja może zostać odrzucona.', 'inpost-vonhalsky' )
				: __( 'Brak EAN — publikacja będzie zablokowana.', 'inpost-vonhalsky' );
		} elseif ( ! Rules::is_valid_gtin( $ean ) ) {
			$reasons[] = __( 'EAN ma nieprawidłową cyfrę kontrolną.', 'inpost-vonhalsky' );
		}

		if ( 0 === (int) $product->get_image_id() && array() === $product->get_gallery_image_ids() ) {
			$reasons[] = __( 'Brak zdjęć.', 'inpost-vonhalsky' );
		}

		$price = $product->get_price();

		if ( '' === $price || null === $price || (float) $price <= 0 ) {
			$reasons[] = __( 'Brak ceny.', 'inpost-vonhalsky' );
		}

		$missing_dimensions = Rules::missing_dimensions(
			array(
				'width'  => $product->get_width(),
				'height' => $product->get_height(),
				'length' => $product->get_length(),
				'weight' => $product->get_weight(),
			)
		);

		if ( array() !== $missing_dimensions ) {
			$reasons[] = sprintf(
				/* translators: %d: number of missing dimensions */
				_n(
					'Brakuje %d wymiaru — wymiary są zalecane, niektóre kategorie InPost mogą odrzucić ofertę bez nich.',
					'Brakuje %d wymiarów — wymiary są zalecane, niektóre kategorie InPost mogą odrzucić ofertę bez nich.',
					count( $missing_dimensions ),
					'inpost-vonhalsky'
				),
				count( $missing_dimensions )
			);
		}

		if ( '' !== $category ) {
			$unmapped = $this->attributes->unmapped_required( $category, $language );

			if ( array() !== $unmapped ) {
				$reasons[] = sprintf(
					/* translators: %d: number of unmapped required attributes */
					_n(
						'%d wymagany atrybut kategorii nie jest zmapowany.',
						'%d wymaganych atrybutów kategorii nie jest zmapowanych.',
						count( $unmapped ),
						'inpost-vonhalsky'
					),
					count( $unmapped )
				);
			}
		}

		if ( array() !== $blocked ) {
			return $this->verdict( $product_id, $name, self::BLOCKED, array_merge( $blocked, $reasons ), $category, $category_name );
		}

		return $this->verdict(
			$product_id,
			$name,
			array() === $reasons ? self::READY : self::WARNING,
			$reasons,
			$category,
			$category_name
		);
	}

	/**
	 * Judge several products.
	 *
	 * @param int[] $product_ids Product ids.
	 *
	 * @return array{rows:array<int, array<string, mixed>>, ready:int, warning:int, blocked:int, organizations:string[]}
	 */
	public function check_many( array $product_ids ): array {
		$rows  = array();
		$ready = 0;
		$warn  = 0;
		$block = 0;

		foreach ( array_unique( array_map( 'intval', $product_ids ) ) as $product_id ) {
			$row    = $this->check( $product_id );
			$rows[] = $row;

			switch ( $row['verdict'] ) {
				case self::READY:
					++$ready;
					break;
				case self::WARNING:
					++$warn;
					break;
				default:
					++$block;
					break;
			}
		}

		// Blocked first, then warnings: the merchant's attention belongs on what will not work.
		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$weight = array(
					self::BLOCKED => 0,
					self::WARNING => 1,
					self::READY   => 2,
				);

				return ( $weight[ $a['verdict'] ] ?? 3 ) <=> ( $weight[ $b['verdict'] ] ?? 3 );
			}
		);

		return array(
			'rows'          => $rows,
			'ready'         => $ready,
			'warning'       => $warn,
			'blocked'       => $block,
			'organizations' => $this->organizations(),
		);
	}

	/**
	 * The ids that may proceed.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows from check_many().
	 *
	 * @return int[]
	 */
	public function listable( array $rows ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			if ( self::BLOCKED !== ( $row['verdict'] ?? self::BLOCKED ) ) {
				$ids[] = (int) $row['product_id'];
			}
		}

		return $ids;
	}

	/**
	 * The organization every offer in this batch would be created under.
	 *
	 * Magento resolves this per store view and shows the common organization. WordPress has no store views, so
	 * there is exactly one — but the batch screen still states it, because "which marketplace account am I
	 * publishing to?" is a reasonable thing to want confirmed before listing four hundred products.
	 *
	 * @return string[]
	 */
	private function organizations(): array {
		$organization_id = $this->settings->organization_id();

		return '' !== $organization_id ? array( $organization_id ) : array();
	}

	/**
	 * Build a verdict row.
	 *
	 * @param int      $product_id    Product id.
	 * @param string   $name          Product name.
	 * @param string   $verdict       Verdict.
	 * @param string[] $reasons       Reasons.
	 * @param string   $category      InPost category id.
	 * @param string   $category_name InPost category name.
	 *
	 * @return array<string, mixed>
	 */
	private function verdict( int $product_id, string $name, string $verdict, array $reasons, string $category = '', string $category_name = '' ): array {
		return array(
			'product_id'    => $product_id,
			'name'          => $name,
			'verdict'       => $verdict,
			'reasons'       => array_values( $reasons ),
			'category'      => $category,
			'category_name' => $category_name,
		);
	}
}
