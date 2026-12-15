<?php
/**
 * Settings screen.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Api\SdkFactory;
use Inpost\VonHalsky\Auth\ConnectionManager;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Config\SettingsSanitizer;
use Inpost\VonHalsky\Emails\EmailControl;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\OfferPriceResolver;
use Inpost\VonHalsky\Organization\OrganizationService;
use Inpost\VonHalsky\Scheduler\Scheduler;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * The settings page, built with the WordPress Settings API.
 *
 * Fields are declared as data and rendered by one generic renderer. That is not just brevity: it is what
 * lets a unit test assert that every registered field name corresponds to a Settings key constant, which
 * is the guard against the defect that makes Magento's email toggle inert (its settings screen writes
 * email_settings/disable_emails while the consuming code reads disable_customer_emails, so the UI does
 * nothing at all).
 */
final class SettingsScreen {

	public const OPTION_GROUP = 'inpost_vh_settings';

	/**
	 * Constructor.
	 *
	 * @param Settings              $settings   Settings.
	 * @param SettingsSanitizer     $sanitizer  Sanitizer.
	 * @param ConnectionManager     $connection Connection manager.
	 * @param OrganizationService   $orgs       Organizations.
	 * @param SdkFactory            $sdk        SDK factory.
	 * @param Scheduler             $scheduler  Scheduler.
	 * @param ShopAttributeProvider $shop_attributes Product data sources for the field map.
	 */
	public function __construct(
		private Settings $settings,
		private SettingsSanitizer $sanitizer,
		private ConnectionManager $connection,
		private OrganizationService $orgs,
		private SdkFactory $sdk,
		private Scheduler $scheduler,
		private ShopAttributeProvider $shop_attributes
	) {}

