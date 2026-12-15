<?php
/**
 * Organization picker labels.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Organization;

defined( 'ABSPATH' ) || exit;

/**
 * Turns organization rows into the id => label map the settings picker renders.
 *
 * Extracted from OrganizationService so the one rule the offer commits to — "an organization the account
 * has lost access to stays visible and explicitly marked, it is never silently swapped for another one" —
 * can be asserted without WordPress, wpdb or an InPost account. The rule has two halves and both are easy
 * to break by accident:
 *
 *   1. the selected id must survive even when the active listing no longer contains it (otherwise saving
 *      the settings form posts whatever option happens to be first and the integration quietly starts
 *      publishing to a different organization);
 *   2. the entry must be labelled, not just present, or the merchant has no way of knowing that the
 *      selection is dead.
 *
 * Pure and static: no WordPress, no database, no HTTP. Translated strings are passed in by the caller so
 * this class never reaches for __().
 */
final class OrganizationOptions {

	/**
	 * How much of the id is shown next to the name to disambiguate same-named organizations.
	 */
	private const ID_PREFIX_LENGTH = 8;

	/**
	 * Build the picker options.
	 *
	 * @param array<int, array<string, mixed>> $active_rows        Rows of currently active organizations.
	 * @param string                           $selected           Currently selected organization id, '' when none.
	 * @param array<string, mixed>|null        $selected_row       Locally known row for $selected, used only when it
	 *                                                             is absent from $active_rows. Null when even the
	 *                                                             local table no longer knows the organization.
	 * @param string                           $lost_access_format sprintf() format for the lost-access label; takes
	 *                                                             the organization name, or the id when unnamed.
	 *
	 * @return array<string, string> id => label.
	 */
	public static function build(
		array $active_rows,
		string $selected = '',
		?array $selected_row = null,
		string $lost_access_format = '%s'
	): array {
		$options = array();

		foreach ( $active_rows as $row ) {
			$id = (string) ( $row['organization_id'] ?? '' );

			if ( '' === $id ) {
				continue;
			}

			$options[ $id ] = self::label( $id, (string) ( $row['name'] ?? '' ) );
		}

		// Rebuilt from the source rows on every call, so the marker cannot accumulate across requests, and
		// an organization that reappears in the listing loses the marker without any cleanup step.
		if ( '' !== $selected && ! isset( $options[ $selected ] ) ) {
			$name = null !== $selected_row ? (string) ( $selected_row['name'] ?? '' ) : '';

			$options[ $selected ] = sprintf( $lost_access_format, '' !== $name ? $name : $selected );
		}

		return $options;
	}

	/**
	 * Whether the listing contains the given organization.
	 *
	 * The diagnostics use this to report exactly the condition the picker reacts to, so the status screen
	 * and the dropdown can never disagree about whether access is still there.
	 *
	 * @param array<int, array<string, mixed>> $rows            Organization rows.
	 * @param string                           $organization_id Organization id.
	 */
	public static function contains( array $rows, string $organization_id ): bool {
		if ( '' === $organization_id ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( (string) ( $row['organization_id'] ?? '' ) === $organization_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Label for one reachable organization.
	 *
	 * An unnamed organization falls back to the bare id: a blank entry would be unpickable, and the id is
	 * what support asks for anyway.
	 *
	 * @param string $organization_id Organization id.
	 * @param string $name            Organization name, possibly empty.
	 */
	public static function label( string $organization_id, string $name ): string {
		return '' !== $name
			? sprintf( '%s (%s…)', $name, substr( $organization_id, 0, self::ID_PREFIX_LENGTH ) )
			: $organization_id;
	}
}
