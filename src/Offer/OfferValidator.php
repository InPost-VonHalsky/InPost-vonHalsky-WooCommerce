<?php
/**
 * Offer validation (F08).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Offer\Validation\Rules;
use Inpost\VonHalsky\Support\ModelData;

defined( 'ABSPATH' ) || exit;

/**
 * Checks an offer before it is sent, and turns InPost's rejections into readable text.
 *
 * Severity tiers, adopted from the PrestaShop port (Magento has no equivalent and simply refuses):
 *
 *   error    blocks submission — the API would reject it, so there is no point trying
 *   warning  submission proceeds — the offer will publish but is weaker than it could be
 *   info     purely advisory
 *
 * The distinction earns its keep on the bulk screens: a merchant listing four hundred products needs to know
 * which twelve are actually blocked, not receive four hundred equally-weighted complaints.
 *
 * The verdict is derived from the issues by OfferStatus::validation_verdict(), never set independently, so
 * the stored status and the stored issues cannot disagree.
 */
final class OfferValidator {

	public const ERROR   = 'error';
	public const WARNING = 'warning';
	public const INFO    = 'info';

	/**
	 * Shortest description InPost publishes, in characters of plain text.
	 *
	 * Not in the offer contract: InPost accepts the create and then keeps the offer PENDING with the
	 * validation error PRODUCT_DESCRIPTION_NOT_VALID ("Minimalna długość to 100 znaków"), observed on stage.
	 * A warning rather than an error, so a change on InPost's side cannot block valid offers.
	 */
	private const MIN_DESCRIPTION = 100;

	/**
	 * Manual limits from the InPost Manual schema. The local table stores titles in varchar(255), so that
	 * storage limit is deliberately stricter than the API's 500-character maximum.
	 */
	private const MANUAL_TITLE_MIN = 5;
	private const MANUAL_TITLE_MAX = 255;
	private const MANUAL_URL_MIN   = 9;
	private const MANUAL_URL_MAX   = 2048;
	private const MANUAL_MAX_ITEMS = 20;

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings   Settings.
	 * @param AttributeMappingRepository $attributes Attribute mappings.
	 * @param ImageCollector             $images     Image collector.
	 */
	public function __construct(
		private Settings $settings,
		private AttributeMappingRepository $attributes,
		private ImageCollector $images
	) {}

	/**
	 * Validate a loaded offer aggregate.
	 *
	 * @param array<string, mixed> $offer   Aggregate from OfferRepository::load_aggregate().
	 * @param \WC_Product|null     $product The linked product, when available.
	 *
	 * @return array<int, array{severity:string, field:string, code:string, message:string}>
	 */
	public function validate( array $offer, ?\WC_Product $product = null ): array {
		$issues = array();

		$issues = array_merge( $issues, $this->validate_category( $offer ) );
		$issues = array_merge( $issues, $this->validate_product_info( $offer ) );
		$issues = array_merge( $issues, $this->validate_price_and_stock( $offer ) );
		$issues = array_merge( $issues, $this->validate_dimensions( $offer ) );
		$issues = array_merge( $issues, $this->validate_manufacturer( $offer ) );
		$issues = array_merge( $issues, $this->validate_gpsr( $offer ) );
		$gpsr   = is_array( $offer['gpsr'] ?? null ) ? $offer['gpsr'] : array();
		if ( empty( $gpsr['does_not_require_info'] ) ) {
			$issues = array_merge( $issues, $this->validate_manuals( $offer ) );
		}
		$issues = array_merge( $issues, $this->validate_attributes( $offer, $product ) );

		if ( $product instanceof \WC_Product ) {
			$issues = array_merge( $issues, $this->validate_images( $product ) );
		}

		return $issues;
	}

