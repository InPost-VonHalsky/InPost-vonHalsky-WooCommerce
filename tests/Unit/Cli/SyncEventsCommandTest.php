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

	use Inpost\VonHalsky\Cli\SyncEventsCommand;
	use Inpost\VonHalsky\Config\Settings;
	use Inpost\VonHalsky\Events\EventCursor;
	use Inpost\VonHalsky\Events\EventSyncService;
	use PHPUnit\Framework\TestCase;
	use ReflectionClass;

	final class SyncEventsCommandTest extends TestCase {

		public function test_unknown_stream_is_rejected_instead_of_running_both_streams(): void {
			$command = new SyncEventsCommand(
				( new ReflectionClass( EventSyncService::class ) )->newInstanceWithoutConstructor(),
				( new ReflectionClass( EventCursor::class ) )->newInstanceWithoutConstructor(),
				( new ReflectionClass( Settings::class ) )->newInstanceWithoutConstructor()
			);

			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'Valid values are: offer, order, both.' );

			$command( array(), array( 'stream' => 'invalid' ) );
		}
	}
}