	/**
	 * Register the page, the option and every field.
	 */
	public function register(): void {
		add_filter( 'inpost_vh_admin_pages', array( $this, 'declare_page' ) );

		register_setting(
			self::OPTION_GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->sanitizer, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);

		// The field map lives in its own option (it is a map, not a flat setting), but it is registered in the
		// same group so a single form submit persists both. Without this registration options.php would silently
		// discard it — the same "the UI does nothing" failure the email toggle has in the Magento module.
		register_setting(
			self::OPTION_GROUP,
			Settings::FIELD_MAP_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_field_map' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);

		foreach ( $this->sections() as $section_id => $section ) {
			add_settings_section(
				$section_id,
				$section['title'],
				static function () use ( $section ): void {
					if ( '' !== ( $section['description'] ?? '' ) ) {
						echo '<p class="description">' . wp_kses_post( $section['description'] ) . '</p>';
					}
				},
				Menu::PAGE_SETTINGS
			);

			foreach ( $section['fields'] as $key => $field ) {
				add_settings_field(
					Settings::OPTION . '_' . $key,
					$field['label'],
					array( $this, 'render_field' ),
					Menu::PAGE_SETTINGS,
					$section_id,
					array_merge(
						$field,
						array(
							'key'       => $key,
							'label_for' => 'inpost-vh-' . $key,
						)
					)
				);
			}
		}
	}

	/**
	 * Declare the page to the menu.
	 *
	 * @param array<int, array<string, mixed>> $pages Pages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function declare_page( array $pages ): array {
		$pages[] = array(
			'slug'       => Menu::PAGE_SETTINGS,
			'title'      => __( 'Ustawienia InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Ustawienia', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'order'      => 90,
		);

		return $pages;
	}

	/**
	 * Render the page.
	 */
	public function render(): void {
		Security::require_cap();

		$status = $this->connection->status();

		echo '<div class="wrap inpost-vh-settings">';
		echo '<h1>' . esc_html__( 'InPost — ustawienia', 'inpost-vonhalsky' ) . '</h1>';

		$this->render_oauth_result_notice();
		$this->render_connection_panel( $status );
		$this->render_environment_warnings();

		echo '<form method="post" action="options.php">';
		settings_fields( self::OPTION_GROUP );
		do_settings_sections( Menu::PAGE_SETTINGS );
		submit_button( __( 'Zapisz ustawienia', 'inpost-vonhalsky' ) );
		echo '</form>';

		echo '</div>';
	}

	/**
	 * Render one field from its declaration.
	 *
	 * @param array<string, mixed> $args Field declaration.
	 */
	public function render_field( array $args ): void {
		$key   = (string) $args['key'];
		$type  = (string) ( $args['type'] ?? 'text' );
		$id    = 'inpost-vh-' . $key;
		$name  = Settings::OPTION . '[' . $key . ']';
		$value = $this->settings->get( $key );

		switch ( $type ) {
			case 'password':
				// Never render the stored secret. An empty submission means "keep the current one", which
				// the sanitizer implements — otherwise every unrelated save would wipe the credential.
				$has = '' !== $this->settings->client_secret();
				printf(
					'<input type="password" id="%s" name="%s" value="" class="regular-text" autocomplete="new-password" placeholder="%s">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr(
						$has
							? __( '•••••••• (zapisany — pozostaw puste, aby nie zmieniać)', 'inpost-vonhalsky' )
							: __( 'wklej Client Secret', 'inpost-vonhalsky' )
					)
				);
				break;

			case 'checkbox':
				printf(
					'<label><input type="checkbox" id="%s" name="%s" value="1" %s> %s</label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( (bool) $value, true, false ),
					esc_html( (string) ( $args['checkbox_label'] ?? '' ) )
				);
				break;

			case 'select':
				$options  = is_array( $args['options'] ?? null ) ? $args['options'] : array();
				$disabled = count( $options ) <= 1 && ! empty( $args['disable_when_single'] );

				printf(
					'<select id="%s" name="%s" %s>',
					esc_attr( $id ),
					esc_attr( $name ),
					$disabled ? 'disabled' : ''
				);
				foreach ( $options as $option_value => $option_label ) {
					printf(
						'<option value="%s" %s>%s</option>',
						esc_attr( (string) $option_value ),
						selected( (string) $value, (string) $option_value, false ),
						esc_html( (string) $option_label )
					);
				}
				echo '</select>';

				if ( $disabled ) {
					// A disabled select submits nothing, so the current value must still be posted or the
					// sanitizer would fall back to the default.
					printf(
						'<input type="hidden" name="%s" value="%s">',
						esc_attr( $name ),
						esc_attr( (string) $value )
					);
				}
				break;

			case 'field_map':
				// Posts into the separate field-map option rather than the main settings array.
				$map_key = (string) ( $args['field_map_key'] ?? '' );
				$current = (string) ( $args['current'] ?? '' );
				$groups  = is_array( $args['options'] ?? null ) ? $args['options'] : array();

				printf(
					'<select id="%s" name="%s[%s]">',
					esc_attr( $id ),
					esc_attr( Settings::FIELD_MAP_OPTION ),
					esc_attr( $map_key )
				);

				printf(
					'<option value="" %s>%s</option>',
					selected( '', $current, false ),
					esc_html__( '— użyj wartości z WooCommerce —', 'inpost-vonhalsky' )
				);

				$found = '' === $current;

				foreach ( $groups as $group_label => $group_options ) {
					printf( '<optgroup label="%s">', esc_attr( (string) $group_label ) );

					foreach ( $group_options as $option_value => $option_label ) {
						if ( (string) $option_value === $current ) {
							$found = true;
						}

						printf(
							'<option value="%s" %s>%s</option>',
							esc_attr( (string) $option_value ),
							selected( (string) $option_value, $current, false ),
							esc_html( (string) $option_label )
						);
					}

					echo '</optgroup>';
				}

				// A hand-written meta:/attr: key is not in the option list; without this it would be silently
				// cleared on the next save.
				if ( ! $found ) {
					printf(
						'<optgroup label="%s"><option value="%s" selected>%s</option></optgroup>',
						esc_attr__( 'Wpisane ręcznie', 'inpost-vonhalsky' ),
						esc_attr( $current ),
						esc_html( $this->shop_attributes->label_for( $current ) )
					);
				}

				echo '</select>';
				break;

			case 'multicheck':
				$options  = is_array( $args['options'] ?? null ) ? $args['options'] : array();
				$selected = is_array( $value ) ? array_map( 'strval', $value ) : array();

				echo '<fieldset>';
				foreach ( $options as $option_value => $option_label ) {
					printf(
						'<label style="display:block;margin-bottom:.25em"><input type="checkbox" name="%s[]" value="%s" %s> %s</label>',
						esc_attr( $name ),
						esc_attr( (string) $option_value ),
						checked( in_array( (string) $option_value, $selected, true ), true, false ),
						esc_html( (string) $option_label )
					);
				}
				echo '</fieldset>';
				break;

			case 'textarea':
				printf(
					'<textarea id="%s" name="%s" rows="4" class="large-text">%s</textarea>',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_textarea( (string) $value )
				);
				break;

			case 'number':
				printf(
					'<input type="number" id="%s" name="%s" value="%s" class="small-text" min="%s" max="%s" step="1">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					esc_attr( (string) ( $args['min'] ?? 0 ) ),
					esc_attr( (string) ( $args['max'] ?? 100000 ) )
				);
				break;

			case 'url':
			case 'email':
			default:
				printf(
					'<input type="%s" id="%s" name="%s" value="%s" class="regular-text">',
					esc_attr( in_array( $type, array( 'url', 'email' ), true ) ? $type : 'text' ),
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value )
				);
				break;
		}

