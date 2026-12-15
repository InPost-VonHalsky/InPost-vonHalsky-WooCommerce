<?php
/**
 * Offer edit form (F07).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryLinkRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Offer\ImageCollector;
use Inpost\VonHalsky\Offer\OfferCategoryChangeService;
use Inpost\VonHalsky\Offer\OfferPriceResolver;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferStatus;
use Inpost\VonHalsky\Offer\OfferValidator;
use Inpost\VonHalsky\Offer\TaxRateInfo;
use Inpost\VonHalsky\Support\Hash;
use Inpost\VonHalsky\Support\Security;
use Inpost\VonHalsky\Sync\AttributeNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Edits one offer.
 *
 * The form is the merchant's only place to supply what WooCommerce has nowhere to put: the InPost category, the
 * category's required attributes, GPSR data and post-sale policies. Everything else is shown read-only, sourced
 * from the product, because the product is the source of truth and letting the two diverge here would produce
 * an offer that silently disagrees with the shop.
 *
 * Validation is rendered before the fields rather than after, and split by severity: what blocks publication
 * first, what merely weakens the offer second. An offer that InPost has rejected shows those reasons in the
 * same list, so the merchant does not have to correlate two places.
 */
final class OfferFormScreen {

	/**
	 * Constructor.
	 *
	 * @param Settings                        $settings   Settings.
	 * @param OfferRepository                 $offers     Offer repository.
	 * @param OfferValidator                  $validator  Validator.
	 * @param AttributeMappingRepository      $attributes Attribute definitions.
	 * @param CategoryLinkRepository          $links      Category links.
	 * @param CategoryTreeReader              $reader     Tree reader.
	 * @param ImageCollector                  $images     Image collector.
	 * @param OfferPriceResolver|null         $prices     InPost price; built from the settings when omitted.
	 * @param OfferCategoryChangeService|null $category_change Category change; without it the form only offers mapped categories.
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private OfferValidator $validator,
		private AttributeMappingRepository $attributes,
		private CategoryLinkRepository $links,
		private CategoryTreeReader $reader,
		private ImageCollector $images,
		?OfferPriceResolver $prices = null,
		private ?OfferCategoryChangeService $category_change = null
	) {
		$this->prices = $prices ?? new OfferPriceResolver( $settings );
	}

	/**
	 * InPost price.
	 *
	 * @var OfferPriceResolver
	 */
	private OfferPriceResolver $prices;

	/**
	 * Register.
	 */
	public function register(): void {
		add_filter( 'inpost_vh_admin_pages', array( $this, 'declare_page' ) );
	}

	/**
	 * Declare the page.
	 *
	 * @param array<int, array<string, mixed>> $pages Pages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function declare_page( array $pages ): array {
		$pages[] = array(
			'slug'       => Menu::PAGE_OFFER_EDIT,
			'title'      => __( 'Oferta InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Oferta', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'hidden'     => true,
			'order'      => 11,
		);

		return $pages;
	}

	/**
	 * Render.
	 */
	public function render(): void {
		Security::require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selection of which offer to edit.
		$offer_id = isset( $_GET['offer'] ) ? absint( wp_unslash( $_GET['offer'] ) ) : 0;

		$offer = $offer_id > 0 ? $this->offers->load_aggregate( $offer_id ) : null;

		echo '<div class="wrap inpost-vh-offer-form">';

		if ( null === $offer ) {
			printf(
				'<h1>%s</h1><div class="notice notice-error"><p>%s</p></div><p><a href="%s" class="button">%s</a></p></div>',
				esc_html__( 'Oferta InPost', 'inpost-vonhalsky' ),
				esc_html__( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ),
				esc_url( Menu::url( Menu::PAGE_OFFERS ) ),
				esc_html__( 'Wróć do listy ofert', 'inpost-vonhalsky' )
			);

			return;
		}

		$product = $this->product_for( $offer );

		echo '<h1>' . esc_html__( 'Oferta InPost', 'inpost-vonhalsky' ) . '</h1>';

		printf(
			'<p><a href="%s">&larr; %s</a></p>',
			esc_url( Menu::url( Menu::PAGE_OFFERS ) ),
			esc_html__( 'wróć do listy ofert', 'inpost-vonhalsky' )
		);

		$this->render_header( $offer, $product );
		$this->render_validation( $offer, $product );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="inpost_vh_save_offer">';
		printf( '<input type="hidden" name="offer_id" value="%d">', (int) $offer['entity_id'] );
		Security::nonce_field( 'inpost_vh_save_offer' );

		$this->render_general( $offer );
		$this->render_product_fields( $offer );
		$this->render_attributes( $offer, $product );
		$this->render_policies( $offer );
		$this->render_manuals( $offer );
		$this->render_manufacturer( $offer );
		$this->render_gpsr( $offer );
		$this->render_images( $product );

		echo '<p class="submit">';
		submit_button( __( 'Zapisz', 'inpost-vonhalsky' ), 'primary', 'save', false );

		// Save-and-send is separate rather than an option on Save: sending is an outward-facing action and
		// should never happen because someone pressed the obvious button.
		echo ' ';
		submit_button( __( 'Zapisz i wyślij do InPost', 'inpost-vonhalsky' ), 'secondary', 'save_and_send', false );
		echo '</p>';

		echo '</form>';
		echo '</div>';
	}

