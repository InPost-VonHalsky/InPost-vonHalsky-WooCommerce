<?php
/**
 * Offer form save handler (F07).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Post;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\DictionaryValueMatcher;
use Inpost\VonHalsky\Offer\OfferCategoryChangeService;
use Inpost\VonHalsky\Offer\OfferPriceResolver;
use Inpost\VonHalsky\Offer\OfferRepository;
use Inpost\VonHalsky\Offer\OfferValidator;
use Inpost\VonHalsky\Offer\SendOfferService;
use Inpost\VonHalsky\Support\AdminNotices;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Saves the offer form.
 *
 * Writes local fields through OfferRepository::save_local() and save_satellite(). When a published offer's
 * manual values change, flag_for_sync() queues its remote update without allowing the form to overwrite API-owned
 * status or command state. That separation is enforced by the repository's method signatures.
 *
 * Validation runs on the saved state rather than on the submitted state, so what the merchant is told matches
 * what is actually stored.
 */
final class OfferFormActions {

	/**
	 * Constructor.
	 *
	 * @param Settings                        $settings   Settings.
	 * @param OfferRepository                 $offers     Offer repository.
	 * @param OfferValidator                  $validator  Validator.
	 * @param AttributeMappingRepository      $attributes Attribute definitions.
	 * @param SendOfferService                $sender     Sender.
	 * @param Logger                          $logger     Logger.
	 * @param OfferPriceResolver|null         $prices     InPost price; built from the settings when omitted.
	 * @param OfferCategoryChangeService|null $category_change Category change (GOKINT-1136).
	 */
	public function __construct(
		private Settings $settings,
		private OfferRepository $offers,
		private OfferValidator $validator,
		private AttributeMappingRepository $attributes,
		private SendOfferService $sender,
		private Logger $logger,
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
		add_action( 'admin_post_inpost_vh_save_offer', array( $this, 'save' ) );
	}