		if ( '' !== (string) ( $args['description'] ?? '' ) ) {
			echo '<p class="description">' . wp_kses_post( (string) $args['description'] ) . '</p>';
		}
	}

	/**
	 * Sanitise the product-field map.
	 *
	 * Only known field keys survive, and each source is checked against ShopAttributeProvider — a mapping that
	 * points at a taxonomy which no longer exists would otherwise sit in the settings looking valid while
	 * resolving to nothing at send time.
	 *
	 * @param mixed $value Submitted map.
	 *
	 * @return array<string, string>
	 */
	public function sanitize_field_map( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$allowed = array_keys( Settings::mappable_fields() );
		$clean   = array();

		foreach ( $value as $field => $source ) {
			$field  = sanitize_key( (string) $field );
			$source = sanitize_text_field( (string) $source );

			if ( ! in_array( $field, $allowed, true ) || '' === $source ) {
				continue;
			}

			if ( ! $this->shop_attributes->is_valid_key( $source ) ) {
				add_settings_error(
					Settings::FIELD_MAP_OPTION,
					'inpost_vh_field_map_' . $field,
					sprintf(
						/* translators: %s: offer field label */
						__( 'Pominięto mapowanie pola „%s” — wskazane źródło danych nie istnieje.', 'inpost-vonhalsky' ),
						Settings::mappable_fields()[ $field ] ?? $field
					),
					'warning'
				);

				continue;
			}

			$clean[ $field ] = $source;
		}

		return $clean;
	}

	/**
	 * Section and field declarations.
	 *
	 * @return array<string, array{title:string, description:string, fields:array<string, array<string, mixed>>}>
	 */
	public function sections(): array {
		$supported_languages = $this->settings->supported_api_languages();
		$language_options    = array();
		foreach ( $supported_languages as $language ) {
			$language_options[ $language ] = strtoupper( $language );
		}

		$sections = array(
			'inpost_vh_connection'  => array(
				'title'       => __( 'Połączenie', 'inpost-vonhalsky' ),
				'description' => __( 'Dane dostępowe otrzymane od InPost. Sekret jest przechowywany w postaci zaszyfrowanej.', 'inpost-vonhalsky' ),
				'fields'      => array(
					Settings::CLIENT_ID        => array(
						'label' => __( 'Client ID', 'inpost-vonhalsky' ),
						'type'  => 'text',
					),
					Settings::CLIENT_SECRET    => array(
						'label' => __( 'Client Secret', 'inpost-vonhalsky' ),
						'type'  => 'password',
					),
					Settings::SANDBOX_MODE     => array(
						'label'          => __( 'Sandbox InPost', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Łącz ze środowiskiem testowym (stage) zamiast domyślnego', 'inpost-vonhalsky' ),
						'description'    => __( 'Oba zestawy adresów poniżej są zapisane niezależnie — ten przełącznik tylko wybiera, który jest aktualnie używany. Aktywne środowisko widać też na ekranie Statusu.', 'inpost-vonhalsky' ),
					),
					Settings::API_URL          => array(
						'label'       => __( 'Adres API', 'inpost-vonhalsky' ),
						'type'        => 'url',
						'description' => __( 'Używany, gdy przełącznik sandbox powyżej jest wyłączony. Końcowy ukośnik jest usuwany automatycznie.', 'inpost-vonhalsky' ),
					),
					Settings::AUTH_URL         => array(
						'label'       => __( 'Adres usługi autoryzacji', 'inpost-vonhalsky' ),
						'type'        => 'url',
						'description' => __( 'Pełny adres endpointu <code>/oauth2/authorize</code>. Adres tokenu jest z niego wyprowadzany.', 'inpost-vonhalsky' ),
					),
					Settings::SANDBOX_API_URL  => array(
						'label'       => __( 'Adres API — sandbox', 'inpost-vonhalsky' ),
						'type'        => 'url',
						'description' => __( 'Używany, gdy przełącznik sandbox powyżej jest włączony.', 'inpost-vonhalsky' ),
					),
					Settings::SANDBOX_AUTH_URL => array(
						'label'       => __( 'Adres usługi autoryzacji — sandbox', 'inpost-vonhalsky' ),
						'type'        => 'url',
						'description' => __( 'Pełny adres endpointu <code>/oauth2/authorize</code> dla środowiska testowego (stage).', 'inpost-vonhalsky' ),
					),
					Settings::ORGS_ENDPOINT    => array(
						'label'       => __( 'Endpoint organizacji (opcjonalnie)', 'inpost-vonhalsky' ),
						'type'        => 'url',
						'description' => __( 'Pozostaw puste, aby wyprowadzić z adresu API. Zasób organizacji leży w katalogu głównym hosta, nie pod <code>/inpsa/v1</code>.', 'inpost-vonhalsky' ),
					),
					Settings::ORGANIZATION_ID  => array(
						'label'       => __( 'Organizacja', 'inpost-vonhalsky' ),
						'type'        => 'select',
						'options'     => $this->orgs->select_options(),
						'description' => $this->organization_description(),
					),
					Settings::LANGUAGE         => array(
						'label'               => __( 'Język ofert', 'inpost-vonhalsky' ),
						'type'                => 'select',
						'options'             => $language_options,
						'disable_when_single' => true,
						'description'         => count( $language_options ) <= 1
							? __( 'API InPost przyjmuje obecnie wyłącznie język polski.', 'inpost-vonhalsky' )
							: '',
					),
					Settings::TEST_MODE        => array(
						'label'          => __( 'Tryb testowy', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Wysyłaj nagłówek X-Mock-Bypass (usługa mock InPost)', 'inpost-vonhalsky' ),
						'description'    => __( 'Pozwala przejść pełny przepływ bez operowania na prawdziwych danych.', 'inpost-vonhalsky' ),
					),
				),
			),

			'inpost_vh_offers'      => array(
				'title'       => __( 'Oferty', 'inpost-vonhalsky' ),
				'description' => '',
				'fields'      => array(
					Settings::AUTO_SYNC                => array(
						'label'          => __( 'Automatyczna synchronizacja', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Oznaczaj oferty do wysłania po zmianie produktu', 'inpost-vonhalsky' ),
						'description'    => __( 'Wyłącz, jeśli chcesz sterować wysyłką wyłącznie z listy ofert lub przez WP-CLI.', 'inpost-vonhalsky' ),
					),
					Settings::PRODUCTIZATION           => array(
						'label'          => __( 'Podpowiedzi z katalogu InPost', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Uzupełniaj kategorię i atrybuty na podstawie EAN', 'inpost-vonhalsky' ),
						'description'    => __( 'Przy tworzeniu ofert roboczych z listy produktów: uzupełnia puste pola (marka, model, atrybuty) z katalogu InPost i mapuje niezmapowaną kategorię sklepu na kategorię z katalogu. Przycisk „Uzupełnij z katalogu InPost” w formularzu oferty działa niezależnie od tego ustawienia.', 'inpost-vonhalsky' ),
					),
					Settings::HINT_ATTRIBUTE_BY_NAME   => array(
						'label'          => __( 'Atrybuty podpowiedzi po nazwie', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Dopasowuj atrybuty z katalogu InPost po nazwie, gdy identyfikator atrybutu nie pasuje do kategorii oferty', 'inpost-vonhalsky' ),
						'description'    => __( 'Katalog InPost zwraca atrybuty pod identyfikatorami, które często różnią się od identyfikatorów atrybutów kategorii (ten sam „Kolor” istnieje w każdej kategorii pod innym ID). Dopasowanie po znormalizowanej nazwie pozwala je skopiować.', 'inpost-vonhalsky' ),
					),
					Settings::HINT_CACHE_TTL           => array(
						'label'       => __( 'Czas pamiętania podpowiedzi (s)', 'inpost-vonhalsky' ),
						'type'        => 'number',
						'min'         => 0,
						'max'         => 2592000,
						'description' => __( 'Jak długo odpowiedzi katalogu InPost (także „nie znaleziono”) są pamiętane, zanim zapytanie o ten sam EAN lub nazwę trafi znowu do API. 0 wyłącza pamięć. Domyślnie 86400 (24 h).', 'inpost-vonhalsky' ),
					),
					Settings::HINT_NAME_FALLBACK       => array(
						'label'          => __( 'Podpowiedzi po nazwie', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Szukaj podpowiedzi w katalogu InPost po nazwie produktu, gdy produkt nie ma EAN', 'inpost-vonhalsky' ),
					),
					Settings::ALLOW_ALT_IDENTIFICATION => array(
						'label'          => __( 'Dopuść ofertę bez EAN', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Traktuj brak EAN jako ostrzeżenie, gdy podano markę i numer producenta', 'inpost-vonhalsky' ),
						'description'    => __( 'Domyślnie wyłączone: publikacja bez EAN jest blokowana.', 'inpost-vonhalsky' ),
					),
					Settings::IMAGE_BASE_URL           => array(
						'label'       => __( 'Alternatywny adres bazowy zdjęć', 'inpost-vonhalsky' ),
						'type'        => 'url',
						'description' => __( 'Użyj, gdy sklep działa za reverse proxy i WordPress generuje adresy zdjęć bez HTTPS. InPost odrzuca zdjęcia linkowane bez HTTPS.', 'inpost-vonhalsky' ),
					),
					Settings::IMAGE_OVERRIDE_URL       => array(
						'label'       => __( 'Test: nadpisanie adresu zdjęć', 'inpost-vonhalsky' ),
						'type'        => 'url',
						'description' => __( '<strong>Tylko do testów — wszystkie oferty zostaną wysłane z jednym zdjęciem zastępczym.</strong> Podaj publiczny adres https:// zdjęcia; w produkcji zostaw puste.', 'inpost-vonhalsky' ),
					),
					Settings::PROBE_IMAGES             => array(
						'label'          => __( 'Sprawdzaj dostępność zdjęć', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Wykonuj zapytanie HEAD przed wysłaniem oferty', 'inpost-vonhalsky' ),
					),
					Settings::SHIPPING_TIME            => array(
						'label' => __( 'Domyślny czas wysyłki (dni)', 'inpost-vonhalsky' ),
						'type'  => 'number',
						'min'   => 0,
						'max'   => 365,
					),
					Settings::DEFAULT_TAX_RATE_INFO    => array(
						'label'       => __( 'Domyślna stawka VAT', 'inpost-vonhalsky' ),
						'type'        => 'text',
						'description' => __( 'Wysyłana do InPost jako taxRateInfo, np. „23%”, gdy stawki nie da się ustalić z klasy podatkowej produktu (podatki WooCommerce wyłączone albo brak stawki dla kraju sklepu).', 'inpost-vonhalsky' ),
					),
					Settings::RETURN_POLICY            => array(
						'label' => __( 'Domyślna polityka zwrotów', 'inpost-vonhalsky' ),
						'type'  => 'textarea',
					),
					Settings::COMPLAINT_POLICY         => array(
						'label' => __( 'Domyślna polityka reklamacji', 'inpost-vonhalsky' ),
						'type'  => 'textarea',
					),
				),
			),

			'inpost_vh_prices'      => array(
				'title'       => __( 'Ceny InPost', 'inpost-vonhalsky' ),
				'description' => __( 'Cena oferty w InPost liczona z ceny produktu. Domyślnie (cena aktywna, 0%, bez zaokrąglenia) jest równa cenie w sklepie. Po zmianie wszystkie oferty z ceną automatyczną są przeliczane, a do InPost trafiają tylko te, których cena się zmieniła. Oferty z ceną ręczną się nie zmieniają.', 'inpost-vonhalsky' ),
				'fields'      => array(
					Settings::PRICE_SOURCE   => array(
						'label'   => __( 'Cena bazowa', 'inpost-vonhalsky' ),
						'type'    => 'select',
						'options' => array(
							'active'  => __( 'Cena aktywna (z promocją, jeśli trwa)', 'inpost-vonhalsky' ),
							'regular' => __( 'Cena regularna (bez promocji)', 'inpost-vonhalsky' ),
						),
					),
					Settings::PRICE_PERCENT  => array(
						'label'       => __( 'Zmiana ceny (%)', 'inpost-vonhalsky' ),
						'type'        => 'text',
						'description' => __( 'Np. 5 = o 5% drożej niż w sklepie, -5 = o 5% taniej. Od -90 do 500.', 'inpost-vonhalsky' ),
					),
					Settings::PRICE_ROUNDING => array(
						'label'   => __( 'Zaokrąglenie', 'inpost-vonhalsky' ),
						'type'    => 'select',
						'options' => array(
							OfferPriceResolver::ROUNDING_NONE    => __( 'Bez zaokrąglenia', 'inpost-vonhalsky' ),
							OfferPriceResolver::ROUNDING_X99     => __( 'Do ,99 (np. 110,00 → 109,99; 104,50 → 104,99)', 'inpost-vonhalsky' ),
							OfferPriceResolver::ROUNDING_INTEGER => __( 'Do pełnych złotych', 'inpost-vonhalsky' ),
						),
					),
				),
			),

			'inpost_vh_field_map'   => array(
				'title'       => __( 'Mapowanie pól produktu', 'inpost-vonhalsky' ),
				'description' => __( 'Skąd brać wartość każdego pola oferty. Pozostaw puste, aby użyć odpowiednika z WooCommerce. Mapowanie per kategoria (atrybuty) ustawia się osobno.', 'inpost-vonhalsky' ),
				'fields'      => $this->field_map_fields(),
			),

			'inpost_vh_gpsr'        => array(
				'title'       => __( 'Producent i GPSR', 'inpost-vonhalsky' ),
				'description' => __( 'Wartości domyślne dla nowych ofert. Wymagane przez rozporządzenie GPSR, o ile produkt nie jest z niego wyłączony.', 'inpost-vonhalsky' ),
				'fields'      => array(
					Settings::MANUFACTURER_NAME          => array(
						'label' => __( 'Nazwa producenta', 'inpost-vonhalsky' ),
						'type'  => 'text',
					),
					Settings::MANUFACTURER_STREET        => array(
						'label' => __( 'Ulica', 'inpost-vonhalsky' ),
						'type'  => 'text',
					),
					Settings::MANUFACTURER_BUILDING      => array(
						'label' => __( 'Numer budynku', 'inpost-vonhalsky' ),
						'type'  => 'text',
					),
					Settings::MANUFACTURER_APARTMENT     => array(
						'label' => __( 'Numer lokalu', 'inpost-vonhalsky' ),
						'type'  => 'text',
					),
					Settings::MANUFACTURER_POSTAL_CODE   => array(
						'label' => __( 'Kod pocztowy', 'inpost-vonhalsky' ),
						'type'  => 'text',
					),
					Settings::MANUFACTURER_CITY          => array(
						'label' => __( 'Miasto', 'inpost-vonhalsky' ),
						'type'  => 'text',
					),
					Settings::MANUFACTURER_COUNTRY_CODE  => array(
						'label'       => __( 'Kod kraju', 'inpost-vonhalsky' ),
						'type'        => 'text',
						'description' => __( 'Dwuliterowy kod ISO 3166-1, np. PL.', 'inpost-vonhalsky' ),
					),
					Settings::MANUFACTURER_EMAIL         => array(
						'label' => __( 'E-mail producenta', 'inpost-vonhalsky' ),
						'type'  => 'email',
					),
					Settings::MANUFACTURER_PHONE         => array(
						'label'       => __( 'Telefon producenta', 'inpost-vonhalsky' ),
						'type'        => 'text',
						'description' => __( 'Format międzynarodowy, np. +48123456789.', 'inpost-vonhalsky' ),
					),
					Settings::MANUFACTURER_WEBSITE       => array(
						'label' => __( 'Strona producenta', 'inpost-vonhalsky' ),
						'type'  => 'url',
					),
					Settings::GPSR_SAFETY_INFORMATION    => array(
						'label' => __( 'Informacje o bezpieczeństwie', 'inpost-vonhalsky' ),
						'type'  => 'textarea',
					),
					Settings::GPSR_CE_MARKING            => array(
						'label'          => __( 'Oznaczenie CE', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Produkty domyślnie posiadają oznaczenie CE', 'inpost-vonhalsky' ),
					),
					Settings::GPSR_DOES_NOT_REQUIRE_INFO => array(
						'label'          => __( 'Wyłączenie z GPSR', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Produkty domyślnie nie wymagają danych GPSR', 'inpost-vonhalsky' ),
						'description'    => __( 'Dotyczy produktów wprowadzonych do obrotu przed 13.12.2024.', 'inpost-vonhalsky' ),
					),
				),
			),

			'inpost_vh_orders'      => array(
				'title'       => __( 'Zamówienia', 'inpost-vonhalsky' ),
				'description' => '',
				'fields'      => array(
					Settings::CUSTOMER_MODE => array(
						'label'       => __( 'Klienci', 'inpost-vonhalsky' ),
						'type'        => 'select',
						'options'     => array(
							'link_existing' => __( 'Podłącz istniejące konto, w przeciwnym razie zamówienie gościa', 'inpost-vonhalsky' ),
							'guest'         => __( 'Zawsze zamówienie gościa', 'inpost-vonhalsky' ),
							'create'        => __( 'Twórz konta klientów', 'inpost-vonhalsky' ),
						),
						'description' => __( 'Domyślnie nie tworzymy kont: kupujący z marketplace nigdy nie rejestrował się w sklepie.', 'inpost-vonhalsky' ),
					),
					Settings::TAX_MODE      => array(
						'label'       => __( 'Podatki', 'inpost-vonhalsky' ),
						'type'        => 'select',
						'options'     => array(
							'none'       => __( 'Bez wyliczania podatku (kwota z marketplace jest nadrzędna)', 'inpost-vonhalsky' ),
							'shop_rates' => __( 'Wylicz według stawek sklepu', 'inpost-vonhalsky' ),
						),
						'description' => __( 'InPost nie przekazuje rozbicia podatkowego. Włącz stawki sklepu tylko jeśli klasy podatkowe produktów odpowiadają temu, co naliczył marketplace.', 'inpost-vonhalsky' ),
					),
					Settings::REDUCE_STOCK  => array(
						'label'          => __( 'Stany magazynowe', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Zmniejszaj stan magazynowy przy imporcie zamówienia', 'inpost-vonhalsky' ),
					),
				),
			),

			'inpost_vh_emails'      => array(
				'title'       => __( 'E-maile transakcyjne', 'inpost-vonhalsky' ),
				'description' => __( 'Dotyczy wyłącznie zamówień pochodzących z InPost — zwykłe zamówienia sklepu działają standardowo. E-maile do administratora pozostają domyślnie włączone, bo o sprzedaży trzeba wiedzieć.', 'inpost-vonhalsky' ),
				'fields'      => array(
					Settings::DISABLE_EMAILS     => array(
						'label'          => __( 'Blokowanie e-maili', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Blokuj wybrane e-maile dla zamówień z InPost', 'inpost-vonhalsky' ),
					),
					Settings::DISABLED_EMAIL_IDS => array(
						'label'   => __( 'Blokowane wiadomości', 'inpost-vonhalsky' ),
						'type'    => 'multicheck',
						'options' => $this->email_options(),
					),
					Settings::LOG_SUPPRESSED     => array(
						'label'          => __( 'Logowanie', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Zapisuj w logu każdą zablokowaną wiadomość', 'inpost-vonhalsky' ),
					),
				),
			),

			'inpost_vh_sync'        => array(
				'title'       => __( 'Harmonogramy', 'inpost-vonhalsky' ),
				'description' => __( 'Zadania działają na Action Scheduler. Wymagany jest sprawnie działający cron — bez niego zadania pozostaną w kolejce.', 'inpost-vonhalsky' ),
				'fields'      => $this->cron_fields(),
			),

			'inpost_vh_diagnostics' => array(
				'title'       => __( 'Diagnostyka', 'inpost-vonhalsky' ),
				'description' => '',
				'fields'      => array(
					Settings::EXTENDED_LOGS => array(
						'label'          => __( 'Rozszerzone logowanie', 'inpost-vonhalsky' ),
						'type'           => 'checkbox',
						'checkbox_label' => __( 'Zapisuj treść zapytań i odpowiedzi API', 'inpost-vonhalsky' ),
						'description'    => sprintf(
							/* translators: %s: link to the WooCommerce logs screen */
							__( 'Ostrzeżenia i błędy są logowane zawsze. Logi: %s.', 'inpost-vonhalsky' ),
							'<a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) ) . '">'
								. esc_html__( 'WooCommerce → Status → Logi', 'inpost-vonhalsky' ) . '</a>'
						),
					),
				),
			),
		);

		/**
		 * Filter the settings sections.
		 *
		 * @param array<string, mixed> $sections Sections.
		 */
		return (array) apply_filters( 'inpost_vh_settings_sections', $sections );
	}

	/**
	 * One select per mappable offer field.
	 *
	 * Generated from Settings::mappable_fields() so the screen cannot offer a field the creation service does
	 * not read, nor omit one it does.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function field_map_fields(): array {
		$fields  = array();
		$options = $this->shop_attributes->options();
		$current = $this->settings->field_map();

		foreach ( Settings::mappable_fields() as $key => $label ) {
			$fields[ 'field_map__' . $key ] = array(
				'label'         => $label,
				'type'          => 'field_map',
				'field_map_key' => $key,
				'options'       => $options,
				'current'       => (string) ( $current[ $key ] ?? '' ),
			);
		}

		return $fields;
	}

	/**
	 * Daily start hour, then cron enable/interval fields generated from the job registry.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function cron_fields(): array {
		$labels = array(
			Scheduler::JOB_SYNC_CATEGORIES => __( 'Synchronizacja kategorii i atrybutów', 'inpost-vonhalsky' ),
			Scheduler::JOB_SYNC_EVENTS     => __( 'Synchronizacja zdarzeń', 'inpost-vonhalsky' ),
			Scheduler::JOB_SYNC_ORDERS     => __( 'Synchronizacja zamówień', 'inpost-vonhalsky' ),
			Scheduler::JOB_RESYNC_OFFERS   => __( 'Wysyłka zmienionych ofert', 'inpost-vonhalsky' ),
			Scheduler::JOB_POLL_COMMANDS   => __( 'Sprawdzanie statusu komend', 'inpost-vonhalsky' ),
			Scheduler::JOB_REFRESH_STALE   => __( 'Odświeżanie najstarszych ofert', 'inpost-vonhalsky' ),
			Scheduler::JOB_HOUSEKEEPING    => __( 'Porządkowanie', 'inpost-vonhalsky' ),
		);

		$hours = array();
		for ( $hour = 0; $hour <= 23; $hour++ ) {
			$hours[ $hour ] = sprintf( '%02d:00', $hour );
		}

		$fields = array(
			Settings::CRON_DAILY_HOUR => array(
				'label'       => __( 'Godzina uruchamiania zadań dobowych', 'inpost-vonhalsky' ),
				'type'        => 'select',
				'options'     => $hours,
				'description' => sprintf(
					/* translators: %s: site timezone, e.g. Europe/Warsaw */
					__( 'Zadania ustawione na „raz na dobę” startują codziennie o tej godzinie, w strefie czasowej witryny (%s). Pozostałe częstotliwości liczą się od poprzedniego uruchomienia.', 'inpost-vonhalsky' ),
					esc_html( wp_timezone_string() )
				),
			),
		);

		foreach ( array_keys( Scheduler::jobs() ) as $job ) {
			$label = $labels[ $job ] ?? $job;

			$fields[ Scheduler::enabled_key( $job ) ] = array(
				'label'          => $label,
				'type'           => 'checkbox',
				'checkbox_label' => __( 'Włączone', 'inpost-vonhalsky' ),
			);

			$fields[ Scheduler::interval_key( $job ) ] = array(
				/* translators: %s: job name */
				'label'   => sprintf( __( '%s — częstotliwość', 'inpost-vonhalsky' ), $label ),
				'type'    => 'select',
				'options' => Scheduler::interval_choices(),
			);
		}

		// Batch limits (F16): every one is already a bounded setting; the bounds are the API's own maxima.
		$limits = array(
			Settings::BATCH_SIZE           => __( 'Ofert w jednej partii wysyłki', 'inpost-vonhalsky' ),
			Settings::RESYNC_LIMIT         => __( 'Zmienionych ofert na przebieg', 'inpost-vonhalsky' ),
			Settings::CATEGORY_BATCH_SIZE  => __( 'Kategorii rozwijanych w jednej partii', 'inpost-vonhalsky' ),
			Settings::ATTRIBUTE_BATCH_SIZE => __( 'Kategorii na partię synchronizacji atrybutów', 'inpost-vonhalsky' ),
			Settings::EVENT_LIMIT          => __( 'Zdarzeń na stronę', 'inpost-vonhalsky' ),
			Settings::EVENT_MAX_PAGES      => __( 'Stron zdarzeń na przebieg', 'inpost-vonhalsky' ),
			Settings::ORDERS_PAGE_SIZE     => __( 'Zamówień na stronę', 'inpost-vonhalsky' ),
			Settings::ORDERS_MAX_PAGES     => __( 'Stron zamówień na przebieg', 'inpost-vonhalsky' ),
		);
		$bounds = Settings::bounds();

		foreach ( $limits as $key => $label ) {
			$fields[ $key ] = array(
				'label' => $label,
				'type'  => 'number',
				'min'   => $bounds[ $key ][0] ?? 1,
				'max'   => $bounds[ $key ][1] ?? 100000,
			);
		}

		return $fields;
	}

	/**
	 * WooCommerce email ids that may be suppressed.
	 *
	 * Read from WC_Emails rather than hardcoded, so a third-party email extending WC_Email appears
	 * automatically.
	 *
	 * @return array<string, string>
	 */
	private function email_options(): array {
		$options = array();

		if ( ! function_exists( 'WC' ) || ! is_callable( array( WC(), 'mailer' ) ) ) {
			return $options;
		}

		$mailer = WC()->mailer();
		if ( ! is_object( $mailer ) || ! method_exists( $mailer, 'get_emails' ) ) {
			return $options;
		}

		foreach ( (array) $mailer->get_emails() as $email ) {
			if ( ! $email instanceof \WC_Email || '' === (string) $email->id ) {
				continue;
			}

			$id = (string) $email->id;

			// EmailControl always lets these through, so offering them would be a no-op checkbox.
			if ( in_array( $id, EmailControl::NEVER_SUPPRESS, true ) ) {
				continue;
			}

			$title          = method_exists( $email, 'get_title' ) ? (string) $email->get_title() : $id;
			$options[ $id ] = sprintf( '%s (%s)', $title, $id );
		}

		return $options;
	}

	/**
	 * Helper text under the organization select.
	 */
	private function organization_description(): string {
		if ( ! $this->connection->is_connected() ) {
			return esc_html__( 'Najpierw połącz się z InPost, aby pobrać listę organizacji.', 'inpost-vonhalsky' );
		}

		$last = $this->orgs->last_refreshed_at();

		$refresh_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=inpost_vh_refresh_organizations' ),
			'inpost_vh_refresh_organizations'
		);

		$text = '<a class="button button-secondary" href="' . esc_url( $refresh_url ) . '">'
			. esc_html__( 'Odśwież listę organizacji', 'inpost-vonhalsky' ) . '</a>';

		if ( '' !== $last ) {
			$text .= ' <span class="description">' . sprintf(
				/* translators: %s: human-readable time difference, e.g. "5 minutes" */
				esc_html__( 'ostatnie odświeżenie: %s temu', 'inpost-vonhalsky' ),
				esc_html( human_time_diff( (int) strtotime( $last . ' UTC' ) ) )
			) . '</span>';
		}

		return $text;
	}

	/**
	 * The connection panel above the form.
	 *
	 * @param array<string, mixed> $status Connection status.
	 */
	private function render_connection_panel( array $status ): void {
		$connected = ! empty( $status['connected'] );

		$connect_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=inpost_vh_connect' ),
			'inpost_vh_connect'
		);

		$disconnect_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=inpost_vh_disconnect' ),
			'inpost_vh_disconnect'
		);

		echo '<div class="card" style="max-width:none;padding:1em 1.5em">';
		echo '<h2 style="margin-top:0">' . esc_html__( 'Stan połączenia', 'inpost-vonhalsky' ) . '</h2>';

		printf(
			'<p><span class="inpost-vh-pill inpost-vh-pill--%1$s">%2$s</span> %3$s</p>',
			esc_attr( $connected ? 'ok' : 'off' ),
			esc_html( $connected ? __( 'Połączono', 'inpost-vonhalsky' ) : __( 'Brak połączenia', 'inpost-vonhalsky' ) ),
			esc_html( (string) ( $status['message'] ?? '' ) )
		);

		if ( $connected && null !== ( $status['expires_in'] ?? null ) ) {
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: %d: seconds until the access token expires */
						__( 'Token dostępu wygasa za %d s (odświeżany automatycznie).', 'inpost-vonhalsky' ),
						(int) $status['expires_in']
					)
				)
			);
		}

		echo '<p>';

		if ( $connected ) {
			printf(
				'<a href="%s" class="button">%s</a> ',
				esc_url( $connect_url ),
				esc_html__( 'Połącz ponownie', 'inpost-vonhalsky' )
			);
			printf(
				'<a href="%s" class="button" onclick="return confirm(%s)">%s</a> ',
				esc_url( $disconnect_url ),
				esc_js( wp_json_encode( __( 'Rozłączyć integrację? Tokeny zostaną usunięte lokalnie.', 'inpost-vonhalsky' ) ) ),
				esc_html__( 'Rozłącz', 'inpost-vonhalsky' )
			);
		} else {
			printf(
				'<a href="%s" class="button button-primary" data-inpost-vh-connect="1">%s</a> ',
				esc_url( $connect_url ),
				esc_html__( 'Połącz z InPost', 'inpost-vonhalsky' )
			);
		}

		printf(
			'<button type="button" class="button" data-inpost-vh-test="connection">%s</button> ',
			esc_html__( 'Testuj połączenie', 'inpost-vonhalsky' )
		);
		printf(
			'<button type="button" class="button" data-inpost-vh-test="api">%s</button>',
			esc_html__( 'Testuj API', 'inpost-vonhalsky' )
		);

		echo '</p>';
		echo '<p class="description" id="inpost-vh-test-result" role="status" aria-live="polite"></p>';

		echo '<p class="description">' . esc_html__( 'Adres przekierowania do zgłoszenia w InPost:', 'inpost-vonhalsky' )
			. ' <code>' . esc_html( rest_url( 'inpost-vonhalsky/v1/oauth/callback' ) ) . '</code></p>';

		echo '<p class="description">' . esc_html__( 'Rozłączenie usuwa tokeny lokalnie — InPost nie udostępnia endpointu unieważniania autoryzacji.', 'inpost-vonhalsky' ) . '</p>';

		echo '</div>';
	}

	/**
	 * Warnings about the environment that would otherwise surface as confusing API failures.
	 */
	private function render_environment_warnings(): void {
		$warnings = array();

		if ( 'missing' === $this->sdk->flavour() ) {
			$warnings[] = __( 'SDK InPost nie jest zainstalowane. Uruchom <code>composer install</code> i <code>composer build</code> w katalogu wtyczki.', 'inpost-vonhalsky' );
		}

		if ( ! $this->scheduler->available() ) {
			$warnings[] = __( 'Action Scheduler jest niedostępny — zadania w tle nie będą działać.', 'inpost-vonhalsky' );
		}

		// The single most common cause of rejected offers, and it is invisible until the first send.
		if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			$warnings[] = __( 'Sklep działa na HTTP. InPost odrzuca oferty ze zdjęciami linkowanymi bez HTTPS — to najczęstsza przyczyna nieudanych publikacji. Włącz HTTPS albo ustaw alternatywny adres bazowy zdjęć poniżej.', 'inpost-vonhalsky' );
		}

		if ( defined( 'DISABLE_WP_CRON' ) && constant( 'DISABLE_WP_CRON' ) ) {
			$warnings[] = __( 'WP-Cron jest wyłączony. Upewnij się, że systemowy cron uruchamia <code>wp action-scheduler run</code>, w przeciwnym razie synchronizacje nie wystartują.', 'inpost-vonhalsky' );
		}

		if ( '' !== $this->settings->get_string( Settings::IMAGE_OVERRIDE_URL ) ) {
			$warnings[] = __( 'Tylko test — wszystkie oferty będą wysyłane ze zdjęciem zastępczym (ustawienie „Test: nadpisanie adresu zdjęć”). Wyłącz je w sklepie produkcyjnym.', 'inpost-vonhalsky' );
		}

		foreach ( $warnings as $warning ) {
			echo '<div class="notice notice-warning inline"><p>' . wp_kses_post( $warning ) . '</p></div>';
		}
	}

	/**
	 * Show the outcome of an OAuth redirect that fell back to a full page load.
	 */
	private function render_oauth_result_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of an outcome flag; no state changes here.
		$result = isset( $_GET['inpost_vh_oauth'] ) ? sanitize_key( wp_unslash( (string) $_GET['inpost_vh_oauth'] ) ) : '';
		$reason = isset( $_GET['inpost_vh_reason'] ) ? sanitize_key( wp_unslash( (string) $_GET['inpost_vh_reason'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $result ) {
			return;
		}

		if ( 'success' === $result ) {
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'Połączono z InPost.', 'inpost-vonhalsky' ) . '</p></div>';

			return;
		}

		$reasons = array(
			'provider_error'     => __( 'InPost przerwał autoryzację (możliwe anulowanie przez użytkownika).', 'inpost-vonhalsky' ),
			'missing_parameters' => __( 'Odpowiedź autoryzacji była niekompletna.', 'inpost-vonhalsky' ),
			'exchange_failed'    => __( 'Nie udało się wymienić kodu na token — sprawdź Client ID/Secret i zgłoszony adres przekierowania.', 'inpost-vonhalsky' ),
			'unexpected_error'   => __( 'Nieoczekiwany błąd podczas autoryzacji. Szczegóły w logach WooCommerce.', 'inpost-vonhalsky' ),
		);

		echo '<div class="notice notice-error is-dismissible"><p>'
			. esc_html( $reasons[ $reason ] ?? __( 'Autoryzacja nie została zakończona.', 'inpost-vonhalsky' ) )
			. '</p></div>';
	}
}
