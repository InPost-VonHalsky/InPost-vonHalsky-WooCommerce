<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace {
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static function error( string $message ): void {
				throw new \RuntimeException( $message );
			}
		}
	}
}

namespace Inpost\VonHalsky\Tests\Unit\Cli {

	use Inpost\VonHalsky\Cli\SyncOrdersCommand;
	use Inpost\VonHalsky\Orders\OrderSyncService;
	use PHPUnit\Framework\TestCase;
	use ReflectionClass;

	/**
	 * The service is built without its dependencies, so reaching sync() or preview() would fail loudly: an
	 * option the command does not know must be refused before any API call, storage or import.
	 */
	final class SyncOrdersCommandTest extends TestCase {

		public function test_unknown_option_is_rejected_before_the_sync_service_runs(): void {
			$command = new SyncOrdersCommand( ( new ReflectionClass( OrderSyncService::class ) )->newInstanceWithoutConstructor() );

			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'accepts only the --dry-run option' );

			$command( array(), array( 'dryrun' => true ) );
		}

		public function test_positional_arguments_are_rejected_before_the_sync_service_runs(): void {
			$command = new SyncOrdersCommand( ( new ReflectionClass( OrderSyncService::class ) )->newInstanceWithoutConstructor() );

			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'accepts only the --dry-run option' );

			$command( array( 'unexpected' ), array() );
		}
	}
}