	/**
	 * Status header.
	 *
	 * @param array<string, mixed> $offer   Aggregate.
	 * @param \WC_Product|null     $product Product.
	 */
	private function render_header( array $offer, ?\WC_Product $product ): void {
		$status = (string) $offer['status'];

		echo '<div class="card" style="max-width:none;padding:1em 1.5em">';

		printf(
			'<p><span class="inpost-vh-pill inpost-vh-pill--%s">%s</span>',
			esc_attr( OfferStatus::pill( $status ) ),
			esc_html( OfferStatus::label( $status ) )
		);

		if ( ! empty( $offer['is_draft'] ) ) {
			printf(
				' <span class="inpost-vh-pill inpost-vh-pill--pending">%s</span>',
				esc_html__( 'robocza', 'inpost-vonhalsky' )
			);
		}

		$command = (string) ( $offer['command_status'] ?? '' );

		if ( '' !== $command ) {
			printf(
				' <span class="inpost-vh-pill inpost-vh-pill--pending">%s</span>',
				esc_html(
					sprintf(
						/* translators: %s: command status */
						__( 'komenda: %s', 'inpost-vonhalsky' ),
						$command
					)
				)
			);
		}

		echo '</p>';

		$inpost_offer_id = trim( (string) ( $offer['inpost_offer_id'] ?? '' ) );

		if ( '' !== $inpost_offer_id ) {
			echo '<p class="description">' . esc_html__( 'ID oferty w InPost:', 'inpost-vonhalsky' )
				. ' <code>' . esc_html( $inpost_offer_id ) . '</code></p>';
		}

		if ( null !== $product ) {
			printf(
				'<p>%s <a href="%s">%s</a></p>',
				esc_html__( 'Produkt:', 'inpost-vonhalsky' ),
				// A variation has no edit screen of its own; its parent's lists it.
				esc_url( (string) get_edit_post_link( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id() ) ),
				esc_html( $product->get_name() )
			);
		} else {
			echo '<div class="notice notice-error inline"><p>'
				. esc_html__( 'Powiązany produkt nie istnieje. Oferta nie może zostać wysłana, dopóki nie zostanie powiązana z istniejącym produktem.', 'inpost-vonhalsky' )
				. '</p></div>';
		}

		echo '</div>';
	}

	/**
	 * Validation and rejection reasons.
	 *
	 * @param array<string, mixed> $offer   Aggregate.
	 * @param \WC_Product|null     $product Product.
	 */
	private function render_validation( array $offer, ?\WC_Product $product ): void {
		$issues = $this->validator->validate( $offer, $product );

		// InPost's own rejections are merged in, so the merchant reads one list rather than correlating our
		// findings with the API's.
		$rejections = is_array( $offer['inpost_rejection_reasons'] ?? null )
			? $offer['inpost_rejection_reasons']
			: array();

		foreach ( $rejections as $rejection ) {
			if ( is_array( $rejection ) && isset( $rejection['message'] ) ) {
				$issues[] = array(
					'severity' => OfferValidator::ERROR,
					'field'    => (string) ( $rejection['field'] ?? '' ),
					'code'     => 'api_rejection',
					'message'  => sprintf(
						/* translators: %s: message returned by InPost */
						__( 'InPost: %s', 'inpost-vonhalsky' ),
						(string) $rejection['message']
					),
				);
			}
		}

		$grouped = $this->validator->group( $issues );

		foreach (
			array(
				OfferValidator::ERROR   => array( 'notice-error', __( 'Blokuje wysyłkę', 'inpost-vonhalsky' ) ),
				OfferValidator::WARNING => array( 'notice-warning', __( 'Ostrzeżenia', 'inpost-vonhalsky' ) ),
			) as $severity => $spec
		) {
			if ( array() === $grouped[ $severity ] ) {
				continue;
			}

			printf( '<div class="notice %s"><p><strong>%s</strong></p><ul style="margin:0 0 .5em 1.5em;list-style:disc">', esc_attr( $spec[0] ), esc_html( $spec[1] ) );

			foreach ( $grouped[ $severity ] as $issue ) {
				echo '<li>' . esc_html( (string) $issue['message'] ) . '</li>';
			}

			echo '</ul></div>';
		}

		if ( array() === $grouped[ OfferValidator::ERROR ] && array() === $grouped[ OfferValidator::WARNING ] ) {
			echo '<div class="notice notice-success"><p>'
				. esc_html__( 'Oferta przechodzi walidację wstępną.', 'inpost-vonhalsky' )
				. '</p></div>';
		}
	}

