<?php
/**
 * Category tree flattening.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Sync;

use Inpost\VonHalsky\Support\ModelData;

defined( 'ABSPATH' ) || exit;

/**
 * Flattens a nested category payload into rows ready for a bulk upsert.
 *
 * Extracted as a pure class with no WordPress, database or HTTP dependency, because the level/parent
 * arithmetic here is the logic in the whole port most likely to be subtly wrong and least likely to
 * announce it — an off-by-one in `level` produces a tree that looks plausible and maps to the wrong
 * categories. Magento buries the same logic inside a 1086-line service where it cannot be tested.
 *
 * Input shapes handled, because the SDK's model layer has changed under both existing ports:
 *   - arrays (decoded JSON)
 *   - stdClass
 *   - OpenAPI-generated models exposing getId()/getName()/getChildren() and a $container array
 *   - the `leaf` / `is_leaf` / `isLeaf` key divergence
 */
final class CategoryTreeCollector {

	/**
	 * Hard ceiling on recursion depth.
	 *
	 * A malformed payload with a cycle would otherwise recurse until PHP dies. The API's own depth cap is
	 * 3 per request and the sync walks deeper by issuing more requests, so no single payload should ever
	 * approach this.
	 */
	public const MAX_DEPTH = 20;

	/**
	 * Flatten a payload.
	 *
	 * @param mixed       $payload           A category, a list of categories, or a response envelope.
	 * @param string      $language          Language tag stored on every row.
	 * @param string|null $parent_inpost_id  InPost id of the parent, when known.
	 * @param int         $level             Level of the nodes in $payload.
	 *
	 * @return array{rows: array<string, array<string, mixed>>, leaves: array<int, string>, max_level: int}
	 *         rows keyed "{inpost_category_id}_{language}" so a repeated node cannot produce two rows;
	 *         leaves is the list of leaf category ids, which the attribute sync consumes.
	 */
	public static function collect( mixed $payload, string $language, ?string $parent_inpost_id = null, int $level = 0 ): array {
		$state = array(
			'rows'      => array(),
			'leaves'    => array(),
			'max_level' => $level,
		);

		self::walk( $payload, $language, $parent_inpost_id, $level, $state, 0 );

		$state['leaves'] = array_values( array_unique( $state['leaves'] ) );

		return $state;
	}

	/**
	 * Normalise one node into a canonical array.
	 *
	 * @param mixed $node Raw node.
	 *
	 * @return array<string, mixed> Empty array when the node carries no id.
	 */
	public static function normalize( mixed $node ): array {
		$data = self::to_array( $node );

		if ( array() === $data ) {
			return array();
		}

		$id = self::first_string( $data, array( 'id', 'categoryId', 'category_id', 'inpost_category_id', 'uuid' ) );

		if ( '' === $id ) {
			return array();
		}

		$name = self::first_string( $data, array( 'name', 'categoryName', 'title', 'label' ) );

		$children = self::children_of( $data );

		return array(
			'inpost_category_id' => $id,
			'name'               => $name,
			'description'        => self::first_string( $data, array( 'description', 'desc' ) ),
			// A node is a leaf when the payload says so, OR when it says nothing and has no children.
			// Trusting only the flag would mark every node a branch on payloads that omit it; trusting only
			// the child count would mark a depth-limited branch as a leaf, which is precisely the case the
			// deeper walk exists to resolve — so the explicit flag wins when present.
			'is_leaf'            => self::resolve_leaf( $data, $children ),
			'sort_order'         => self::first_int( $data, array( 'sortOrder', 'sort_order', 'position', 'order' ) ),
			'children'           => $children,
			'has_children'       => array() !== $children,
		);
	}

	/**
	 * Whether a payload looks like a list of nodes rather than a single node.
	 *
	 * @param mixed $payload Payload.
	 */
	public static function is_list( mixed $payload ): bool {
		$data = self::to_array( $payload );

		return isset( $data[0] );
	}