	/**
	 * Whether a set of issues permits submission.
	 *
	 * @param array<int, array<string, mixed>> $issues Issues.
	 */
	public function can_submit( array $issues ): bool {
		foreach ( $issues as $issue ) {
			if ( self::ERROR === ( $issue['severity'] ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Split issues by severity, for display.
	 *
	 * @param array<int, array<string, mixed>> $issues Issues.
	 *
	 * @return array{error:array<int, array<string, mixed>>, warning:array<int, array<string, mixed>>, info:array<int, array<string, mixed>>}
	 */
	public function group( array $issues ): array {
		$grouped = array(
			self::ERROR   => array(),
			self::WARNING => array(),
			self::INFO    => array(),
		);

		foreach ( $issues as $issue ) {
			$severity = (string) ( $issue['severity'] ?? self::INFO );

			if ( isset( $grouped[ $severity ] ) ) {
				$grouped[ $severity ][] = $issue;
			}
		}

		return $grouped;
	}

	/**
	 * Turn an InPost rejection payload into issues.
	 *
	 * The API reports field errors in several shapes, and the merchant needs the field name in words rather
	 * than as `product.dimension.weight`.
	 *
	 * @param mixed $payload Rejection payload.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function from_api_rejection( mixed $payload ): array {
		$issues = array();

		$entries = $this->rejection_entries( $payload );

		foreach ( $entries as $entry ) {
			if ( is_string( $entry ) ) {
				$issues[] = $this->issue( self::ERROR, '', 'api_rejection', $entry );

				continue;
			}

			if ( ! is_array( $entry ) ) {
				continue;
			}

			$field = '';
			foreach ( array( 'field', 'path', 'property', 'name', 'source' ) as $key ) {
				if ( isset( $entry[ $key ] ) && is_scalar( $entry[ $key ] ) ) {
					$field = (string) $entry[ $key ];
					break;
				}
			}

			$message = '';
			// validationMessage/validationCode: the entries of an offer's metadata.validationErrors;
			// reasonMessage: metadata.rejectionReasons (an offer InPost rejected or blocked).
			foreach ( array( 'message', 'validationMessage', 'reasonMessage', 'description', 'detail', 'reason', 'error', 'validationCode' ) as $key ) {
				if ( isset( $entry[ $key ] ) && is_scalar( $entry[ $key ] ) && '' !== trim( (string) $entry[ $key ] ) ) {
					$message = (string) $entry[ $key ];
					break;
				}
			}

			if ( '' === $message && '' === $field ) {
				continue;
			}

			$issues[] = $this->issue(
				self::ERROR,
				$field,
				'api_rejection',
				'' !== $field
					? sprintf( '%s: %s', self::format_field_name( $field ), $message )
					: $message
			);
		}

		return $issues;
	}

	/**
	 * Turn an API field path into something readable.
	 *
	 * @param string $field Field path.
	 */
	public static function format_field_name( string $field ): string {
		$known = array(
			'product.name'             => __( 'Nazwa', 'inpost-vonhalsky' ),
			'product.ean'              => __( 'EAN', 'inpost-vonhalsky' ),
			'product.brand'            => __( 'Marka', 'inpost-vonhalsky' ),
			'product.categoryId'       => __( 'Kategoria InPost', 'inpost-vonhalsky' ),
			'product.description'      => __( 'Opis', 'inpost-vonhalsky' ),
			'product.dimension.weight' => __( 'Waga', 'inpost-vonhalsky' ),
			'product.dimension.width'  => __( 'Szerokość', 'inpost-vonhalsky' ),
			'product.dimension.height' => __( 'Wysokość', 'inpost-vonhalsky' ),
			'product.dimension.length' => __( 'Długość', 'inpost-vonhalsky' ),
			'price.grossPrice.amount'  => __( 'Cena', 'inpost-vonhalsky' ),
			'stock.quantity'           => __( 'Stan magazynowy', 'inpost-vonhalsky' ),
			'gpsr.manufacturer.email'  => __( 'E-mail producenta', 'inpost-vonhalsky' ),
			'gpsr.manufacturer.phone'  => __( 'Telefon producenta', 'inpost-vonhalsky' ),
			'images'                   => __( 'Zdjęcia', 'inpost-vonhalsky' ),
		);

		if ( isset( $known[ $field ] ) ) {
			return $known[ $field ];
		}

		// Fall back to the last path segment, de-camel-cased.
		$segments = explode( '.', $field );
		$last     = (string) end( $segments );
		$spaced   = preg_replace( '/(?<!^)[A-Z]/', ' $0', $last );

		return ucfirst( strtolower( is_string( $spaced ) ? $spaced : $last ) );
	}

	/**
	 * Category checks.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_category( array $offer ): array {
		$category_id = (string) ( $offer['inpost_category_id'] ?? '' );

		if ( '' === $category_id ) {
			// The requirement is explicit: an offer without an InPost category is rejected.
			return array(
				$this->issue(
					self::ERROR,
					'inpost_category_id',
					'category_missing',
					__( 'Brak kategorii InPost. Zmapuj kategorię sklepu albo wybierz kategorię w ofercie.', 'inpost-vonhalsky' )
				),
			);
		}

		return array();
	}

	/**
	 * Product field checks.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_product_info( array $offer ): array {
		$product = is_array( $offer['product'] ?? null ) ? $offer['product'] : array();
		$issues  = array();

		foreach (
			array(
				'name'        => __( 'Nazwa', 'inpost-vonhalsky' ),
				'description' => __( 'Opis', 'inpost-vonhalsky' ),
				'brand'       => __( 'Marka', 'inpost-vonhalsky' ),
			) as $field => $label
		) {
			if ( '' === trim( (string) ( $product[ $field ] ?? '' ) ) ) {
				$issues[] = $this->issue(
					self::ERROR,
					$field,
					$field . '_missing',
					sprintf(
						/* translators: %s: field label */
						__( 'Pole „%s” jest wymagane.', 'inpost-vonhalsky' ),
						$label
					)
				);
			}
		}

