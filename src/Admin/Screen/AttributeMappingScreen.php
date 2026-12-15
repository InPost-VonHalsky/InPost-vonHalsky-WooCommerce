<?php
/**
 * Attribute mapping screen (F06).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Api\ApiConnectionValidator;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Mapping\AttributeMappingRepository;
use Inpost\VonHalsky\Mapping\CategoryTreeReader;
use Inpost\VonHalsky\Mapping\DictionaryValueMatcher;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Mapping\ValueMapRepository;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Maps InPost attributes to WooCommerce product data, per category.
 *
 * Two views. The index lists categories worst-first — those with unmapped REQUIRED attributes at the top —
 * because that ordering is the merchant's actual work queue: an unmapped required attribute is what makes a
 * publication fail. The editor then handles one category at a time.
 *
 * The copy-from-category control matters more than it looks. Every clothing leaf wants the same colour and
 * size mapping, and there can be dozens of them; without copying, F06's stated goal of "minimising manual
 * work" is not met by the very screen meant to deliver it.
 */
final class AttributeMappingScreen {

	private const PER_PAGE = 20;

	/**
	 * Constructor.
	 *
	 * @param Settings                   $settings        Settings.
	 * @param AttributeMappingRepository $attributes      Attribute mappings.
	 * @param ShopAttributeProvider      $shop_attributes Shop data sources.
	 * @param CategoryTreeReader         $reader          Tree reader.
	 * @param ApiConnectionValidator     $validator       Readiness.
	 * @param ValueMapRepository|null    $value_map       Dictionary value mappings; a fresh one when omitted.
	 */
	public function __construct(
		private Settings $settings,
		private AttributeMappingRepository $attributes,
		private ShopAttributeProvider $shop_attributes,
		private CategoryTreeReader $reader,
		private ApiConnectionValidator $validator,
		?ValueMapRepository $value_map = null
	) {
		$this->value_map = $value_map ?? new ValueMapRepository();
	}

	/**
	 * Empty rows offered for values the shop cannot list (product fields) or that are not used yet.
	 */
	private const EXTRA_VALUE_ROWS = 3;

	/**
	 * Dictionary value mappings.
	 *
	 * @var ValueMapRepository
	 */
	private ValueMapRepository $value_map;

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
			'slug'       => Menu::PAGE_ATTRIBUTE_MAPPING,
			'title'      => __( 'Mapowanie atrybutów InPost', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Mapowanie atrybutów', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'order'      => 40,
		);

