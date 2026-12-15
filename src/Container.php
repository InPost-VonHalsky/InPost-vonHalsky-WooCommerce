<?php
/**
 * Minimal lazy service container.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky;

defined( 'ABSPATH' ) || exit;

/**
 * A deliberately tiny service locator.
 *
 * Not a PSR-11 auto-wiring container: WordPress plugins are loaded on every request including
 * frontend page views, and reflection-based auto-wiring costs real time for no benefit when the
 * service graph is known at authoring time. Factories are closures, resolved once and memoised.
 */
final class Container {

	/**
	 * Registered factories, keyed by service id.
	 *
	 * @var array<string, callable(Container): object>
	 */
	private array $factories = array();

	/**
	 * Resolved instances.
	 *
	 * @var array<string, object>
	 */
	private array $resolved = array();

	/**
	 * Ids currently being resolved, used to detect circular dependencies.
	 *
	 * @var array<string, true>
	 */
	private array $resolving = array();

	/**
	 * Register a factory.
	 *
	 * @param string                      $id      Service id, conventionally the class name.
	 * @param callable(Container): object $factory Factory closure.
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->resolved[ $id ] );
	}

	/**
	 * Register an already-built instance.
	 *
	 * @param string $id       Service id.
	 * @param object $instance Instance.
	 */
	public function instance( string $id, object $instance ): void {
		$this->resolved[ $id ] = $instance;
	}

	/**
	 * Whether a service is known.
	 *
	 * @param string $id Service id.
	 */
	public function has( string $id ): bool {
		return isset( $this->resolved[ $id ] ) || isset( $this->factories[ $id ] );
	}

	/**
	 * Resolve a service.
	 *
	 * @param string $id Service id.
	 *
	 * @throws \RuntimeException When the service is unknown or circular.
	 */
	public function get( string $id ): object {
		if ( isset( $this->resolved[ $id ] ) ) {
			return $this->resolved[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \RuntimeException( sprintf( 'InPost VonHalsky: unknown service "%s".', $id ) );
		}

		if ( isset( $this->resolving[ $id ] ) ) {
			throw new \RuntimeException(
				sprintf(
					'InPost VonHalsky: circular dependency resolving "%s" (chain: %s).',
					$id,
					implode( ' -> ', array_keys( $this->resolving ) )
				)
			);
		}

		$this->resolving[ $id ] = true;

		try {
			$this->resolved[ $id ] = ( $this->factories[ $id ] )( $this );
		} finally {
			unset( $this->resolving[ $id ] );
		}

		return $this->resolved[ $id ];
	}
}