	/**
	 * Recursive worker.
	 *
	 * @param mixed                $payload          Node, list, or envelope.
	 * @param string               $language         Language tag.
	 * @param string|null          $parent_inpost_id Parent id.
	 * @param int                  $level            Level of these nodes.
	 * @param array<string, mixed> $state            Accumulator, by reference.
	 * @param int                  $depth            Recursion depth guard.
	 */
	private static function walk( mixed $payload, string $language, ?string $parent_inpost_id, int $level, array &$state, int $depth ): void {
		if ( $depth > self::MAX_DEPTH ) {
			return;
		}

		$data = self::to_array( $payload );

		if ( array() === $data ) {
			return;
		}

		// A response envelope: unwrap and continue at the same level.
		foreach ( array( 'data', 'categories', 'items', 'content', 'results' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				self::walk( $data[ $key ], $language, $parent_inpost_id, $level, $state, $depth + 1 );

				return;
			}
		}

		// A list of siblings.
		if ( isset( $data[0] ) ) {
			foreach ( $data as $entry ) {
				self::walk( $entry, $language, $parent_inpost_id, $level, $state, $depth + 1 );
			}

			return;
		}

		$node = self::normalize( $data );

		if ( array() === $node ) {
			return;
		}

		$id  = (string) $node['inpost_category_id'];
		$key = $id . '_' . $language;

		// A node seen twice keeps its shallowest level: the same category can appear both as a root of one
		// subtree request and as a child in another, and the shallower position is the true one.
		if ( isset( $state['rows'][ $key ] ) ) {
			$existing = $state['rows'][ $key ];

			if ( (int) $existing['level'] <= $level ) {
				// Keep the existing row, but a later payload may have revealed children.
				if ( $node['has_children'] ) {
					$state['rows'][ $key ]['is_leaf'] = 0;
				}

				self::walk_children( $node, $language, $id, $level, $state, $depth );

				return;
			}
		}

		$state['rows'][ $key ] = array(
			'inpost_category_id' => $id,
			'inpost_parent_id'   => $parent_inpost_id,
			'name'               => (string) $node['name'],
			'description'        => (string) $node['description'],
			'level'              => $level,
			'is_leaf'            => $node['is_leaf'] ? 1 : 0,
			'sort_order'         => (int) $node['sort_order'],
			'language'           => $language,
		);

		$state['max_level'] = max( (int) $state['max_level'], $level );

		if ( $node['is_leaf'] ) {
			$state['leaves'][] = $id;
		}

		self::walk_children( $node, $language, $id, $level, $state, $depth );
	}

	/**
	 * Recurse into a node's children.
	 *
	 * @param array<string, mixed> $node     Normalised node.
	 * @param string               $language Language tag.
	 * @param string               $id       This node's id, which becomes the children's parent.
	 * @param int                  $level    This node's level.
	 * @param array<string, mixed> $state    Accumulator, by reference.
	 * @param int                  $depth    Recursion depth guard.
	 */
	private static function walk_children( array $node, string $language, string $id, int $level, array &$state, int $depth ): void {
		if ( ! $node['has_children'] ) {
			return;
		}

		foreach ( $node['children'] as $child ) {
			self::walk( $child, $language, $id, $level + 1, $state, $depth + 1 );
		}
	}

	/**
	 * Decide whether a node is a leaf.
	 *
	 * @param array<string, mixed> $data     Raw node data.
	 * @param array<int, mixed>    $children Extracted children.
	 */
	private static function resolve_leaf( array $data, array $children ): bool {
		foreach ( array( 'leaf', 'is_leaf', 'isLeaf' ) as $key ) {
			if ( array_key_exists( $key, $data ) && null !== $data[ $key ] ) {
				return (bool) $data[ $key ];
			}
		}

		return array() === $children;
	}

	/**
	 * Extract a node's children.
	 *
	 * @param array<string, mixed> $data Raw node data.
	 *
	 * @return array<int, mixed>
	 */
	private static function children_of( array $data ): array {
		foreach ( array( 'children', 'subcategories', 'childCategories', 'child_categories' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) && array() !== $data[ $key ] ) {
				return array_values( $data[ $key ] );
			}
		}

		return array();
	}

	/**
	 * Coerce a node into an array, including OpenAPI-generated models.
	 *
	 * @param mixed $value Raw value.
	 *
	 * @return array<mixed>
	 */
	private static function to_array( mixed $value ): array {
		// The walker descends into children itself and guards against cycles, so arrays stay shallow here;
		// a deep conversion would recurse forever on a self-referencing payload.
		if ( is_array( $value ) ) {
			return $value;
		}

		$data = ModelData::to_array( $value );

		// Preserve getter support for generated stand-ins that expose neither serialized nor public data.
		return array() === $data && is_object( $value ) && ! $value instanceof \JsonSerializable
			? self::from_getters( $value )
			: $data;
	}

	/**
	 * Build an array from an object's getters.
	 *
	 * @param object $model Object.
	 *
	 * @return array<string, mixed>
	 */
	private static function from_getters( object $model ): array {
		$out = array();

		foreach ( array( 'Id', 'Name', 'Description', 'Leaf', 'SortOrder', 'Children' ) as $property ) {
			foreach ( array( 'get' . $property, 'is' . $property ) as $method ) {
				if ( method_exists( $model, $method ) ) {
					$out[ lcfirst( $property ) ] = $model->{$method}();
					break;
				}
			}
		}

		return array_filter( $out, static fn( $v ) => null !== $v );
	}

	/**
	 * First non-empty string among candidate keys.
	 *
	 * @param array<mixed> $data Data.
	 * @param string[]     $keys Candidate keys.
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
	 * First numeric value among candidate keys.
	 *
	 * @param array<mixed> $data Data.
	 * @param string[]     $keys Candidate keys.
	 */
	private static function first_int( array $data, array $keys ): int {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_numeric( $data[ $key ] ) ) {
				return (int) $data[ $key ];
			}
		}

		return 0;
	}
}