		return $pages;
	}

	/**
	 * Render.
	 */
	public function render(): void {
		Security::require_cap();

		echo '<div class="wrap inpost-vh-attribute-mapping">';
		echo '<h1>' . esc_html__( 'InPost — mapowanie atrybutów', 'inpost-vonhalsky' ) . '</h1>';

		$message = $this->validator->mapping_message();

		if ( '' !== $message ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div></div>';

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selection of which category to edit.
		$category_id = isset( $_GET['category'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['category'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selection of the attribute whose values to map.
		$values_of = isset( $_GET['values'] ) ? absint( wp_unslash( $_GET['values'] ) ) : 0;

		if ( '' !== $category_id && $values_of > 0 ) {
			$this->render_value_map( $category_id, $values_of );
		} elseif ( '' !== $category_id ) {
			$this->render_editor( $category_id );
		} else {
			$this->render_index();
		}

		echo '</div>';
	}

	/**
	 * The category list.
	 */
	private function render_index(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list state.
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
		$only   = isset( $_GET['incomplete'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_GET['incomplete'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$result = $this->attributes->paginate_categories(
			$this->settings->api_language(),
			array(
				'page'            => $page,
				'per_page'        => self::PER_PAGE,
				'search'          => $search,
				'only_incomplete' => $only,
			)
		);

		echo '<p class="description">'
			. esc_html__( 'Dobre mapowanie oznacza mniej pracy ręcznej przy każdej ofercie. Atrybuty wymagane bez mapowania blokują publikację.', 'inpost-vonhalsky' )
			. '</p>';

		// Filter bar.
		echo '<form method="get" style="margin:1em 0">';
		printf( '<input type="hidden" name="page" value="%s">', esc_attr( Menu::PAGE_ATTRIBUTE_MAPPING ) );
		printf(
			'<input type="search" name="s" value="%s" placeholder="%s"> ',
			esc_attr( $search ),
			esc_attr__( 'szukaj kategorii…', 'inpost-vonhalsky' )
		);
		printf(
			'<label style="margin-left:.5em"><input type="checkbox" name="incomplete" value="1" %s> %s</label> ',
			checked( $only, true, false ),
			esc_html__( 'tylko z brakującymi wymaganymi', 'inpost-vonhalsky' )
		);
		submit_button( __( 'Filtruj', 'inpost-vonhalsky' ), 'secondary', '', false );
		echo '</form>';

		if ( array() === $result['rows'] ) {
			echo '<p>' . esc_html__( 'Brak kategorii z atrybutami. Uruchom synchronizację atrybutów na stronie statusu.', 'inpost-vonhalsky' ) . '</p>';

			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		foreach (
			array(
				__( 'Kategoria', 'inpost-vonhalsky' ),
				__( 'Atrybuty', 'inpost-vonhalsky' ),
				__( 'Wymagane', 'inpost-vonhalsky' ),
				__( 'Zmapowane', 'inpost-vonhalsky' ),
				__( 'Stan', 'inpost-vonhalsky' ),
			) as $heading
		) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $result['rows'] as $row ) {
			$missing = (int) $row['missing_required'];

			$url = Menu::url(
				Menu::PAGE_ATTRIBUTE_MAPPING,
				array( 'category' => (string) $row['inpost_category_id'] )
			);

			echo '<tr>';
			printf(
				'<td><strong><a href="%s">%s</a></strong><div class="description">%s</div></td>',
				esc_url( $url ),
				esc_html( (string) $row['name'] ),
				esc_html( $this->reader->path( (int) $row['entity_id'] ) )
			);
			echo '<td>' . esc_html( number_format_i18n( (int) $row['attribute_count'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $row['required_count'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( (int) $row['mapped_count'] ) ) . '</td>';

			if ( $missing > 0 ) {
				printf(
					'<td><span class="inpost-vh-pill inpost-vh-pill--error">%s</span></td>',
					esc_html(
						sprintf(
							/* translators: %d: number of unmapped required attributes */
							_n( 'brakuje %d', 'brakuje %d', $missing, 'inpost-vonhalsky' ),
							$missing
						)
					)
				);
			} else {
				printf(
					'<td><span class="inpost-vh-pill inpost-vh-pill--ok">%s</span></td>',
					esc_html__( 'komplet', 'inpost-vonhalsky' )
				);
			}

			echo '</tr>';
		}

		echo '</tbody></table>';

		$this->render_pagination( $result['total'], $page );
	}

	/**
	 * The editor for one category.
	 *
	 * @param string $inpost_category_id InPost category id.
	 */
	private function render_editor( string $inpost_category_id ): void {
		$language   = $this->settings->api_language();
		$category   = $this->reader->find_by_inpost_id( $inpost_category_id, $language );
		$attributes = $this->attributes->for_category( $inpost_category_id, $language );

		printf(
			'<p><a href="%s">&larr; %s</a></p>',
			esc_url( Menu::url( Menu::PAGE_ATTRIBUTE_MAPPING ) ),
			esc_html__( 'wróć do listy kategorii', 'inpost-vonhalsky' )
		);

		if ( null === $category ) {
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'Nie znaleziono tej kategorii InPost.', 'inpost-vonhalsky' ) . '</p></div>';

			return;
		}

		printf(
			'<h2>%s</h2><p class="description">%s</p>',
			esc_html( (string) $category['name'] ),
			esc_html( $this->reader->path( (int) $category['entity_id'] ) )
		);

		if ( array() === $attributes ) {
			echo '<p>' . esc_html__( 'Ta kategoria nie ma atrybutów do zmapowania.', 'inpost-vonhalsky' ) . '</p>';

			return;
		}

		$options = $this->shop_attributes->options();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="inpost_vh_save_attribute_mapping">';
		printf( '<input type="hidden" name="inpost_category_id" value="%s">', esc_attr( $inpost_category_id ) );
		Security::nonce_field( 'inpost_vh_save_attribute_mapping' );

		echo '<table class="widefat striped"><thead><tr>';
		foreach (
			array(
				__( 'Atrybut InPost', 'inpost-vonhalsky' ),
				__( 'Typ', 'inpost-vonhalsky' ),
				__( 'Wymagany', 'inpost-vonhalsky' ),
				__( 'Pole produktu WooCommerce', 'inpost-vonhalsky' ),
			) as $heading
		) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $attributes as $attribute ) {
			$field_id = 'inpost-vh-attr-' . (int) $attribute['relation_id'];

			echo '<tr>';

			// Name + description + dictionary hint.
			echo '<td><label for="' . esc_attr( $field_id ) . '"><strong>'
				. esc_html( (string) $attribute['name'] ) . '</strong></label>';

			if ( '' !== (string) $attribute['description'] ) {
				echo '<div class="description">' . esc_html( (string) $attribute['description'] ) . '</div>';
			}

			if ( $attribute['has_dictionary'] ) {
				$sample = array_slice( $attribute['dictionary'], 0, 5 );
				$values = array_map( static fn( array $o ): string => (string) $o['value'], $sample );

				echo '<div class="description">' . esc_html(
					sprintf(
						/* translators: 1: sample of allowed values, 2: total number of options */
						__( 'Wartości słownikowe: %1$s… (%2$d opcji)', 'inpost-vonhalsky' ),
						implode( ', ', $values ),
						count( $attribute['dictionary'] )
					)
				) . '</div>';

				if ( $attribute['is_mapped'] ) {
					$this->render_coverage_link( $inpost_category_id, $attribute );
				}
			}

			echo '</td>';

			echo '<td>' . esc_html( (string) $attribute['type'] ) . '<br><span class="description">'
				. esc_html( (string) $attribute['expected_value'] ) . '</span></td>';

			if ( $attribute['required'] ) {
				printf(
					'<td><span class="inpost-vh-pill inpost-vh-pill--%s">%s</span></td>',
					$attribute['is_mapped'] ? 'ok' : 'error',
					esc_html__( 'tak', 'inpost-vonhalsky' )
				);
			} else {
				echo '<td><span class="description">' . esc_html__( 'nie', 'inpost-vonhalsky' ) . '</span></td>';
			}

			// The select.
			echo '<td>';
			printf(
				'<select name="mapping[%d]" id="%s">',
				(int) $attribute['relation_id'],
				esc_attr( $field_id )
			);

			printf(
				'<option value="" %s>%s</option>',
				selected( '', (string) $attribute['shop_attribute_key'], false ),
				esc_html__( '— nie zmapowano —', 'inpost-vonhalsky' )
			);

			$current = (string) $attribute['shop_attribute_key'];
			$found   = '' === $current;

			foreach ( $options as $group_label => $group_options ) {
				printf( '<optgroup label="%s">', esc_attr( (string) $group_label ) );

				foreach ( $group_options as $key => $label ) {
					if ( (string) $key === $current ) {
						$found = true;
					}

					printf(
						'<option value="%s" %s>%s</option>',
						esc_attr( (string) $key ),
						selected( (string) $key, $current, false ),
						esc_html( (string) $label )
					);
				}

				echo '</optgroup>';
			}

			// A free-text key (meta: or attr:) is not in the option list, so it needs its own entry or saving
			// the form would silently clear it.
			if ( ! $found ) {
				printf(
					'<optgroup label="%s"><option value="%s" selected>%s</option></optgroup>',
					esc_attr__( 'Wpisane ręcznie', 'inpost-vonhalsky' ),
					esc_attr( $current ),
					esc_html( $this->shop_attributes->label_for( $current ) )
				);
			}

			echo '</select></td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		submit_button( __( 'Zapisz mapowanie', 'inpost-vonhalsky' ) );
		echo '</form>';

		$this->render_copy_form( $inpost_category_id );
	}

	/**
	 * Link to the value mapping of a dictionary attribute, with how many shop values have an option.
	 *
	 * @param string               $inpost_category_id Category being edited.
	 * @param array<string, mixed> $attribute          Row from for_category().
	 */
	private function render_coverage_link( string $inpost_category_id, array $attribute ): void {
		$url  = Menu::url(
			Menu::PAGE_ATTRIBUTE_MAPPING,
			array(
				'category' => $inpost_category_id,
				'values'   => (int) $attribute['attribute_id'],
			)
		);
		$list = $this->shop_attributes->distinct_values( (string) $attribute['shop_attribute_key'] );

		if ( ! $list['listable'] ) {
			printf( '<div><a href="%s">%s</a></div>', esc_url( $url ), esc_html__( 'Mapuj wartości na słownik', 'inpost-vonhalsky' ) );

			return;
		}

		$language = $this->settings->api_language();
		$matched  = 0;

		foreach ( $list['values'] as $value ) {
			if ( null !== $this->attributes->match_value( (int) $attribute['attribute_id'], $value, $language ) ) {
				++$matched;
			}
		}

		$total = count( $list['values'] );

		printf(
			'<div><a href="%s">%s</a> <span class="inpost-vh-pill inpost-vh-pill--%s">%s</span></div>',
			esc_url( $url ),
			esc_html__( 'Mapuj wartości na słownik', 'inpost-vonhalsky' ),
			$matched === $total ? 'ok' : 'warning',
			esc_html(
				sprintf(
					/* translators: 1: values with an option, 2: values in the shop */
					__( '%1$d/%2$d dopasowanych', 'inpost-vonhalsky' ),
					$matched,
					$total
				)
			)
		);
	}

	/**
	 * Shop values of one dictionary attribute, each with its option: matched automatically, set by the
	 * merchant, or missing (GOKINT-1138).
	 *
	 * @param string $inpost_category_id Category the merchant came from.
	 * @param int    $attribute_id       Local attribute id.
	 */
	private function render_value_map( string $inpost_category_id, int $attribute_id ): void {
		$language   = $this->settings->api_language();
		$back       = Menu::url( Menu::PAGE_ATTRIBUTE_MAPPING, array( 'category' => $inpost_category_id ) );
		$definition = null;

		foreach ( $this->attributes->for_category( $inpost_category_id, $language ) as $candidate ) {
			if ( (int) $candidate['attribute_id'] === $attribute_id ) {
				$definition = $candidate;
				break;
			}
		}

		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( $back ), esc_html__( 'wróć do mapowania atrybutów kategorii', 'inpost-vonhalsky' ) );

		if ( null === $definition || ! $definition['has_dictionary'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Ten atrybut nie ma słownika InPost w tej kategorii.', 'inpost-vonhalsky' ) . '</p></div>';

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$only_unmatched = isset( $_GET['unmatched'] ) && '1' === sanitize_key( wp_unslash( (string) $_GET['unmatched'] ) );
		$key            = (string) $definition['shop_attribute_key'];
		$list           = $this->shop_attributes->distinct_values( $key );
		$manual         = array();

		foreach ( $this->value_map->rows( $attribute_id ) as $row ) {
			$manual[ (string) $row['shop_value_key'] ] = (string) $row['shop_value'];
		}

		// The shop's values, plus values mapped earlier that the shop no longer lists.
		$values = array();

		foreach ( array_merge( $list['values'], array_values( $manual ) ) as $value ) {
			$values[ DictionaryValueMatcher::normalize( $value ) ] = $value;
		}

		$rows    = array();
		$matched = 0;

		foreach ( $values as $normalized => $value ) {
			$match = $this->attributes->match_value( $attribute_id, $value, $language );

			if ( null !== $match ) {
				++$matched;
			}

			if ( $only_unmatched && null !== $match ) {
				continue;
			}

			$rows[] = array(
				'value'  => $value,
				'match'  => $match,
				'manual' => isset( $manual[ $normalized ] ),
			);
		}

		printf(
			'<h2>%s</h2><p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: attribute name */
					__( 'Wartości słownikowe: %s', 'inpost-vonhalsky' ),
					(string) $definition['name']
				)
			),
			esc_html(
				sprintf(
					/* translators: 1: shop field, 2: values with an option, 3: values */
					__( 'Wartości z pola „%1$s”: %2$d z %3$d ma odpowiednik w słowniku InPost. Wartość bez odpowiednika nie jest wysyłana, a dla atrybutu wymaganego blokuje ofertę. Mapowanie dotyczy tego atrybutu we wszystkich kategoriach.', 'inpost-vonhalsky' ),
					(string) $definition['shop_attribute_label'],
					$matched,
					count( $values )
				)
			)
		);

		if ( ! $list['listable'] ) {
			echo '<p class="description">' . esc_html__( 'To pole produktu ma inną wartość w każdym produkcie, więc nie da się wypisać jego wartości. Wpisz wartości do zmapowania w pustych wierszach.', 'inpost-vonhalsky' ) . '</p>';
		} elseif ( $list['truncated'] ) {
			echo '<p class="description">' . esc_html__( 'Pokazano pierwsze 500 wartości. Pozostałe wpisz w pustych wierszach.', 'inpost-vonhalsky' ) . '</p>';
		}

		$filter_url = Menu::url(
			Menu::PAGE_ATTRIBUTE_MAPPING,
			array_merge(
				array(
					'category' => $inpost_category_id,
					'values'   => $attribute_id,
				),
				$only_unmatched ? array() : array( 'unmatched' => '1' )
			)
		);

		printf(
			'<p><a href="%s">%s</a></p>',
			esc_url( $filter_url ),
			$only_unmatched ? esc_html__( 'Pokaż wszystkie wartości', 'inpost-vonhalsky' ) : esc_html__( 'Pokaż tylko niedopasowane', 'inpost-vonhalsky' )
		);

		$options = (array) $definition['dictionary'];

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="inpost_vh_save_value_map">';
		printf( '<input type="hidden" name="inpost_category_id" value="%s">', esc_attr( $inpost_category_id ) );
		printf( '<input type="hidden" name="attribute_id" value="%d">', (int) $attribute_id );
		Security::nonce_field( 'inpost_vh_save_value_map' );

		echo '<table class="widefat striped inpost-vh-value-map"><thead><tr>';
		foreach ( array( __( 'Wartość w sklepie', 'inpost-vonhalsky' ), __( 'Dopasowanie', 'inpost-vonhalsky' ), __( 'Opcja słownika InPost', 'inpost-vonhalsky' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$index = 0;

		foreach ( $rows as $row ) {
			$match = $row['match'];

			if ( $row['manual'] && null !== $match && DictionaryValueMatcher::MATCH_MANUAL === $match['how'] ) {
				$state = array( 'ok', __( 'ustawione ręcznie', 'inpost-vonhalsky' ) );
			} elseif ( null !== $match ) {
				$state = array( 'ok', __( 'automatycznie', 'inpost-vonhalsky' ) );
			} else {
				$state = array( 'error', __( 'brak odpowiednika', 'inpost-vonhalsky' ) );
			}

			echo '<tr><td>' . esc_html( $row['value'] );
			printf( '<input type="hidden" name="value_map[%d][shop]" value="%s">', (int) $index, esc_attr( $row['value'] ) );
			printf( '</td><td><span class="inpost-vh-pill inpost-vh-pill--%s">%s</span>', esc_attr( $state[0] ), esc_html( $state[1] ) );

			if ( null !== $match && DictionaryValueMatcher::MATCH_AUTO === $match['how'] ) {
				echo ' <span class="description">' . esc_html( $match['label'] ) . '</span>';
			}

			echo '</td><td>';
			$this->render_option_select( 'value_map[' . $index . '][option]', $options, $row['manual'] && null !== $match ? $match['option_id'] : '' );
			echo '</td></tr>';

			++$index;
		}

		for ( $extra = 0; $extra < self::EXTRA_VALUE_ROWS; $extra++ ) {
			printf(
				'<tr><td><input type="text" name="value_map[%d][shop]" class="regular-text" placeholder="%s"></td><td></td><td>',
				(int) $index,
				esc_attr__( 'inna wartość ze sklepu', 'inpost-vonhalsky' )
			);
			$this->render_option_select( 'value_map[' . $index . '][option]', $options, '' );
			echo '</td></tr>';

			++$index;
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( '„— automatycznie —” zostawia dopasowanie po nazwie (bez wielkości liter i polskich znaków); wybór opcji ustawia mapowanie ręczne.', 'inpost-vonhalsky' ) . '</p>';

		submit_button( __( 'Zapisz mapowanie wartości', 'inpost-vonhalsky' ) );
		echo '</form>';
	}

	/**
	 * A select of dictionary options with an "automatic" entry.
	 *
	 * @param string                                            $name     Field name.
	 * @param array<int, array{option_id:string, value:string}> $options  Options.
	 * @param string                                            $selected Selected option id, '' for automatic.
	 */
	private function render_option_select( string $name, array $options, string $selected ): void {
		printf( '<select name="%s">', esc_attr( $name ) );
		printf( '<option value="">%s</option>', esc_html__( '— automatycznie —', 'inpost-vonhalsky' ) );

		foreach ( $options as $option ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( (string) $option['option_id'] ),
				selected( (string) $option['option_id'], $selected, false ),
				esc_html( (string) $option['value'] )
			);
		}

		echo '</select>';
	}

	/**
	 * The copy-from-another-category form.
	 *
	 * @param string $to_category InPost category id being edited.
	 */
	private function render_copy_form( string $to_category ): void {
		$language = $this->settings->api_language();

		// Only categories that actually have mappings are worth offering as a source.
		$candidates = $this->attributes->paginate_categories(
			$language,
			array(
				'per_page' => 200,
				'page'     => 1,
			)
		);

		$sources = array_filter(
			$candidates['rows'],
			static fn( array $row ): bool =>
				(string) $row['inpost_category_id'] !== $to_category && (int) $row['mapped_count'] > 0
		);

		if ( array() === $sources ) {
			return;
		}

		echo '<div class="card" style="max-width:none;padding:1em 1.5em;margin-top:1.5em">';
		echo '<h3 style="margin-top:0">' . esc_html__( 'Skopiuj mapowanie z innej kategorii', 'inpost-vonhalsky' ) . '</h3>';
		echo '<p class="description">'
			. esc_html__( 'Kopiowane są atrybuty wspólne dla obu kategorii: ten sam atrybut InPost albo atrybut o tej samej nazwie i typie.', 'inpost-vonhalsky' )
			. '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="inpost_vh_copy_attribute_mapping">';
		printf( '<input type="hidden" name="to_category" value="%s">', esc_attr( $to_category ) );
		Security::nonce_field( 'inpost_vh_copy_attribute_mapping' );

		echo '<select name="from_category">';
		foreach ( $sources as $row ) {
			printf(
				'<option value="%s">%s (%s)</option>',
				esc_attr( (string) $row['inpost_category_id'] ),
				esc_html( (string) $row['name'] ),
				esc_html(
					sprintf(
						/* translators: %d: number of mapped attributes */
						_n( '%d zmapowany', '%d zmapowanych', (int) $row['mapped_count'], 'inpost-vonhalsky' ),
						(int) $row['mapped_count']
					)
				)
			);
		}
		echo '</select> ';

		printf(
			'<label style="margin-left:.5em"><input type="checkbox" name="overwrite" value="1"> %s</label> ',
			esc_html__( 'nadpisz istniejące', 'inpost-vonhalsky' )
		);

		submit_button( __( 'Skopiuj', 'inpost-vonhalsky' ), 'secondary', '', false );
		echo '</form></div>';
	}

	/**
	 * Simple pager.
	 *
	 * @param int $total Total rows.
	 * @param int $page  Current page.
	 */
	private function render_pagination( int $total, int $page ): void {
		$pages = (int) ceil( $total / self::PER_PAGE );

		if ( $pages <= 1 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => $page,
				'total'     => $pages,
				'type'      => 'plain',
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
			)
		);

		if ( is_string( $links ) && '' !== $links ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
		}
	}
}
