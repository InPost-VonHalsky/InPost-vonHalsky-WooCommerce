<?php
/**
 * Bulk attribute edit screen (GOKINT-1137).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Admin\Screen;

use Inpost\VonHalsky\Admin\Menu;
use Inpost\VonHalsky\Mapping\ShopAttributeProvider;
use Inpost\VonHalsky\Offer\BulkAttributeEditService;
use Inpost\VonHalsky\Support\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Edit attributes of the offers ticked on the offers list: pick attributes and operations, preview, apply.
 *
 * Reached through the "Edit attributes" bulk action, which stores the ticked offer ids under a token
 * (selection()). The preview posts back to this page; "Apply" posts to admin-post.php
 * (Admin\Post\BulkAttributeActions).
 */
final class BulkAttributeScreen {

	/**
	 * Transient prefix of a selection, followed by the user id and the token.
	 */
	public const SELECTION_TRANSIENT = 'inpost_vh_bulk_attr_';

	/**
	 * Constructor.
	 *
	 * @param BulkAttributeEditService $service         Bulk edit.
	 * @param ShopAttributeProvider    $shop_attributes Shop sources.
	 */
	public function __construct(
		private BulkAttributeEditService $service,
		private ShopAttributeProvider $shop_attributes
	) {}

	/**
	 * Register.
	 */
	public function register(): void {
		add_filter( 'inpost_vh_admin_pages', array( $this, 'declare_page' ) );
	}

	/**
	 * Declare the hidden page.
	 *
	 * @param array<int, array<string, mixed>> $pages Pages.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function declare_page( array $pages ): array {
		$pages[] = array(
			'slug'       => Menu::PAGE_BULK_ATTRIBUTES,
			'title'      => __( 'Edycja atrybutów ofert', 'inpost-vonhalsky' ),
			'menu_title' => __( 'Edycja atrybutów', 'inpost-vonhalsky' ),
			'capability' => Security::CAP,
			'callback'   => array( $this, 'render' ),
			'hidden'     => true,
			'order'      => 12,
		);

		return $pages;
	}

	/**
	 * Store a selection of offers for the current user.
	 *
	 * @param int[] $offer_ids Offer ids.
	 *
	 * @return string Token for the page URL.
	 */
	public static function store_selection( array $offer_ids ): string {
		$token = wp_generate_password( 12, false );

		set_transient( self::SELECTION_TRANSIENT . get_current_user_id() . '_' . $token, array_values( array_map( 'intval', $offer_ids ) ), HOUR_IN_SECONDS );

		return $token;
	}