		$description = trim( html_entity_decode( wp_strip_all_tags( (string) ( $product['description'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		if ( '' !== $description && mb_strlen( $description ) < self::MIN_DESCRIPTION ) {
			$issues[] = $this->issue(
				self::WARNING,
				'description',
				'description_too_short',
				__( 'Opis jest krótszy niż 100 znaków wymaganych przez InPost — oferta nie zostanie opublikowana, dopóki go nie wydłużysz.', 'inpost-vonhalsky' )
			);
		}

		$ean = trim( (string) ( $product['ean'] ?? '' ) );

		if ( '' === $ean ) {
			$allow_alt = (bool) $this->settings->get( Settings::ALLOW_ALT_IDENTIFICATION, false );
			$has_alt   = Rules::has_alternative_identification(
				(string) ( $product['brand'] ?? '' ),
				(string) ( $product['manufacturer_product_number'] ?? '' )
			);

			if ( $allow_alt && $has_alt ) {
				$issues[] = $this->issue(
					self::WARNING,
					'ean',
					'ean_missing_alt_ok',
					__( 'Brak EAN. Wysyłamy z marką i numerem producenta, ale InPost może ofertę odrzucić.', 'inpost-vonhalsky' )
				);
			} else {
				$issues[] = $this->issue(
					self::ERROR,
					'ean',
					'ean_missing',
					__( 'Publikacja bez EAN nie jest możliwa.', 'inpost-vonhalsky' )
				);
			}
		} elseif ( ! Rules::is_valid_gtin( $ean ) ) {
			$issues[] = $this->issue(
				self::ERROR,
				'ean',
				'ean_invalid',
				__( 'EAN ma nieprawidłową cyfrę kontrolną — sprawdź, czy nie ma literówki.', 'inpost-vonhalsky' )
			);
		}

		if ( '' === trim( (string) ( $product['sku'] ?? '' ) ) ) {
			$issues[] = $this->issue(
				self::WARNING,
				'sku',
				'sku_missing',
				__( 'Brak SKU. Utrudni to powiązanie zamówień z marketplace z produktami w sklepie.', 'inpost-vonhalsky' )
			);
		}

		return $issues;
	}

	/**
	 * Price and stock checks.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_price_and_stock( array $offer ): array {
		$issues = array();

		$price = is_array( $offer['price'] ?? null ) ? $offer['price'] : array();
		$stock = is_array( $offer['stock'] ?? null ) ? $offer['stock'] : array();

		if ( ! Rules::is_valid_price( $price['gross_price_amount'] ?? null ) ) {
			$issues[] = $this->issue(
				self::ERROR,
				'price',
				'price_invalid',
				__( 'Cena musi być większa od zera.', 'inpost-vonhalsky' )
			);
		}

		if ( ! Rules::is_valid_stock( $stock['quantity'] ?? null ) ) {
			$issues[] = $this->issue(
				self::ERROR,
				'stock',
				'stock_invalid',
				__( 'Stan magazynowy jest nieprawidłowy.', 'inpost-vonhalsky' )
			);
		} elseif ( 0 === (int) ( $stock['quantity'] ?? 0 ) ) {
			$issues[] = $this->issue(
				self::WARNING,
				'stock',
				'stock_zero',
				__( 'Stan magazynowy to zero — oferta zostanie oznaczona jako wyprzedana.', 'inpost-vonhalsky' )
			);
		}

		return $issues;
	}

	/**
	 * Dimension checks.
	 *
	 * Only a warning: the API accepts an offer without dimensions or weight, but some InPost categories may
	 * reject it later in catalogue review, and InPost cannot say in advance which ones.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_dimensions( array $offer ): array {
		$product = is_array( $offer['product'] ?? null ) ? $offer['product'] : array();

		$missing = Rules::missing_dimensions(
			array(
				'width'  => $product['dimension_width'] ?? null,
				'height' => $product['dimension_height'] ?? null,
				'length' => $product['dimension_length'] ?? null,
				'weight' => $product['dimension_weight'] ?? null,
			)
		);

		if ( array() === $missing ) {
			return array();
		}

		$labels = array(
			'width'  => __( 'szerokość', 'inpost-vonhalsky' ),
			'height' => __( 'wysokość', 'inpost-vonhalsky' ),
			'length' => __( 'długość', 'inpost-vonhalsky' ),
			'weight' => __( 'waga', 'inpost-vonhalsky' ),
		);

		$names = array_map( static fn( string $k ): string => $labels[ $k ] ?? $k, $missing );

		return array(
			$this->issue(
				self::WARNING,
				'dimensions',
				'dimensions_incomplete',
				sprintf(
					/* translators: %s: comma-separated list of missing dimensions */
					__( 'Brakuje wymiarów: %s. Są zalecane — niektóre kategorie InPost mogą odrzucić ofertę bez nich.', 'inpost-vonhalsky' ),
					implode( ', ', $names )
				)
			),
		);
	}