	/**
	 * Save the form.
	 */
	public function save(): void {
		Security::require_cap();
		Security::verify_nonce( 'inpost_vh_save_offer' );
		// The sniff only recognises the WordPress nonce functions when they are called as global functions,
		// so it cannot see the Security::verify_nonce() call directly above.
		// phpcs:disable WordPress.Security.NonceVerification.Missing

		$offer_id = isset( $_POST['offer_id'] ) ? absint( wp_unslash( $_POST['offer_id'] ) ) : 0;

		$offer = $offer_id > 0 ? $this->offers->find( $offer_id ) : null;

		if ( null === $offer ) {
			AdminNotices::error( __( 'Nie znaleziono oferty.', 'inpost-vonhalsky' ) );

			wp_safe_redirect( Menu::url( Menu::PAGE_OFFERS ) );
			exit;
		}

		// A category picked with "Change category…" is applied first: it moves the offer's attribute values, so
		// the attribute fields on the form (still those of the old category) are not saved over them.
		$moved_to = $this->apply_category_change( $offer_id, (string) ( $offer['inpost_category_id'] ?? '' ) );

		$offer_row          = $this->save_offer_row( $offer_id, $moved_to );
		$existing_aggregate = $this->offers->load_aggregate( $offer_id );
		$product_saved      = $this->save_product_row( $offer_id );
		$manufacturer_saved = $this->save_manufacturer_row( $offer_id );
		$gpsr_saved         = $this->save_gpsr_row( $offer_id );
		$manuals_saved      = $this->save_manuals( $offer_id, $existing_aggregate ?? array() );
		$attributes_saved   = null === $moved_to ? $this->save_attribute_values( $offer_id, $offer_row['category_id'] ) : true;
		$price_saved        = $this->save_price_row( $offer_id, $existing_aggregate ?? array() );

		if ( ! $offer_row['saved'] || ! $product_saved || ! $manufacturer_saved || ! $gpsr_saved || ! $manuals_saved || ! $attributes_saved || ! $price_saved ) {
			$this->logger->error( 'Offer form could not persist all local data.', array( 'offer_id' => $offer_id ) );
			AdminNotices::error( __( 'Nie udało się zapisać wszystkich danych oferty. Nie wysłano jej do InPost. Spróbuj ponownie.', 'inpost-vonhalsky' ) );
			$this->back( $offer_id );
		}

		// Re-read and validate what was actually stored, so the verdict cannot describe the submission rather
		// than the saved state.
		$saved   = $this->offers->load_aggregate( $offer_id );
		$product = $this->product_for( $saved ?? array() );
		$issues  = null !== $saved ? $this->validator->validate( $saved, $product ) : array();

		if ( ! $this->offers->save_validation( $offer_id, $issues ) ) {
			$this->logger->error( 'Offer validation results could not be stored.', array( 'offer_id' => $offer_id ) );
			AdminNotices::error( __( 'Dane oferty zapisano, ale nie udało się zapisać wyniku walidacji. Nie wysłano jej do InPost.', 'inpost-vonhalsky' ) );
			$this->back( $offer_id );
		}

		$this->logger->info( 'Offer saved from the admin form.', array( 'offer_id' => $offer_id ) );

		$send = isset( $_POST['save_and_send'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! $send ) {
			// Said outright, because "saved" alone reads as "done" — and a merchant who expected Save to publish
			// would otherwise only find out from the marketplace.
			if ( $this->validator->can_submit( $issues ) ) {
				AdminNotices::success( __( 'Ofertę zapisano, ale nie wysłano jej do InPost. Aby ją wysłać, użyj „Zapisz i wyślij do InPost”.', 'inpost-vonhalsky' ) );
			} else {
				AdminNotices::warning( __( 'Ofertę zapisano, ale nie wysłano jej do InPost — walidacja nadal blokuje wysyłkę.', 'inpost-vonhalsky' ) );
			}

			$this->back( $offer_id );
		}

		// publish: the button is the merchant saying the offer is ready, so a draft goes out too rather than
		// being refused with "mark it ready first". Validation still has the last word.
		$result = $this->sender->send( $offer_id, publish: true );

		if ( $result['sent'] ) {
			AdminNotices::success( (string) $result['message'] );
		} else {
			AdminNotices::error(
				sprintf(
					/* translators: %s: why the offer was not sent */
					__( 'Ofertę zapisano, ale nie wysłano jej do InPost. %s', 'inpost-vonhalsky' ),
					(string) $result['message']
				)
			);
		}

		$this->back( $offer_id );
	}

	/**
	 * Apply a category picked with "Change category…" (GOKINT-1136).
	 *
	 * @param int    $offer_id Offer id.
	 * @param string $current  Current category.
	 *
	 * @return string|null The new category when the offer moved, else null.
	 */
	private function apply_category_change( int $offer_id, string $current ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in save().
		$change = isset( $_POST['category_change'] ) && is_array( $_POST['category_change'] )
			? map_deep( wp_unslash( $_POST['category_change'] ), 'sanitize_text_field' )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$target = trim( (string) ( $change['target'] ?? '' ) );

		if ( null === $this->category_change || '' === $target || $target === $current ) {
			return null;
		}

		$result = $this->category_change->apply( $offer_id, $target, ! empty( $change['siblings'] ), ! empty( $change['relink'] ) );

		if ( ! $result['ok'] ) {
			AdminNotices::error( $result['message'] );

			return null;
		}

		AdminNotices::success( $result['message'] );

		foreach ( $result['skipped'] as $skipped_id => $why ) {
			AdminNotices::warning(
				sprintf(
					/* translators: 1: offer id, 2: reason */
					__( 'Oferta #%1$d została w dotychczasowej kategorii: %2$s', 'inpost-vonhalsky' ),
					(int) $skipped_id,
					$why
				)
			);
		}

		return $target;
	}

	/**
	 * Write the price mode and the manual price (GOKINT-1139).
	 *
	 * A manual price is sent as typed; switching back to automatic recalculates the price from the product and
	 * the price settings. A changed price of an offer already at InPost is queued for the resync job.
	 *
	 * @param int                  $offer_id           Offer id.
	 * @param array<string, mixed> $existing_aggregate Offer before the save.
	 */
	private function save_price_row( int $offer_id, array $existing_aggregate ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in save().
		if ( ! isset( $_POST['price_mode'] ) ) {
			return true;
		}

		$mode = OfferPriceResolver::MODE_MANUAL === sanitize_key( wp_unslash( (string) $_POST['price_mode'] ) )
			? OfferPriceResolver::MODE_MANUAL
			: OfferPriceResolver::MODE_AUTO;
		$raw  = isset( $_POST['manual_price'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['manual_price'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$stored = is_array( $existing_aggregate['price'] ?? null ) ? $existing_aggregate['price'] : array();
		$manual = OfferPriceResolver::parse_money( $raw );

		if ( OfferPriceResolver::MODE_MANUAL === $mode && null === $manual ) {
			AdminNotices::warning( __( 'Cena ręczna musi być kwotą większą od zera, np. 49,99. Cena oferty pozostała bez zmian.', 'inpost-vonhalsky' ) );

			return true;
		}

		$row = array(
			'price_mode'   => $mode,
			'manual_price' => null !== $manual ? $manual : ( $stored['manual_price'] ?? null ),
		);

		$product = $this->product_for( $existing_aggregate );

		if ( null !== $product ) {
			$resolved                  = $this->prices->resolve( $product, $row );
			$row['gross_price_amount'] = $resolved['amount'];
			$row['shop_price']         = $resolved['shop'];
		} elseif ( OfferPriceResolver::MODE_MANUAL === $mode ) {
			$row['gross_price_amount'] = $manual;
		}

		if ( ! $this->offers->save_satellite( $offer_id, 'price', $row ) ) {
			return false;
		}

		$before  = number_format( (float) ( $stored['gross_price_amount'] ?? 0 ), 2, '.', '' );
		$after   = isset( $row['gross_price_amount'] ) ? (string) $row['gross_price_amount'] : $before;
		$at_shop = '' !== trim( (string) ( $existing_aggregate['inpost_offer_id'] ?? '' ) ) && empty( $existing_aggregate['is_draft'] );

		if ( $before !== $after && $at_shop ) {
			$this->offers->flag_for_sync( array( $offer_id ) );
		}

		if ( $before !== $after || ( $stored['price_mode'] ?? OfferPriceResolver::MODE_AUTO ) !== $mode ) {
			$this->logger->info(
				'Offer price changed in the offer form.',
				array(
					'offer_id' => $offer_id,
					'mode'     => $mode,
					'from'     => $before,
					'to'       => $after,
					'user_id'  => get_current_user_id(),
				)
			);
		}

		return true;
	}

	/**
	 * Write the offer row's own fields.
	 *
	 * @param int         $offer_id Offer id.
	 * @param string|null $moved_to Category the offer was just moved to, which wins over the select.
	 *
	 * @return array{category_id:string,saved:bool} Selected category and persistence result.
	 */
	private function save_offer_row( int $offer_id, ?string $moved_to = null ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- private helper, reached only from save(), which verifies the nonce first.
		$category_id = null !== $moved_to ? $moved_to : (
			isset( $_POST['inpost_category_id'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['inpost_category_id'] ) )
				: ''
		);

		$shipping_time = isset( $_POST['shipping_time'] ) && '' !== $_POST['shipping_time']
			? absint( wp_unslash( $_POST['shipping_time'] ) )
			: null;

		$data = array(
			'is_draft'                   => ! empty( $_POST['is_draft'] ) ? 1 : 0,
			'shipping_time'              => $shipping_time,
			'post_sale_return_policy'    => isset( $_POST['post_sale_return_policy'] )
				? sanitize_textarea_field( wp_unslash( (string) $_POST['post_sale_return_policy'] ) )
				: '',
			'post_sale_complaint_policy' => isset( $_POST['post_sale_complaint_policy'] )
				? sanitize_textarea_field( wp_unslash( (string) $_POST['post_sale_complaint_policy'] ) )
				: '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' !== $category_id ) {
			$data['inpost_category_id'] = $category_id;
		}

		$saved = $this->offers->save_local( $offer_id, $data );

		return array(
			'category_id' => $category_id,
			'saved'       => $saved,
		);
	}

	/**
	 * Write the product satellite.
	 *
	 * @param int $offer_id Offer id.
	 * @return bool Whether the satellite row was stored.
	 */
	private function save_product_row( int $offer_id ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- private helper, reached only from save(), which verifies the nonce first.
		$data = array();

		foreach ( array( 'name', 'brand', 'model', 'super_model', 'sku', 'ean', 'manufacturer_product_number' ) as $field ) {
			$data[ $field ] = isset( $_POST[ $field ] )
				? sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) )
				: '';
		}

		$data['description'] = isset( $_POST['description'] )
			// The description is sent to a marketplace as text, so tags are stripped rather than kept: allowing
			// markup here would put raw HTML in the listing.
			? sanitize_textarea_field( wp_unslash( (string) $_POST['description'] ) )
			: '';

		foreach ( array( 'dimension_width', 'dimension_height', 'dimension_length', 'dimension_weight' ) as $field ) {
			// sanitize_text_field() also trims, which is all the raw value needed before absint().
			$value = isset( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) ) : '';

			// Null rather than 0 for an empty field: zero is a value InPost would accept and reject, while null
			// lets the validator report the dimension as missing.
			$data[ $field ] = '' === $value ? null : absint( $value );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $this->offers->save_satellite( $offer_id, 'product', $data );
	}

	/**
	 * Write the manufacturer satellite.
	 *
	 * @param int $offer_id Offer id.
	 * @return bool Whether the satellite row was stored.
	 */
	private function save_manufacturer_row( int $offer_id ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- private helper, reached only from save(), which verifies the nonce first.
		$submitted = isset( $_POST['manufacturer'] )
			? map_deep( (array) wp_unslash( $_POST['manufacturer'] ), 'sanitize_text_field' )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( array() === $submitted ) {
			return true;
		}

		$data = array();

		foreach (
			array(
				'name',
				'address_street',
				'address_building_number',
				'address_apartment_number',
				'address_postal_code',
				'address_city',
				'address_country_code',
				'phone',
				'website',
			) as $field
		) {
			$data[ $field ] = isset( $submitted[ $field ] )
				? sanitize_text_field( (string) $submitted[ $field ] )
				: '';
		}

		$data['address_country_code'] = strtoupper( $data['address_country_code'] );

		$data['email'] = isset( $submitted['email'] )
			? sanitize_email( (string) $submitted['email'] )
			: '';

		return $this->offers->save_satellite( $offer_id, 'manufacturer', $data );
	}

	/**
	 * Write the GPSR satellite.
	 *
	 * @param int $offer_id Offer id.
	 * @return bool Whether the GPSR row was stored.
	 */
	private function save_gpsr_row( int $offer_id ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- private helper, reached only from save(), which verifies the nonce first.
		// sanitize_textarea_field() rather than sanitize_text_field(): safety_information is a textarea and
		// must keep its line breaks. Each field is narrowed again below.
		$submitted = isset( $_POST['gpsr'] )
			? map_deep( (array) wp_unslash( $_POST['gpsr'] ), 'sanitize_textarea_field' )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $this->offers->save_satellite(
			$offer_id,
			'gpsr',
			array(
				'batch_number'          => isset( $submitted['batch_number'] )
					? sanitize_text_field( (string) $submitted['batch_number'] )
					: '',
				'ce_marking'            => ! empty( $submitted['ce_marking'] ) ? 1 : 0,
				'safety_information'    => isset( $submitted['safety_information'] )
					? sanitize_textarea_field( (string) $submitted['safety_information'] )
					: '',
				'does_not_require_info' => ! empty( $submitted['does_not_require_info'] ) ? 1 : 0,
			)
		);
	}

	/**
	 * Replace the offer's manuals.
	 *
	 * @param int                  $offer_id          Offer id.
	 * @param array<string, mixed> $existing_aggregate Offer aggregate before save.
	 * @return bool Whether the rows were stored.
	 */
	private function save_manuals( int $offer_id, array $existing_aggregate ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- private helper, reached only from save(), which verifies the nonce first.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each manual scalar is sanitized below.
		$submitted = isset( $_POST['manuals'] ) ? (array) wp_unslash( $_POST['manuals'] ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$rows = array();

		foreach ( $submitted as $manual ) {
			if ( ! is_array( $manual ) ) {
				continue;
			}

			$title = sanitize_text_field( (string) ( $manual['title'] ?? '' ) );
			$url   = esc_url_raw( (string) ( $manual['url'] ?? '' ) );

			if ( '' === $title && '' === $url ) {
				continue;
			}

			$rows[] = array(
				'title'      => $title,
				'url'        => $url,
				'sort_order' => count( $rows ),
			);
		}

		$existing_rows = array();
		foreach ( (array) ( $existing_aggregate['manuals'] ?? array() ) as $manual ) {
			if ( ! is_array( $manual ) ) {
				continue;
			}

			$existing_rows[] = array(
				'title' => (string) ( $manual['title'] ?? '' ),
				'url'   => (string) ( $manual['url'] ?? '' ),
			);
		}

		$submitted_rows = array_map(
			static fn( array $row ): array => array(
				'title' => (string) $row['title'],
				'url'   => (string) $row['url'],
			),
			$rows
		);
		$changed        = $existing_rows !== $submitted_rows;
		$saved          = false !== $this->offers->replace_manuals( $offer_id, $rows );
		$sent           = '' !== trim( (string) ( $existing_aggregate['inpost_offer_id'] ?? '' ) );

		if ( $saved && $sent && $changed ) {
			$this->offers->flag_for_sync( array( $offer_id ) );
		}

		return $saved;
	}

	/**
	 * Write the attribute values.
	 *
	 * @param int    $offer_id    Offer id.
	 * @param string $category_id Category id.
	 * @return bool Whether attribute rows were stored.
	 */
	private function save_attribute_values( int $offer_id, string $category_id ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- private helper, reached only from save(), which verifies the nonce first.
		if ( '' === $category_id ) {
			return true;
		}

		$submitted = isset( $_POST['attributes'] )
			? map_deep( (array) wp_unslash( $_POST['attributes'] ), 'sanitize_text_field' )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$language = $this->settings->api_language();

		// Only attributes the category actually defines are accepted, and the local attribute id comes from the
		// definition rather than from the request — so a crafted field name cannot write an arbitrary row.
		$definitions = array();
		$all         = $this->attributes->for_category( $category_id, $language );

		foreach ( $all as $definition ) {
			$definitions[ (string) $definition['inpost_attribute_id'] ] = (int) $definition['attribute_id'];
		}

		// What the product mapping gives, to tell a value left as it came from one the merchant changed.
		$offer        = $this->offers->find( $offer_id );
		$product      = $this->product_for( $offer ?? array() );
		$from_product = array();

		if ( null !== $product ) {
			foreach ( $this->attributes->mapped_values( $all, $product ) as $row ) {
				$from_product[ $row['inpost_attribute_id'] ] = $row['values'];
			}
		}

		$rows = array();

		foreach ( $submitted as $uuid => $value ) {
			$uuid = (string) $uuid;

			if ( ! isset( $definitions[ $uuid ] ) ) {
				continue;
			}

			$values = array_map(
				static fn( $v ): string => sanitize_text_field( (string) $v ),
				is_array( $value ) ? $value : array( $value )
			);

			$values = array_values( array_filter( $values, static fn( string $v ): bool => '' !== $v ) );

			if ( array() === $values ) {
				continue;
			}

			$same_as_product = isset( $from_product[ $uuid ] )
				&& $this->value_set( $definitions[ $uuid ], $values, $language ) === $this->value_set( $definitions[ $uuid ], $from_product[ $uuid ], $language );

			$rows[] = array(
				'inpost_attribute_id' => $uuid,
				'attribute_id'        => $definitions[ $uuid ],
				'values'              => $values,
				// GOKINT-1138: a value left as the product gives it keeps following the product.
				'value_source'        => $same_as_product ? AttributeMappingRepository::SOURCE_PRODUCT : AttributeMappingRepository::SOURCE_MANUAL,
			);
		}

		return false !== $this->offers->replace_attributes( $offer_id, $category_id, $rows, $language );
	}

	/**
	 * Values as a comparable set: dictionary option ids where the value has one, normalised text otherwise.
	 *
	 * @param int      $attribute_id Local attribute id.
	 * @param string[] $values       Values.
	 * @param string   $language     Language.
	 *
	 * @return string[]
	 */
	private function value_set( int $attribute_id, array $values, string $language ): array {
		$set = array();

		foreach ( $values as $value ) {
			$option = $this->attributes->resolve_option_id( $attribute_id, (string) $value, $language );
			$set[]  = null !== $option ? 'option:' . $option : DictionaryValueMatcher::normalize( (string) $value );
		}

		$set = array_values( array_unique( $set ) );
		sort( $set );

		return $set;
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

	/**
	 * Back to the offer form.
	 *
	 * @param int $offer_id Offer id.
	 */
	private function back( int $offer_id ): never {
		wp_safe_redirect( Menu::url( Menu::PAGE_OFFER_EDIT, array( 'offer' => $offer_id ) ) );
		exit;
	}
}
