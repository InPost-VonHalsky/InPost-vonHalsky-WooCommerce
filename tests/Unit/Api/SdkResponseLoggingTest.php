<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Api;

use Inpost\VonHalsky\Log\Sanitizer;
use PHPUnit\Framework\TestCase;

/** Ensures verbose API response diagnostics contain metadata, never response data. */
final class SdkResponseLoggingTest extends TestCase {

	public function test_response_metadata_excludes_buyer_data_and_preserves_error_code(): void {
		$body = (string) wp_json_encode(
			array(
				'error_code' => 'BUYER_ADDRESS_INVALID',
				'buyer'      => array(
					'name'    => 'Synthetic Buyer',
				'email'   => 'buyer@example.invalid',
				'phone'   => '+48123456789',
				'address' => '123 Synthetic Street, Test City',
				),
				'message'    => 'Unable to process Synthetic Buyer at 123 Synthetic Street',
			)
		);

		$metadata = Sanitizer::mask_context( Sanitizer::response_metadata( $body ) );
		$log_line = (string) wp_json_encode( array_merge( array( 'status' => 422 ), $metadata ) );

		self::assertSame( 422, json_decode( $log_line, true )['status'] );
		self::assertSame( 'BUYER_ADDRESS_INVALID', json_decode( $log_line, true )['error_code'] );
		self::assertSame( strlen( $body ), json_decode( $log_line, true )['response_bytes'] );
		self::assertSame( 'json_object', json_decode( $log_line, true )['response_shape'] );
		self::assertStringNotContainsString( $body, $log_line );
		foreach ( array( 'Synthetic Buyer', 'buyer@example.invalid', '+48123456789', '123 Synthetic Street', 'Test City' ) as $sensitive ) {
			self::assertStringNotContainsString( $sensitive, $log_line );
		}
	}
}