	/**
	 * The current user's selection behind a token.
	 *
	 * @param string $token Token.
	 *
	 * @return int[]|null Null when the selection expired or belongs to someone else.
	 */
	public static function selection( string $token ): ?array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9]{12}$/', $token ) ) {
			return null;
		}

		$ids = get_transient( self::SELECTION_TRANSIENT . get_current_user_id() . '_' . $token );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : null;
	}

	/**
	 * Changes from the submitted form rows.
	 *
	 * @param mixed $rows Raw $_POST['ops'].
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function changes_from_post( mixed $rows ): array {
		$changes = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) || empty( $row['enabled'] ) ) {
				continue;
			}

			$values = $row['values'] ?? array();

			$changes[] = array(
				'key'    => sanitize_text_field( (string) ( $row['key'] ?? '' ) ),
				'op'     => sanitize_key( (string) ( $row['op'] ?? '' ) ),
				'values' => array_map( 'sanitize_text_field', array_map( 'strval', is_array( $values ) ? $values : array( $values ) ) ),
				'source' => sanitize_text_field( (string) ( $row['source'] ?? '' ) ),
			);
		}

		return $changes;
	}

	/**
	 * Render.
	 */
	public function render(): void {
		Security::require_cap();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token only reads the user's own selection.
		$token     = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['token'] ) ) : '';
		$offer_ids = self::selection( $token );
		$back      = Menu::url( Menu::PAGE_OFFERS );

		echo '<div class="wrap inpost-vh-bulk-attributes">';
		echo '<h1>' . esc_html__( 'Edycja atrybutów zaznaczonych ofert', 'inpost-vonhalsky' ) . '</h1>';
		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( $back ), esc_html__( 'wróć do listy ofert', 'inpost-vonhalsky' ) );

		if ( null === $offer_ids ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Zaznaczenie wygasło. Zaznacz oferty na liście ofert i wybierz „Edytuj atrybuty” ponownie.', 'inpost-vonhalsky' ) . '</p></div></div>';

			return;
		}

		$collected = $this->service->collect( $offer_ids );
		$changes   = array();
		$plan      = null;

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified right below before anything is read.
		if ( isset( $_POST['inpost_vh_preview'] ) ) {
			Security::verify_nonce( 'inpost_vh_bulk_attributes_preview' );
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- changes_from_post() sanitizes every field.
			$changes = $this->service->clean_changes( self::changes_from_post( wp_unslash( $_POST['ops'] ?? array() ) ) );
			$plan    = $this->service->plan( $offer_ids, $changes );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		printf(
			'<p>%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: offers, 2: maximum offers, 3: maximum attributes */
					__( 'Zaznaczone oferty: %1$d (maks. %2$d). Wybierz do %3$d atrybutów i operację dla każdego. Atrybut o tej samej nazwie w kilku kategoriach jest edytowany we wszystkich.', 'inpost-vonhalsky' ),
					$collected['offers'],
					BulkAttributeEditService::MAX_OFFERS,
					BulkAttributeEditService::MAX_CHANGES
				)
			)
		);

		if ( array() === $collected['groups'] ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Zaznaczone oferty nie mają kategorii z atrybutami.', 'inpost-vonhalsky' ) . '</p></div></div>';

			return;
		}

		$this->render_form( $token, $collected['groups'], $changes );

		if ( null !== $plan ) {
			$this->render_plan( $token, $plan, $changes );
		}

		echo '</div>';
	}

	/**
	 * The attribute picker.
	 *
	 * @param string                              $token   Selection token.
	 * @param array<string, array<string, mixed>> $groups  Groups from collect().
	 * @param array<int, array<string, mixed>>    $changes Changes being previewed, to keep the form filled.
	 */
	private function render_form( string $token, array $groups, array $changes ): void {
		$chosen = array_column( $changes, null, 'key' );
		$labels = array(
			BulkAttributeEditService::OP_SET     => __( 'Ustaw wartość', 'inpost-vonhalsky' ),
			BulkAttributeEditService::OP_CLEAR   => __( 'Wyczyść', 'inpost-vonhalsky' ),
			BulkAttributeEditService::OP_RESTORE => __( 'Przywróć z produktu', 'inpost-vonhalsky' ),
			BulkAttributeEditService::OP_MAP     => __( 'Zmapuj na pole WooCommerce', 'inpost-vonhalsky' ),
		);

		printf( '<form method="post" action="%s">', esc_url( Menu::url( Menu::PAGE_BULK_ATTRIBUTES, array( 'token' => $token ) ) ) );
		Security::nonce_field( 'inpost_vh_bulk_attributes_preview' );

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( '', __( 'Atrybut InPost', 'inpost-vonhalsky' ), __( 'Operacja', 'inpost-vonhalsky' ), __( 'Wartość / pole WooCommerce', 'inpost-vonhalsky' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		$index = 0;

		foreach ( $groups as $key => $group ) {
			$current = $chosen[ $key ] ?? null;
			$name    = 'ops[' . $index . ']';
			$id      = 'inpost-vh-bulk-attr-' . $index;

			echo '<tr>';
			printf(
				'<td><input type="checkbox" name="%1$s[enabled]" id="%2$s" value="1" %3$s><input type="hidden" name="%1$s[key]" value="%4$s"></td>',
				esc_attr( $name ),
				esc_attr( $id ),
				checked( null !== $current, true, false ),
				esc_attr( (string) $key )
			);

			printf(
				'<td><label for="%s"><strong>%s</strong></label>%s<div class="description">%s</div></td>',
				esc_attr( $id ),
				esc_html( (string) $group['name'] ),
				$group['required'] ? ' <span class="inpost-vh-pill inpost-vh-pill--warning">' . esc_html__( 'wymagany', 'inpost-vonhalsky' ) . '</span>' : '',
				esc_html(
					sprintf(
						/* translators: 1: type, 2: categories, 3: offers, 4: mapped shop field */
						__( '%1$s · kategorie: %2$d · oferty: %3$d · pole: %4$s', 'inpost-vonhalsky' ),
						(string) $group['type'],
						count( (array) $group['categories'] ),
						(int) $group['offers'],
						null === $group['source'] ? __( 'różne', 'inpost-vonhalsky' ) : ( '' === $group['source'] ? __( 'brak', 'inpost-vonhalsky' ) : $this->shop_attributes->label_for( (string) $group['source'] ) )
					)
				)
			);

			printf( '<td><select name="%s[op]">', esc_attr( $name ) );
			foreach ( $labels as $op => $label ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( $op ), selected( (string) ( $current['op'] ?? '' ), $op, false ), esc_html( $label ) );
			}
			echo '</select></td><td>';

			$this->render_value_field( $name, $group, (array) ( $current['values'] ?? array() ) );
			$this->render_source_field( $name, (string) ( $current['source'] ?? ( $group['source'] ?? '' ) ) );

			echo '</td></tr>';
			++$index;
		}

		echo '</tbody></table>';
		submit_button( __( 'Podgląd zmian', 'inpost-vonhalsky' ), 'secondary', 'inpost_vh_preview' );
		echo '</form>';
	}

	/**
	 * The value field: dictionary options, or free text.
	 *
	 * @param string               $name   Field name prefix.
	 * @param array<string, mixed> $group  Group.
	 * @param string[]             $values Values entered.
	 */
	private function render_value_field( string $name, array $group, array $values ): void {
		$options = (array) $group['options'];

		if ( array() !== $options ) {
			printf(
				'<select name="%s[values][]" %s aria-label="%s">',
				esc_attr( $name ),
				$group['multi'] ? 'multiple size="4"' : '',
				esc_attr__( 'Wartość', 'inpost-vonhalsky' )
			);

			if ( ! $group['multi'] ) {
				echo '<option value="">' . esc_html__( '— wybierz —', 'inpost-vonhalsky' ) . '</option>';
			}

			foreach ( $options as $option ) {
				printf( '<option value="%1$s" %2$s>%1$s</option>', esc_attr( (string) $option ), selected( in_array( (string) $option, $values, true ), true, false ) );
			}

			echo '</select>';

			return;
		}

		printf(
			'<input type="text" name="%s[values][]" class="regular-text" value="%s" aria-label="%s">',
			esc_attr( $name ),
			esc_attr( (string) ( $values[0] ?? '' ) ),
			esc_attr__( 'Wartość', 'inpost-vonhalsky' )
		);
	}

	/**
	 * The WooCommerce source field, used by "map".
	 *
	 * @param string $name    Field name prefix.
	 * @param string $current Selected key.
	 */
	private function render_source_field( string $name, string $current ): void {
		printf( '<br><select name="%s[source]" aria-label="%s">', esc_attr( $name ), esc_attr__( 'Pole WooCommerce (dla mapowania)', 'inpost-vonhalsky' ) );
		echo '<option value="">' . esc_html__( '— pole WooCommerce (dla mapowania) —', 'inpost-vonhalsky' ) . '</option>';

		foreach ( $this->shop_attributes->options() as $group_label => $options ) {
			printf( '<optgroup label="%s">', esc_attr( (string) $group_label ) );

			foreach ( $options as $key => $label ) {
				printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $key ), selected( (string) $key, $current, false ), esc_html( (string) $label ) );
			}

			echo '</optgroup>';
		}

		echo '</select>';
	}

	/**
	 * The preview and the apply button.
	 *
	 * @param string                           $token   Selection token.
	 * @param array<string, mixed>             $plan    Plan.
	 * @param array<int, array<string, mixed>> $changes Changes.
	 */
	private function render_plan( string $token, array $plan, array $changes ): void {
		echo '<h2>' . esc_html__( 'Podgląd', 'inpost-vonhalsky' ) . '</h2>';

		if ( array() === $changes ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Zaznacz co najmniej jeden atrybut i podaj wartość (dla „Ustaw wartość”) albo pole (dla mapowania).', 'inpost-vonhalsky' ) . '</p></div>';

			return;
		}

		if ( array() !== $plan['mappings'] ) {
			echo '<h3>' . esc_html__( 'Zmiany mapowania kategorii (dotyczą też innych i przyszłych ofert)', 'inpost-vonhalsky' ) . '</h3><ul class="ul-disc">';

			foreach ( $plan['mappings'] as $mapping ) {
				printf(
					'<li>%s</li>',
					esc_html(
						sprintf(
							/* translators: 1: category name, 2: attribute, 3: old field, 4: new field */
							__( '%1$s · %2$s: %3$s → %4$s', 'inpost-vonhalsky' ),
							$mapping['category'],
							$mapping['attribute'],
							'' !== $mapping['from'] ? $mapping['from'] : '—',
							$mapping['to']
						)
					)
				);
			}

			echo '</ul>';
		}

		$states = array(
			BulkAttributeEditService::RESULT_CHANGE => array( 'ok', __( 'zmiana', 'inpost-vonhalsky' ) ),
			BulkAttributeEditService::RESULT_SAME   => array( 'off', __( 'bez zmian', 'inpost-vonhalsky' ) ),
			BulkAttributeEditService::RESULT_SKIP   => array( 'error', __( 'pominięta', 'inpost-vonhalsky' ) ),
		);

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Oferta', 'inpost-vonhalsky' ), __( 'Atrybut', 'inpost-vonhalsky' ), __( 'Teraz', 'inpost-vonhalsky' ), __( 'Po zmianie', 'inpost-vonhalsky' ), __( 'Wynik', 'inpost-vonhalsky' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $plan['rows'] as $row ) {
			$state = $states[ $row['result'] ];

			printf(
				'<tr><td>#%d %s</td><td>%s</td><td>%s</td><td>%s</td><td><span class="inpost-vh-pill inpost-vh-pill--%s">%s</span> %s</td></tr>',
				(int) $row['offer_id'],
				esc_html( (string) $row['offer'] ),
				esc_html( (string) $row['attribute'] ),
				esc_html( array() !== $row['before'] ? implode( ', ', $row['before'] ) : '—' ),
				esc_html( BulkAttributeEditService::RESULT_SKIP === $row['result'] ? '' : ( array() !== $row['after'] ? implode( ', ', $row['after'] ) : '—' ) ),
				esc_attr( $state[0] ),
				esc_html( $state[1] ),
				esc_html( (string) $row['reason'] )
			);
		}

		echo '</tbody></table>';

		$can_apply = $plan['changes'] > 0 || array() !== $plan['mappings'];

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="inpost_vh_bulk_attributes_apply">';
		printf( '<input type="hidden" name="token" value="%s">', esc_attr( $token ) );
		printf( '<input type="hidden" name="changes" value="%s">', esc_attr( (string) wp_json_encode( $changes ) ) );
		Security::nonce_field( 'inpost_vh_bulk_attributes_apply' );
		printf(
			'<p><button type="submit" class="button button-primary" %s onclick="return window.confirm(%s);">%s</button> %s</p>',
			disabled( $can_apply, false, false ),
			esc_attr( (string) wp_json_encode( __( 'Zastosować zmiany do zaznaczonych ofert?', 'inpost-vonhalsky' ) ) ),
			esc_html(
				sprintf(
					/* translators: %d: changes */
					__( 'Zastosuj (%d zmian)', 'inpost-vonhalsky' ),
					(int) $plan['changes']
				)
			),
			$can_apply ? '' : esc_html__( 'Podgląd nie zawiera żadnej zmiany.', 'inpost-vonhalsky' )
		);
		echo '</form>';
	}
}