	/**
	 * Category and draft state.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function render_general( array $offer ): void {
		$this->open_section( __( 'Ustawienia oferty', 'inpost-vonhalsky' ) );

		$current    = (string) ( $offer['inpost_category_id'] ?? '' );
		$product_id = (int) ( $offer['product_id'] ?? 0 );

		// Offer only the categories reachable from the product's own shop categories, plus whatever is already
		// set. A free choice over the whole catalogue would let the merchant pick a category their mapping does
		// not support, which then fails at send time for a reason the form did not warn about.
		$candidates = $product_id > 0
			? $this->links->resolve_for_product( $product_id, $this->settings->api_language() )
			: array();

		echo '<tr><th scope="row"><label for="inpost-vh-category">'
			. esc_html__( 'Kategoria InPost', 'inpost-vonhalsky' ) . '</label></th><td>';

		if ( array() === $candidates && '' === $current ) {
			printf(
				'<p><em>%s</em></p><p><a href="%s" class="button">%s</a></p>',
				esc_html__( 'Produkt nie ma zmapowanej kategorii InPost.', 'inpost-vonhalsky' ),
				esc_url( Menu::url( Menu::PAGE_CATEGORY_MAPPING ) ),
				esc_html__( 'Zmapuj kategorie', 'inpost-vonhalsky' )
			);
		} else {
			echo '<select name="inpost_category_id" id="inpost-vh-category">';

			$seen = array();

			foreach ( $candidates as $candidate ) {
				$id = (string) $candidate['inpost_category_id'];

				$seen[ $id ] = true;

				printf(
					'<option value="%s" %s>%s</option>',
					esc_attr( $id ),
					selected( $id, $current, false ),
					esc_html(
						sprintf(
							/* translators: 1: InPost category name, 2: shop category name */
							__( '%1$s (przez „%2$s”)', 'inpost-vonhalsky' ),
							(string) $candidate['name'],
							(string) $candidate['term_name']
						)
					)
				);
			}

			// A category set earlier whose mapping has since been removed must stay selected, or saving the form
			// would silently move the offer to a different category.
			if ( '' !== $current && ! isset( $seen[ $current ] ) ) {
				$category = $this->reader->find_by_inpost_id( $current, $this->settings->api_language() );

				printf(
					'<option value="%s" selected>%s</option>',
					esc_attr( $current ),
					esc_html(
						null !== $category
							? sprintf(
								/* translators: %s: category name */
								__( '%s — mapowanie usunięte', 'inpost-vonhalsky' ),
								(string) $category['name']
							)
							: $current
					)
				);
			}

			echo '</select>';
			echo '<p class="description">'
				. esc_html__( 'Dostępne są kategorie wynikające z mapowania kategorii sklepu tego produktu.', 'inpost-vonhalsky' )
				. '</p>';
		}

		$this->render_category_change( $offer );

		echo '</td></tr>';

		$this->render_hint_picker( $offer );

		$this->checkbox_row(
			'is_draft',
			__( 'Wersja robocza', 'inpost-vonhalsky' ),
			! empty( $offer['is_draft'] ),
			__( 'Nie wysyłaj tej oferty automatycznie', 'inpost-vonhalsky' ),
			__( 'Synchronizacja pomija oferty robocze. „Zapisz i wyślij do InPost” oraz akcja „Wyślij” na liście ofert zdejmują to oznaczenie i wysyłają ofertę, jeśli walidacja na to pozwala.', 'inpost-vonhalsky' )
		);

		$this->text_row( 'shipping_time', __( 'Czas wysyłki (dni)', 'inpost-vonhalsky' ), (string) ( $offer['shipping_time'] ?? '' ), 'number' );

		$this->close_section();
	}

	/**
	 * Product fields.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function render_product_fields( array $offer ): void {
		$stored = is_array( $offer['product'] ?? null ) ? $offer['product'] : array();

		$this->open_section(
			__( 'Dane produktu', 'inpost-vonhalsky' ),
			__( 'Wartości pobrane z produktu WooCommerce. Zmiany tutaj dotyczą wyłącznie oferty i zostaną nadpisane przy kolejnym odświeżeniu z produktu.', 'inpost-vonhalsky' )
		);

		$this->text_row( 'name', __( 'Nazwa', 'inpost-vonhalsky' ), (string) ( $stored['name'] ?? '' ) );
		$this->text_row( 'brand', __( 'Marka', 'inpost-vonhalsky' ), (string) ( $stored['brand'] ?? '' ) );
		$this->text_row( 'model', __( 'Model', 'inpost-vonhalsky' ), (string) ( $stored['model'] ?? '' ) );
		$this->text_row( 'super_model', __( 'Super model', 'inpost-vonhalsky' ), (string) ( $stored['super_model'] ?? '' ) );
		$this->text_row( 'sku', __( 'SKU', 'inpost-vonhalsky' ), (string) ( $stored['sku'] ?? '' ) );

		$this->text_row(
			'ean',
			__( 'EAN', 'inpost-vonhalsky' ),
			(string) ( $stored['ean'] ?? '' ),
			'text',
			__( 'Publikacja bez poprawnego EAN nie jest możliwa. Sprawdzana jest cyfra kontrolna.', 'inpost-vonhalsky' )
		);

		$this->text_row(
			'manufacturer_product_number',
			__( 'Numer producenta', 'inpost-vonhalsky' ),
			(string) ( $stored['manufacturer_product_number'] ?? '' )
		);

		$this->textarea_row( 'description', __( 'Opis', 'inpost-vonhalsky' ), (string) ( $stored['description'] ?? '' ) );

		// Dimensions are stored in API units, so the labels say so — otherwise a merchant types centimetres.
		echo '<tr><th scope="row">' . esc_html__( 'Wymiary', 'inpost-vonhalsky' ) . '</th><td>';

		echo '<div class="inpost-vh-dimensions">';
		foreach (
			array(
				'dimension_width'  => __( 'szerokość (mm)', 'inpost-vonhalsky' ),
				'dimension_height' => __( 'wysokość (mm)', 'inpost-vonhalsky' ),
				'dimension_length' => __( 'długość (mm)', 'inpost-vonhalsky' ),
				'dimension_weight' => __( 'waga (g)', 'inpost-vonhalsky' ),
			) as $field => $label
		) {
			printf(
				'<label class="inpost-vh-dimensions__field"><span class="inpost-vh-dimensions__label">%s</span><input type="number" min="0" step="1" name="%s" value="%s" class="small-text inpost-vh-dimensions__input"></label>',
				esc_html( $label ),
				esc_attr( $field ),
				esc_attr( (string) ( $stored[ $field ] ?? '' ) )
			);
		}
		echo '</div>';

		echo '<p class="description">'
			. esc_html__( 'Opcjonalne, ale zalecane — niektóre kategorie InPost mogą odrzucić ofertę bez nich. Milimetry i gramy — przeliczone z jednostek sklepu.', 'inpost-vonhalsky' )
			. '</p>';
		echo '</td></tr>';

		// Stock is read-only on purpose: it is kept in step with the product automatically, and an editable copy
		// here would be overwritten without warning. The price is automatic too, unless the merchant sets a
		// manual one (GOKINT-1139).
		$price = is_array( $offer['price'] ?? null ) ? $offer['price'] : array();
		$stock = is_array( $offer['stock'] ?? null ) ? $offer['stock'] : array();

		$this->render_price( $offer, $price );

		$tax_rate = TaxRateInfo::normalize( (string) ( $price['tax_rate_info'] ?? '' ) );

		printf(
			'<tr><th scope="row">%s</th><td>%s<p class="description">%s</p></td></tr>',
			esc_html__( 'Stawka VAT', 'inpost-vonhalsky' ),
			esc_html( '' !== $tax_rate ? $tax_rate : TaxRateInfo::fallback( $this->settings ) ),
			esc_html__( 'Ustalana z klasy podatkowej produktu albo z domyślnej stawki w Ustawieniach.', 'inpost-vonhalsky' )
		);

		printf(
			'<tr><th scope="row">%s</th><td>%s<p class="description">%s</p></td></tr>',
			esc_html__( 'Stan magazynowy', 'inpost-vonhalsky' ),
			esc_html( (string) ( $stock['quantity'] ?? '—' ) ),
			esc_html__( 'Pobierany z produktu i aktualizowany automatycznie.', 'inpost-vonhalsky' )
		);

		$this->close_section();
	}

	/**
	 * Category-dependent attributes.
	 *
	 * An attribute the offer holds no value for shows the product's mapped value: it is what the validator
	 * checks and the payload sends (AttributeMappingRepository::effective_values()), and a draft stores its
	 * values only once, at creation, so a mapping or product value added later would otherwise show as empty.
	 *
	 * @param array<string, mixed> $offer   Aggregate.
	 * @param \WC_Product|null     $product Product.
	 */
	private function render_attributes( array $offer, ?\WC_Product $product ): void {
		$category_id = (string) ( $offer['inpost_category_id'] ?? '' );

		if ( '' === $category_id ) {
			return;
		}

		$definitions = $this->attributes->for_category( $category_id, $this->settings->api_language() );

		if ( array() === $definitions ) {
			return;
		}

		$stored = array();

		foreach ( (array) ( $offer['attributes'] ?? array() ) as $row ) {
			// A value copied from the product follows the product (GOKINT-1138): show the product's current one.
			if ( AttributeMappingRepository::SOURCE_PRODUCT === ( $row['value_source'] ?? '' ) && null !== $product ) {
				continue;
			}

			$values = array_filter( (array) ( $row['values'] ?? array() ), static fn( $v ): bool => '' !== trim( (string) $v ) );

			if ( array() !== $values ) {
				$stored[ (string) ( $row['inpost_attribute_id'] ?? '' ) ] = array_values( $values );
			}
		}

		$from_product = array();

		if ( null !== $product ) {
			foreach ( $this->attributes->mapped_values( $definitions, $product ) as $row ) {
				$from_product[ $row['inpost_attribute_id'] ] = $row['values'];
			}
		}

		$this->open_section(
			__( 'Atrybuty kategorii', 'inpost-vonhalsky' ),
			__( 'Wypełnione automatycznie z mapowania atrybutów. Uzupełnij pozostałe — atrybuty wymagane blokują publikację.', 'inpost-vonhalsky' )
		);

		foreach ( $definitions as $definition ) {
			$uuid    = (string) $definition['inpost_attribute_id'];
			$values  = $stored[ $uuid ] ?? $from_product[ $uuid ] ?? array();
			$unknown = array();
			$name    = 'attributes[' . $uuid . ']';
			$id      = Hash::dom_id( 'inpost-vh-attr-', $uuid );

			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">'
				. esc_html( (string) $definition['name'] );

			if ( $definition['required'] ) {
				echo ' <span style="color:#d63638">*</span>';
			}

			echo '</label></th><td>';

			if ( $definition['has_dictionary'] ) {
				$multiple = AttributeNormalizer::is_multi( strtoupper( (string) $definition['expected_value'] ) );

				printf(
					'<select name="%s%s" id="%s" %s>',
					esc_attr( $name ),
					$multiple ? '[]' : '',
					esc_attr( $id ),
					$multiple ? 'multiple size="5"' : ''
				);

				if ( ! $multiple ) {
					printf( '<option value="">%s</option>', esc_html__( '— nie wybrano —', 'inpost-vonhalsky' ) );
				}

				// The same lookup as the send path (resolve_option_id()): the merchant's value mapping, then the
				// label ignoring case and spaces, then the option id.
				$language = $this->settings->api_language();
				$wanted   = array();
				$unknown  = array();

				foreach ( $values as $candidate ) {
					$option_id = $this->attributes->resolve_option_id( (int) $definition['attribute_id'], (string) $candidate, $language );

					if ( null === $option_id ) {
						$unknown[] = (string) $candidate;
					} else {
						$wanted[] = $option_id;
					}
				}

				foreach ( (array) $definition['dictionary'] as $option ) {
					$value  = (string) $option['value'];
					$chosen = in_array( (string) $option['option_id'], $wanted, true );

					printf(
						'<option value="%s" %s>%s</option>',
						esc_attr( $value ),
						selected( $chosen, true, false ),
						esc_html( $value )
					);
				}

				echo '</select>';

				if ( array() !== $unknown ) {
					printf(
						'<p class="description" style="color:#d63638">%s</p>',
						esc_html(
							sprintf(
								/* translators: %s: value(s) of the offer or product that match no dictionary option */
								__( 'Wartość „%s” nie występuje w słowniku InPost dla tego atrybutu i nie zostanie wysłana. Wybierz opcję z listy albo zmapuj tę wartość w Mapowaniu atrybutów.', 'inpost-vonhalsky' ),
								implode( ', ', $unknown )
							)
						)
					);
				}
			} else {
				// One field per value, so saving the form keeps every value of a multi-valued attribute.
				$fields = count( $values ) > 1 ? array_values( $values ) : array( (string) ( $values[0] ?? '' ) );

				foreach ( $fields as $index => $value ) {
					printf(
						'%s<input type="text" name="%s" id="%s" value="%s" class="regular-text">',
						0 === $index ? '' : '<br>',
						esc_attr( count( $fields ) > 1 ? $name . '[]' : $name ),
						esc_attr( 0 === $index ? $id : $id . '-' . $index ),
						esc_attr( (string) $value )
					);
				}
			}

			if ( '' !== (string) $definition['description'] ) {
				echo '<p class="description">' . esc_html( (string) $definition['description'] ) . '</p>';
			}

			// A product value the dictionary does not know is neither shown nor saved; the warning above covers it.
			if ( ! isset( $stored[ $uuid ] ) && array() !== $values && count( $unknown ) < count( $values ) ) {
				printf(
					'<p class="description">%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: mapped shop field, e.g. "Zapach (pa_zapach)" */
							__( 'Wartość pobrana z produktu (%s) i aktualizowana po jego zmianie. Zmień ją tutaj, aby ustawić wartość na stałe.', 'inpost-vonhalsky' ),
							(string) $definition['shop_attribute_label']
						)
					)
				);
			}

			if ( ! $definition['is_mapped'] ) {
				printf(
					'<p class="description">%s <a href="%s">%s</a></p>',
					esc_html__( 'Ten atrybut nie jest zmapowany na żadne pole produktu.', 'inpost-vonhalsky' ),
					esc_url( Menu::url( Menu::PAGE_ATTRIBUTE_MAPPING, array( 'category' => $category_id ) ) ),
					esc_html__( 'Zmapuj', 'inpost-vonhalsky' )
				);
			}

			echo '</td></tr>';
		}

		$this->close_section();
	}

	/**
	 * Post-sale policies.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function render_policies( array $offer ): void {
		$this->open_section( __( 'Polityki posprzedażowe', 'inpost-vonhalsky' ) );

		$this->textarea_row( 'post_sale_return_policy', __( 'Zwroty', 'inpost-vonhalsky' ), (string) ( $offer['post_sale_return_policy'] ?? '' ) );
		$this->textarea_row( 'post_sale_complaint_policy', __( 'Reklamacje', 'inpost-vonhalsky' ), (string) ( $offer['post_sale_complaint_policy'] ?? '' ) );

		$this->close_section();
	}

	/**
	 * Manuals/instructions.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function render_manuals( array $offer ): void {
		$manuals = array_values( array_filter( (array) ( $offer['manuals'] ?? array() ), 'is_array' ) );

		if ( array() === $manuals ) {
			$manuals[] = array();
		}

		$this->open_section(
			__( 'Instrukcje / Manuals', 'inpost-vonhalsky' ),
			__( 'Dodaj maksymalnie 20 instrukcji. Tytuł ma od 5 do 500 znaków (lokalnie zapisywany jest do 255), a adres musi mieć od 9 do 2048 znaków i zaczynać się od http:// lub https://.', 'inpost-vonhalsky' )
		);

		printf(
			'<tr><th scope="row">%s</th><td><div class="inpost-vh-manuals" data-max-items="20">',
			esc_html__( 'Instrukcje', 'inpost-vonhalsky' )
		);
		foreach ( $manuals as $index => $manual ) {
			$this->render_manual_row( (int) $index, $manual );
		}

		echo '</div>';
		echo '<p><button type="button" class="button" data-inpost-vh-manual-add>' . esc_html__( 'Dodaj instrukcję', 'inpost-vonhalsky' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Puste wiersze są pomijane. Kolejność wierszy zostanie zachowana.', 'inpost-vonhalsky' ) . '</p>';
		echo '</td></tr>';
		$this->close_section();
	}

	/**
	 * Render one manual row.
	 *
	 * @param int                  $index  Row index.
	 * @param array<string, mixed> $manual Manual data.
	 */
	private function render_manual_row( int $index, array $manual ): void {
		$title = (string) ( $manual['title'] ?? '' );
		$url   = (string) ( $manual['url'] ?? '' );

		printf(
			'<div class="inpost-vh-manual-row"><label>%s <input type="text" name="manuals[%d][title]" value="%s" maxlength="255" class="regular-text"></label> <label>%s <input type="url" name="manuals[%d][url]" value="%s" maxlength="2048" class="regular-text"></label> <button type="button" class="button-link-delete" data-inpost-vh-manual-remove>%s</button></div>',
			esc_html__( 'Tytuł:', 'inpost-vonhalsky' ),
			esc_attr( (string) $index ),
			esc_attr( $title ),
			esc_html__( 'URL:', 'inpost-vonhalsky' ),
			esc_attr( (string) $index ),
			esc_attr( $url ),
			esc_html__( 'Usuń', 'inpost-vonhalsky' )
		);
	}

	/**
	 * Manufacturer.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function render_manufacturer( array $offer ): void {
		$m = is_array( $offer['manufacturer'] ?? null ) ? $offer['manufacturer'] : array();

		$this->open_section( __( 'Producent', 'inpost-vonhalsky' ) );

		foreach (
			array(
				'name'                     => __( 'Nazwa', 'inpost-vonhalsky' ),
				'address_street'           => __( 'Ulica', 'inpost-vonhalsky' ),
				'address_building_number'  => __( 'Numer budynku', 'inpost-vonhalsky' ),
				'address_apartment_number' => __( 'Numer lokalu', 'inpost-vonhalsky' ),
				'address_postal_code'      => __( 'Kod pocztowy', 'inpost-vonhalsky' ),
				'address_city'             => __( 'Miasto', 'inpost-vonhalsky' ),
				'address_country_code'     => __( 'Kod kraju', 'inpost-vonhalsky' ),
				'email'                    => __( 'E-mail', 'inpost-vonhalsky' ),
				'phone'                    => __( 'Telefon', 'inpost-vonhalsky' ),
				'website'                  => __( 'Strona', 'inpost-vonhalsky' ),
			) as $field => $label
		) {
			$hint = match ( $field ) {
				'phone'                => __( 'Format międzynarodowy, np. +48123456789.', 'inpost-vonhalsky' ),
				'address_country_code' => __( 'Dwuliterowy kod ISO, np. PL.', 'inpost-vonhalsky' ),
				default                => '',
			};

			$this->text_row( 'manufacturer[' . $field . ']', $label, (string) ( $m[ $field ] ?? '' ), 'text', $hint );
		}

		$this->close_section();
	}

	/**
	 * GPSR.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function render_gpsr( array $offer ): void {
		$g = is_array( $offer['gpsr'] ?? null ) ? $offer['gpsr'] : array();

		$this->open_section(
			__( 'GPSR', 'inpost-vonhalsky' ),
			__( 'Wymagane przez rozporządzenie o bezpieczeństwie produktów, o ile produkt nie jest z niego wyłączony.', 'inpost-vonhalsky' )
		);

		$this->checkbox_row(
			'gpsr[does_not_require_info]',
			__( 'Wyłączony z GPSR', 'inpost-vonhalsky' ),
			! empty( $g['does_not_require_info'] ),
			__( 'Produkt nie wymaga danych GPSR', 'inpost-vonhalsky' ),
			__( 'Dotyczy produktów wprowadzonych do obrotu przed 13.12.2024. Zaznaczenie pomija walidację danych producenta.', 'inpost-vonhalsky' )
		);

		$this->checkbox_row(
			'gpsr[ce_marking]',
			__( 'Oznaczenie CE', 'inpost-vonhalsky' ),
			! empty( $g['ce_marking'] ),
			__( 'Produkt posiada oznaczenie CE', 'inpost-vonhalsky' )
		);

		$this->text_row( 'gpsr[batch_number]', __( 'Numer partii', 'inpost-vonhalsky' ), (string) ( $g['batch_number'] ?? '' ) );
		$this->textarea_row( 'gpsr[safety_information]', __( 'Informacje o bezpieczeństwie', 'inpost-vonhalsky' ), (string) ( $g['safety_information'] ?? '' ) );

		$this->close_section();
	}

	/**
	 * Image preview, marking which URLs InPost will accept.
	 *
	 * @param \WC_Product|null $product Product.
	 */
	private function render_images( ?\WC_Product $product ): void {
		if ( null === $product ) {
			return;
		}

		$collected = $this->images->collect( $product );

		$this->open_section(
			__( 'Zdjęcia', 'inpost-vonhalsky' ),
			__( 'Pobierane z galerii produktu. InPost sam ściąga pliki, więc adresy muszą działać po HTTPS i być dostępne z internetu.', 'inpost-vonhalsky' )
		);

		echo '<tr><th scope="row">' . esc_html__( 'Do wysłania', 'inpost-vonhalsky' ) . '</th><td>';

		if ( array() === $collected['images'] ) {
			echo '<p><em>' . esc_html__( 'Brak zdjęć, które można wysłać.', 'inpost-vonhalsky' ) . '</em></p>';
		} else {
			echo '<ul style="margin:0">';
			foreach ( $collected['images'] as $image ) {
				printf(
					'<li class="inpost-vh-image-ok">%s</li>',
					esc_html( (string) $image['fileName'] )
				);
			}
			echo '</ul>';
		}

		if ( array() !== $collected['problems'] ) {
			echo '<ul style="margin:.5em 0 0">';

			$seen = array();

			foreach ( $collected['problems'] as $problem ) {
				$reason = (string) $problem['reason'];

				if ( isset( $seen[ $reason ] ) ) {
					continue;
				}

				$seen[ $reason ] = true;

				printf(
					'<li class="inpost-vh-image-bad">%s</li>',
					esc_html( ImageCollector::explain( $reason ) )
				);
			}

			echo '</ul>';
		}

		echo '</td></tr>';

		$this->close_section();
	}

	/**
	 * "Change category…": search every active leaf, preview the effect on the attributes, and keep the choice
	 * in hidden fields until the form is saved (GOKINT-1136). The script is assets/admin/js/offer-category.js.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function render_category_change( array $offer ): void {
		if ( null === $this->category_change ) {
			return;
		}

		$reason = $this->category_change->block_reason( $offer );

		if ( null !== $reason ) {
			printf(
				'<p><button type="button" class="button" disabled>%s</button></p><p class="description">%s</p>',
				esc_html__( 'Zmień kategorię…', 'inpost-vonhalsky' ),
				esc_html( $reason )
			);

			return;
		}

		printf(
			'<p><button type="button" class="button" id="inpost-vh-category-change-open" aria-expanded="false" aria-controls="inpost-vh-category-change">%s</button></p>',
			esc_html__( 'Zmień kategorię…', 'inpost-vonhalsky' )
		);

		echo '<div id="inpost-vh-category-change" class="inpost-vh-category-change" hidden>';
		printf(
			'<p><label for="inpost-vh-category-search">%s</label><br><input type="search" id="inpost-vh-category-search" class="regular-text" autocomplete="off" placeholder="%s"></p>',
			esc_html__( 'Szukaj wśród wszystkich kategorii końcowych InPost', 'inpost-vonhalsky' ),
			esc_attr__( 'np. koszulki', 'inpost-vonhalsky' )
		);
		echo '<p class="description" id="inpost-vh-category-search-message" aria-live="polite"></p>';
		echo '<ul id="inpost-vh-category-results" class="inpost-vh-category-results"></ul>';
		echo '<div id="inpost-vh-category-preview" aria-live="polite"></div>';
		printf(
			'<p id="inpost-vh-category-options" hidden><label><input type="checkbox" name="category_change[siblings]" value="1"> <span id="inpost-vh-category-siblings-label">%s</span></label><br><label><input type="checkbox" name="category_change[relink]" value="1"> %s</label></p>',
			esc_html__( 'Zastosuj też do pozostałych wariantów tego produktu', 'inpost-vonhalsky' ),
			esc_html__( 'Powiąż kategorię sklepu produktu z nową kategorią InPost (dotyczy też innych i przyszłych ofert z tej kategorii sklepu)', 'inpost-vonhalsky' )
		);
		echo '<input type="hidden" name="category_change[target]" id="inpost-vh-category-target" value="">';
		echo '</div>';
	}

	/**
	 * "Fill from the InPost catalogue" (GOKINT-1144): search by EAN or name, pick a product, fill the empty
	 * fields (or all of them with "overwrite"). The script is assets/admin/js/offer-hint.js.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function render_hint_picker( array $offer ): void {
		$product = is_array( $offer['product'] ?? null ) ? $offer['product'] : array();
		$ean     = trim( (string) ( $product['ean'] ?? '' ) );
		$query   = '' !== $ean ? $ean : trim( (string) ( $product['name'] ?? '' ) );

		echo '<tr><th scope="row">' . esc_html__( 'Katalog InPost', 'inpost-vonhalsky' ) . '</th><td>';
		printf(
			'<p><button type="button" class="button" id="inpost-vh-hint-open" aria-expanded="false" aria-controls="inpost-vh-hint">%s</button></p>',
			esc_html__( 'Uzupełnij z katalogu InPost', 'inpost-vonhalsky' )
		);
		echo '<div id="inpost-vh-hint" class="inpost-vh-category-change" hidden>';
		printf(
			'<p><select id="inpost-vh-hint-type" aria-label="%1$s"><option value="ean" %2$s>EAN</option><option value="name" %3$s>%4$s</option></select> <input type="search" id="inpost-vh-hint-query" class="regular-text" value="%5$s" aria-label="%6$s"> <button type="button" class="button" id="inpost-vh-hint-search">%7$s</button></p>',
			esc_attr__( 'Szukaj po', 'inpost-vonhalsky' ),
			selected( '' !== $ean, true, false ),
			selected( '' === $ean, true, false ),
			esc_html__( 'Nazwa', 'inpost-vonhalsky' ),
			esc_attr( $query ),
			esc_attr__( 'EAN albo nazwa produktu', 'inpost-vonhalsky' ),
			esc_html__( 'Szukaj', 'inpost-vonhalsky' )
		);
		echo '<p class="description" id="inpost-vh-hint-message" aria-live="polite"></p>';
		echo '<ul id="inpost-vh-hint-results" class="inpost-vh-category-results"></ul>';
		printf(
			'<p id="inpost-vh-hint-actions" hidden><label><input type="checkbox" id="inpost-vh-hint-overwrite" value="1"> %1$s</label><br><button type="button" class="button button-primary" id="inpost-vh-hint-apply">%2$s</button></p>',
			esc_html__( 'Nadpisz istniejące wartości (także kategorię, atrybuty i pola ustawione ręcznie)', 'inpost-vonhalsky' ),
			esc_html__( 'Uzupełnij ofertę', 'inpost-vonhalsky' )
		);
		echo '<p class="description">' . esc_html__( 'Bez „Nadpisz” uzupełniane są tylko puste pola: marka, model, numer producenta, wymiary i atrybuty, których oferta nie ma ani z produktu, ani ustawionych ręcznie. Niezapisane zmiany w formularzu zostaną utracone — zapisz ofertę przed uzupełnieniem.', 'inpost-vonhalsky' ) . '</p>';
		echo '</div></td></tr>';
	}

	/**
	 * The InPost price: automatic (shop price and the price settings) or manual.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 * @param array<string, mixed> $price Stored price satellite.
	 */
	private function render_price( array $offer, array $price ): void {
		$currency = (string) ( $price['gross_price_currency'] ?? get_woocommerce_currency() );
		$money    = static fn( mixed $amount ): string => is_numeric( $amount )
			? wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => $currency ) ) )
			: '—';
		$manual   = OfferPriceResolver::is_manual( $price );
		$product  = wc_get_product( (int) ( $offer['product_id'] ?? 0 ) );
		$auto     = $product instanceof \WC_Product ? $this->prices->resolve( $product ) : null;

		echo '<tr><th scope="row">' . esc_html__( 'Cena InPost', 'inpost-vonhalsky' ) . '</th><td>';

		echo '<fieldset class="inpost-vh-price-mode">';
		printf(
			'<label><input type="radio" name="price_mode" value="%s" %s> %s</label><br>',
			esc_attr( OfferPriceResolver::MODE_AUTO ),
			checked( $manual, false, false ),
			esc_html(
				sprintf(
					/* translators: %s: automatic InPost price */
					__( 'Automatyczna: %s', 'inpost-vonhalsky' ),
					null !== $auto ? $money( $auto['amount'] ) : '—'
				)
			)
		);
		printf(
			'<label><input type="radio" name="price_mode" value="%1$s" %2$s> %3$s</label> <input type="text" inputmode="decimal" name="manual_price" value="%4$s" class="small-text" aria-label="%5$s"> %6$s',
			esc_attr( OfferPriceResolver::MODE_MANUAL ),
			checked( $manual, true, false ),
			esc_html__( 'Ręczna (brutto):', 'inpost-vonhalsky' ),
			esc_attr( is_numeric( $price['manual_price'] ?? null ) ? wc_format_localized_price( OfferPriceResolver::money( (float) $price['manual_price'] ) ) : '' ),
			esc_attr__( 'Cena ręczna brutto', 'inpost-vonhalsky' ),
			esc_html( $currency )
		);
		echo '</fieldset>';

		$lines = array(
			sprintf(
				/* translators: %s: price stored for InPost */
				__( 'Aktualna cena oferty: %s', 'inpost-vonhalsky' ),
				$money( $price['gross_price_amount'] ?? null )
			),
		);

		if ( null !== $auto ) {
			$lines[] = sprintf(
				/* translators: %s: shop price */
				__( 'Cena w sklepie: %s', 'inpost-vonhalsky' ),
				$money( $auto['shop'] )
			);
		}

		$lines[] = $manual
			? __( 'Cena ręczna jest wysyłana bez zmian: nie zmieniają jej zmiany ceny w sklepie ani ustawienia cen.', 'inpost-vonhalsky' )
			: __( 'Cena automatyczna to cena produktu ze zmianą % i zaokrągleniem z Ustawień (zakładka Oferty, Ceny InPost).', 'inpost-vonhalsky' );

		echo '<p class="description">' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Open a form-table section.
	 *
	 * @param string $title       Section title.
	 * @param string $description Optional description.
	 */
	private function open_section( string $title, string $description = '' ): void {
		echo '<h2>' . esc_html( $title ) . '</h2>';

		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}

		echo '<table class="form-table" role="presentation"><tbody>';
	}

	/**
	 * Close a form-table section.
	 */
	private function close_section(): void {
		echo '</tbody></table>';
	}

	/**
	 * A text input row.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $type  Input type.
	 * @param string $hint  Description.
	 */
	private function text_row( string $name, string $label, string $value, string $type = 'text', string $hint = '' ): void {
		$id = 'inpost-vh-' . sanitize_key( str_replace( array( '[', ']' ), '-', $name ) );

		printf(
			'<tr><th scope="row"><label for="%s">%s</label></th><td><input type="%s" id="%s" name="%s" value="%s" class="regular-text">',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $value )
		);

		if ( '' !== $hint ) {
			echo '<p class="description">' . esc_html( $hint ) . '</p>';
		}

		echo '</td></tr>';
	}

	/**
	 * A textarea row.
	 *
	 * @param string $name  Field name.
	 * @param string $label Label.
	 * @param string $value Value.
	 */
	private function textarea_row( string $name, string $label, string $value ): void {
		$id = 'inpost-vh-' . sanitize_key( str_replace( array( '[', ']' ), '-', $name ) );

		printf(
			'<tr><th scope="row"><label for="%s">%s</label></th><td><textarea id="%s" name="%s" rows="4" class="large-text">%s</textarea></td></tr>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $id ),
			esc_attr( $name ),
			esc_textarea( $value )
		);
	}

	/**
	 * A checkbox row.
	 *
	 * @param string $name           Field name.
	 * @param string $label          Row label.
	 * @param bool   $checked        Whether checked.
	 * @param string $checkbox_label Label beside the box.
	 * @param string $hint           Description.
	 */
	private function checkbox_row( string $name, string $label, bool $checked, string $checkbox_label, string $hint = '' ): void {
		$id = 'inpost-vh-' . sanitize_key( str_replace( array( '[', ']' ), '-', $name ) );

		// A hidden 0 before the checkbox so an unchecked box still posts a value; without it, unchecking is
		// indistinguishable from "field not submitted" and the save handler cannot tell them apart.
		printf(
			'<tr><th scope="row">%s</th><td><input type="hidden" name="%s" value="0"><label><input type="checkbox" id="%s" name="%s" value="1" %s> %s</label>',
			esc_html( $label ),
			esc_attr( $name ),
			esc_attr( $id ),
			esc_attr( $name ),
			checked( $checked, true, false ),
			esc_html( $checkbox_label )
		);

		if ( '' !== $hint ) {
			echo '<p class="description">' . esc_html( $hint ) . '</p>';
		}

		echo '</td></tr>';
	}

	/**
	 * The product behind an offer.
	 *
	 * @param array<string, mixed> $offer Aggregate.
	 */
	private function product_for( array $offer ): ?\WC_Product {
		$product_id = (int) ( $offer['product_id'] ?? 0 );

		if ( $product_id <= 0 ) {
			return null;
		}

		$product = wc_get_product( $product_id );

		return $product instanceof \WC_Product ? $product : null;
	}
}
