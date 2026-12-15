<?php
/**
 * Organization payload normalisation.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Organization;

use Inpost\VonHalsky\Support\ModelData;

defined( 'ABSPATH' ) || exit;

/**
 * Turns whatever /organizations returned into canonical rows.
 *
 * The endpoint is not in the SDK and its response shape is not stable. Magento defends against four
 * shapes; two more exist:
 *
 *   1. a bare list                     [ {...}, {...} ]
 *   2. { "data": [ ... ] }
 *   3. { "organizations": [ ... ] }
 *   4. a single object                 { "id": "...", "name": "..." }
 *   5. a single wrapped object         { "data": { "id": "..." } }   <- Magento's getOrganizationById()
 *                                                                      reads only $data['data']['name'],
 *                                                                      so a bare single object (4)
 *                                                                      silently returns null
 *   6. anything else                   -> [] plus a warning naming the top-level keys
 *
 * Pure and static: no WordPress, no database, no HTTP. This is the class the unit tests hammer, because
 * shape-guessing is where silent data loss hides.
 */
final class OrganizationNormalizer {

	/**
	 * Normalise a list response.
	 *
	 * @param mixed $decoded Decoded JSON.
	 *
	 * @return array<int, array{organization_id:string, name:string, type:string, status:string, is_active:bool}>
	 */
	public static function normalize_list( mixed $decoded ): array {
		$candidates = self::extract_candidates( $decoded );
		$rows       = array();

		foreach ( $candidates as $candidate ) {
			$row = self::normalize_one( $candidate );
			if ( null !== $row ) {
				$rows[ $row['organization_id'] ] = $row;
			}
		}

		return array_values( $rows );
	}

	/**
	 * Normalise a single organization.
	 *
	 * @param mixed  $decoded     Decoded JSON, possibly wrapped in a `data` envelope.
	 * @param string $fallback_id Id to use when the payload omits it (e.g. a by-id fetch).
	 *
	 * @return array{organization_id:string, name:string, type:string, status:string, is_active:bool}|null
	 */
	public static function normalize_one( mixed $decoded, string $fallback_id = '' ): ?array {
		$data = self::to_array( $decoded );

		if ( array() === $data ) {
			return null;
		}

		// Shape 5: a single object wrapped in `data`. Unwrap only when it is not itself a list.
		if ( isset( $data['data'] ) && is_array( $data['data'] ) && ! isset( $data['data'][0] ) ) {
			$data = $data['data'];
		}

		$id = self::first_string( $data, array( 'organization_id', 'organizationId', 'id', 'uuid' ) );

		if ( '' === $id ) {
			$id = $fallback_id;
		}

		if ( '' === $id ) {
			return null;
		}

		$name = self::first_string( $data, array( 'name', 'organizationName', 'displayName', 'title', 'companyName' ) );

		if ( '' === $name ) {
			/* translators: %s: organization identifier */
			$name = sprintf( __( 'Organizacja %s', 'inpost-vonhalsky' ), $id );
		}

		$status = self::first_string( $data, array( 'status', 'state' ) );
		$type   = self::first_string( $data, array( 'type', 'organizationType', 'kind' ) );

		return array(
			'organization_id' => $id,
			'name'            => $name,
			'type'            => $type,
			'status'          => $status,
			'is_active'       => self::is_active( $status ),
		);
	}

	/**
	 * The top-level keys of a payload, for a diagnostic log line.
	 *
	 * Never log the payload itself: organizations carry company identifiers.
	 *
	 * @param mixed $decoded Decoded JSON.
	 *
	 * @return string[]
	 */
	public static function describe_shape( mixed $decoded ): array {
		if ( is_array( $decoded ) ) {
			return array_map( 'strval', array_slice( array_keys( $decoded ), 0, 10 ) );
		}

		return array( gettype( $decoded ) );
	}

	/**
	 * Pull the list of organization-ish entries out of a response.
	 *
	 * @param mixed $decoded Decoded JSON.
	 *
	 * @return array<int, mixed>
	 */
	private static function extract_candidates( mixed $decoded ): array {
		$data = self::to_array( $decoded );

		if ( array() === $data ) {
			return array();
		}

		// Shape 1: a bare list.
		if ( isset( $data[0] ) ) {
			return array_values( $data );
		}

		// Shapes 2 and 3.
		foreach ( array( 'data', 'organizations', 'items', 'content', 'results' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				$inner = $data[ $key ];

				// Wrapped list.
				if ( isset( $inner[0] ) ) {
					return array_values( $inner );
				}

				// Shape 5: wrapped single object.
				if ( array() !== $inner ) {
					return array( $inner );
				}

				// Explicitly empty list — a valid answer meaning "no organizations".
				return array();
			}
		}

		// Shape 4: a single object.
		if ( '' !== self::first_string( $data, array( 'organization_id', 'organizationId', 'id', 'uuid' ) ) ) {
			return array( $data );
		}

		// Shape 6.
		return array();
	}

	/**
	 * Coerce objects (including SDK models) into arrays.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return array<mixed>
	 */
	private static function to_array( mixed $value ): array {
		return ModelData::to_array( $value );
	}

	/**
	 * First non-empty string among several candidate keys.
	 *
	 * @param array<mixed> $data Payload.
	 * @param string[]     $keys Candidate keys, in priority order.
	 */
	private static function first_string( array $data, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$value = trim( (string) $data[ $key ] );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		return '';
	}

	/**
	 * Whether a status string means "usable".
	 *
	 * An absent status is treated as active: the endpoint frequently omits it, and defaulting to
	 * inactive would hide every organization from the dropdown.
	 *
	 * @param string $status Raw status.
	 */
	private static function is_active( string $status ): bool {
		if ( '' === $status ) {
			return true;
		}

		return in_array( strtolower( $status ), array( 'active', 'enabled', 'aktywna', 'ok' ), true );
	}
}