	/**
	 * Manufacturer data checks.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_manufacturer( array $offer ): array {
		$gpsr = is_array( $offer['gpsr'] ?? null ) ? $offer['gpsr'] : array();

		// A product explicitly exempt from GPSR needs no manufacturer block.
		if ( ! empty( $gpsr['does_not_require_info'] ) ) {
			return array();
		}

		$manufacturer = is_array( $offer['manufacturer'] ?? null ) ? $offer['manufacturer'] : array();
		$issues       = array();

		if ( '' === trim( (string) ( $manufacturer['name'] ?? '' ) ) ) {
			$issues[] = $this->issue(
				self::ERROR,
				'manufacturer_name',
				'manufacturer_name_missing',
				__( 'Nazwa producenta jest wymagana przez GPSR.', 'inpost-vonhalsky' )
			);
		}

		$email = trim( (string) ( $manufacturer['email'] ?? '' ) );
		$phone = trim( (string) ( $manufacturer['phone'] ?? '' ) );

		// GPSR requires a contact channel; either one satisfies it.
		if ( '' === $email && '' === $phone ) {
			$issues[] = $this->issue(
				self::ERROR,
				'manufacturer_contact',
				'manufacturer_contact_missing',
				__( 'GPSR wymaga kontaktu do producenta — podaj e-mail albo telefon.', 'inpost-vonhalsky' )
			);
		}

		if ( '' !== $email && ! Rules::is_valid_email( $email ) ) {
			$issues[] = $this->issue(
				self::ERROR,
				'manufacturer_email',
				'manufacturer_email_invalid',
				__( 'E-mail producenta jest nieprawidłowy.', 'inpost-vonhalsky' )
			);
		}

		if ( '' !== $phone && ! Rules::is_valid_international_phone( $phone ) ) {
			$issues[] = $this->issue(
				self::ERROR,
				'manufacturer_phone',
				'manufacturer_phone_invalid',
				__( 'Telefon producenta musi być w formacie międzynarodowym, np. +48123456789.', 'inpost-vonhalsky' )
			);
		}

		$country = trim( (string) ( $manufacturer['address_country_code'] ?? '' ) );

		if ( '' !== $country && ! Rules::is_valid_country_code( $country ) ) {
			$issues[] = $this->issue(
				self::ERROR,
				'manufacturer_country',
				'manufacturer_country_invalid',
				__( 'Kod kraju producenta musi być dwuliterowy (ISO 3166-1), np. PL.', 'inpost-vonhalsky' )
			);
		}

		foreach (
			array(
				'address_street'      => __( 'ulica', 'inpost-vonhalsky' ),
				'address_city'        => __( 'miasto', 'inpost-vonhalsky' ),
				'address_postal_code' => __( 'kod pocztowy', 'inpost-vonhalsky' ),
			) as $field => $label
		) {
			if ( '' === trim( (string) ( $manufacturer[ $field ] ?? '' ) ) ) {
				$issues[] = $this->issue(
					self::WARNING,
					$field,
					$field . '_missing',
					sprintf(
						/* translators: %s: address field label */
						__( 'Adres producenta jest niepełny — brakuje: %s.', 'inpost-vonhalsky' ),
						$label
					)
				);
			}
		}

		return $issues;
	}

	/**
	 * GPSR checks.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_gpsr( array $offer ): array {
		$gpsr = is_array( $offer['gpsr'] ?? null ) ? $offer['gpsr'] : array();

		if ( ! empty( $gpsr['does_not_require_info'] ) ) {
			return array(
				$this->issue(
					self::INFO,
					'gpsr',
					'gpsr_exempt',
					__( 'Produkt oznaczono jako niewymagający danych GPSR.', 'inpost-vonhalsky' )
				),
			);
		}

		if ( '' === trim( (string) ( $gpsr['safety_information'] ?? '' ) ) ) {
			return array(
				$this->issue(
					self::WARNING,
					'gpsr_safety_information',
					'gpsr_safety_missing',
					__( 'Brak informacji o bezpieczeństwie (GPSR).', 'inpost-vonhalsky' )
				),
			);
		}

		return array();
	}

	/**
	 * Manual/instruction checks.
	 *
	 * The API marks both title and URL as required. A malformed manual therefore blocks sending rather than
	 * being silently dropped from the payload, which would make the saved form disagree with the validation
	 * verdict.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_manuals( array $offer ): array {
		$issues  = array();
		$manuals = array_values( array_filter( (array) ( $offer['manuals'] ?? array() ), 'is_array' ) );
		if ( count( $manuals ) > self::MANUAL_MAX_ITEMS ) {
			$issues[] = $this->issue(
				self::ERROR,
				'manuals',
				'manuals_too_many',
				__( 'Oferta może zawierać maksymalnie 20 instrukcji.', 'inpost-vonhalsky' )
			);
		}

		foreach ( $manuals as $index => $manual ) {
			if ( ! is_array( $manual ) ) {
				continue;
			}

			$title = trim( (string) ( $manual['title'] ?? '' ) );
			$url   = trim( (string) ( $manual['url'] ?? '' ) );
			$field = 'manuals[' . (int) $index . ']';

			// A completely blank repeater row is intentional and is ignored.
			if ( '' === $title && '' === $url ) {
				continue;
			}

			if ( '' === $title ) {
				$issues[] = $this->issue( self::ERROR, $field . '[title]', 'manual_title_missing', __( 'Instrukcja musi mieć tytuł.', 'inpost-vonhalsky' ) );
			} elseif ( mb_strlen( $title ) < self::MANUAL_TITLE_MIN ) {
				$issues[] = $this->issue( self::ERROR, $field . '[title]', 'manual_title_too_short', __( 'Tytuł instrukcji musi mieć co najmniej 5 znaków.', 'inpost-vonhalsky' ) );
			} elseif ( mb_strlen( $title ) > self::MANUAL_TITLE_MAX ) {
				$issues[] = $this->issue( self::ERROR, $field . '[title]', 'manual_title_too_long', __( 'Tytuł instrukcji nie może mieć więcej niż 255 znaków.', 'inpost-vonhalsky' ) );
			}

			if ( '' === $url ) {
				$issues[] = $this->issue( self::ERROR, $field . '[url]', 'manual_url_missing', __( 'Instrukcja musi mieć adres URL.', 'inpost-vonhalsky' ) );
				continue;
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- PHPUnit's framework-free bootstrap has no wp_parse_url().
			$parts  = function_exists( '\wp_parse_url' ) ? \wp_parse_url( $url ) : \parse_url( $url );
			$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
			$host   = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
			$valid  = mb_strlen( $url ) >= self::MANUAL_URL_MIN
				&& mb_strlen( $url ) <= self::MANUAL_URL_MAX
				&& in_array( $scheme, array( 'http', 'https' ), true )
				&& '' !== $host;

			if ( ! $valid ) {
				$issues[] = $this->issue( self::ERROR, $field . '[url]', 'manual_url_invalid', __( 'Adres URL instrukcji musi być adresem HTTP lub HTTPS o długości od 9 do 2048 znaków.', 'inpost-vonhalsky' ) );
			}
		}

		return $issues;
	}

	/**
	 * Attribute checks: every required attribute has a value, and every dictionary value has an option.
	 *
	 * A dictionary value with no option is left out of the payload (GOKINT-1138). For a required attribute
	 * whose values all lack an option that blocks the send; for an optional one it is a warning.
	 *
	 * @param array<string, mixed> $offer   Aggregate.
	 * @param \WC_Product|null     $product Product, whose mapped values count for attributes the offer lacks.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_attributes( array $offer, ?\WC_Product $product ): array {
		$category_id = (string) ( $offer['inpost_category_id'] ?? '' );

		if ( '' === $category_id ) {
			// Already reported by validate_category(); adding a second complaint about attributes we cannot
			// even look up would just be noise.
			return array();
		}

		$language    = $this->settings->api_language();
		$definitions = $this->attributes->for_category( $category_id, $language );

		if ( array() === $definitions ) {
			return array();
		}

		$supplied  = array();
		$unmatched = array();

		// The same rows the payload builder sends: manual values, plus mapped product values for the rest.
		foreach ( $this->attributes->effective_values( (array) ( $offer['attributes'] ?? array() ), $definitions, $product ) as $row ) {
			$id           = (string) ( $row['inpost_attribute_id'] ?? '' );
			$attribute_id = (int) ( $row['attribute_id'] ?? 0 );
			$is_dict      = $attribute_id > 0 && array() !== $this->attributes->options( $attribute_id, $language );

			foreach ( (array) ( $row['values'] ?? array() ) as $value ) {
				$value = trim( (string) $value );

				if ( '' === $value ) {
					continue;
				}

				if ( $is_dict && null === $this->attributes->resolve_option_id( $attribute_id, $value, $language ) ) {
					$unmatched[ $id ][] = $value;
					continue;
				}

				$supplied[ $id ] = true;
			}
		}

		$issues = array();

		foreach ( $definitions as $attribute ) {
			$id = (string) $attribute['inpost_attribute_id'];

			if ( isset( $unmatched[ $id ] ) ) {
				$blocking = (bool) $attribute['required'] && ! isset( $supplied[ $id ] );
				$issues[] = $this->issue(
					$blocking ? self::ERROR : self::WARNING,
					'attribute_' . $id,
					'attribute_value_not_in_dictionary',
					sprintf(
						/* translators: 1: value(s), 2: attribute name */
						__( 'Wartość „%1$s” atrybutu „%2$s” nie ma odpowiednika w słowniku InPost i nie zostanie wysłana. Zmapuj ją na opcję słownika w Mapowaniu atrybutów albo wybierz opcję w formularzu oferty.', 'inpost-vonhalsky' ),
						implode( ', ', array_unique( $unmatched[ $id ] ) ),
						(string) $attribute['name']
					)
				);

				continue;
			}

			if ( ! $attribute['required'] || isset( $supplied[ $id ] ) ) {
				continue;
			}

			// Distinguish "no mapping exists" from "mapping exists but the product has no value" — they need
			// different fixes, and conflating them sends the merchant to the wrong screen.
			$issues[] = $attribute['is_mapped']
				? $this->issue(
					self::ERROR,
					'attribute_' . $id,
					'attribute_value_missing',
					sprintf(
						/* translators: 1: attribute name, 2: mapped shop field */
						__( 'Wymagany atrybut „%1$s” jest zmapowany na „%2$s”, ale produkt nie ma tam wartości.', 'inpost-vonhalsky' ),
						(string) $attribute['name'],
						(string) $attribute['shop_attribute_label']
					)
				)
				: $this->issue(
					self::ERROR,
					'attribute_' . $id,
					'attribute_unmapped',
					sprintf(
						/* translators: %s: attribute name */
						__( 'Wymagany atrybut „%s” nie jest zmapowany na żadne pole produktu.', 'inpost-vonhalsky' ),
						(string) $attribute['name']
					)
				);
		}

		return $issues;
	}

	/**
	 * Image checks.
	 *
	 * @param \WC_Product $product Product.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function validate_images( \WC_Product $product ): array {
		$collected = $this->images->collect( $product );

		$issues = array();

		if ( array() === $collected['images'] ) {
			$issues[] = $this->issue(
				self::ERROR,
				'images',
				'images_missing',
				array() === $collected['problems']
					? __( 'Produkt nie ma żadnego zdjęcia.', 'inpost-vonhalsky' )
					: __( 'Żadnego zdjęcia produktu nie da się wysłać — szczegóły poniżej.', 'inpost-vonhalsky' )
			);
		}

		// Report each distinct reason once rather than once per image: a shop on HTTP would otherwise produce
		// twelve identical errors.
		$seen = array();

		foreach ( $collected['problems'] as $problem ) {
			$reason = (string) $problem['reason'];

			if ( isset( $seen[ $reason ] ) ) {
				continue;
			}

			$seen[ $reason ] = true;

			$issues[] = $this->issue(
				array() === $collected['images'] ? self::ERROR : self::WARNING,
				'images',
				'image_' . $reason,
				ImageCollector::explain( $reason )
			);
		}

		return $issues;
	}

	/**
	 * Pull the list of rejection entries out of whatever the API returned.
	 *
	 * @param mixed $payload Payload.
	 *
	 * @return array<int, mixed>
	 */
	private function rejection_entries( mixed $payload ): array {
		if ( is_string( $payload ) ) {
			$decoded = json_decode( $payload, true );
			$payload = is_array( $decoded ) ? $decoded : array( $payload );
		}

		if ( is_object( $payload ) ) {
			$payload = ModelData::to_array( $payload );
		}

		if ( ! is_array( $payload ) ) {
			return array();
		}

		foreach ( array( 'errors', 'violations', 'details', 'rejectionReasons', 'rejection_reasons', 'data' ) as $key ) {
			if ( isset( $payload[ $key ] ) && is_array( $payload[ $key ] ) ) {
				return array_values( $payload[ $key ] );
			}
		}

		if ( isset( $payload[0] ) ) {
			return array_values( $payload );
		}

		// A single error object.
		return array() !== $payload ? array( $payload ) : array();
	}

	/**
	 * Build an issue.
	 *
	 * @param string $severity Severity.
	 * @param string $field    Field key.
	 * @param string $code     Machine code.
	 * @param string $message  Human message.
	 *
	 * @return array{severity:string, field:string, code:string, message:string}
	 */
	private function issue( string $severity, string $field, string $code, string $message ): array {
		return array(
			'severity' => $severity,
			'field'    => $field,
			'code'     => $code,
			'message'  => $message,
		);
	}
}
