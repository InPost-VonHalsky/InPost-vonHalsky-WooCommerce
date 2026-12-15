<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Api;

use Inpost\VonHalsky\Api\ApiErrorHandler;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use PHPUnit\Framework\TestCase;

/**
 * Covers the three fixes documented on ApiErrorHandler over the ported Magento version: every status arm
 * reachable, message-pattern classification used only without a status, and retryable derived from the
 * classification.
 */
final class ApiErrorHandlerTest extends TestCase {

	private ApiErrorHandler $handler;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options'] = array();
		$this->handler = new ApiErrorHandler( new Logger( new Settings() ) );
	}

	/**
	 * @dataProvider status_classification_provider
	 */
	public function test_classify_status( int $status, string $expected ): void {
		self::assertSame( $expected, $this->handler->classify_status( $status ) );
	}

	/**
	 * @return array<string, array{0:int, 1:string}>
	 */
	public static function status_classification_provider(): array {
		return array(
			'400 bad request'              => array( 400, ApiErrorHandler::BAD_REQUEST ),
			'401 unauthorized'              => array( 401, ApiErrorHandler::UNAUTHORIZED ),
			'403 forbidden'                 => array( 403, ApiErrorHandler::FORBIDDEN ),
			'404 not found'                 => array( 404, ApiErrorHandler::NOT_FOUND ),
			'409 conflict'                  => array( 409, ApiErrorHandler::CONFLICT ),
			'422 unprocessable'             => array( 422, ApiErrorHandler::UNPROCESSABLE ),
			'429 rate limited'              => array( 429, ApiErrorHandler::RATE_LIMITED ),
			'408 network (not generic 4xx)' => array( 408, ApiErrorHandler::NETWORK_ERROR ),
			'425 network (not generic 4xx)' => array( 425, ApiErrorHandler::NETWORK_ERROR ),
			// This is the arm Magento's ordering makes unreachable.
			'502 bad gateway, not the generic 500-599 arm' => array( 502, ApiErrorHandler::BAD_GATEWAY ),
			'503 unavailable, not the generic 500-599 arm' => array( 503, ApiErrorHandler::UNAVAILABLE ),
			'504 gateway timeout, not the generic 500-599 arm' => array( 504, ApiErrorHandler::GATEWAY_TIMEOUT ),
			'500 falls through to the generic server error' => array( 500, ApiErrorHandler::SERVER_ERROR ),
			'599 still within the generic server error band' => array( 599, ApiErrorHandler::SERVER_ERROR ),
			'418 unknown'                   => array( 418, ApiErrorHandler::UNKNOWN ),
		);
	}

	public function test_from_status_extracts_message_and_marks_retryable_statuses(): void {
		$response = $this->handler->from_status( 503, json_encode( array( 'message' => 'Down for maintenance' ) ), array(), 'send_offer' );

		self::assertFalse( $response->success );
		self::assertSame( 'Down for maintenance', $response->error );
		self::assertSame( ApiErrorHandler::UNAVAILABLE, $response->error_type );
		self::assertTrue( $response->retryable, '503 is in the retryable status list.' );
	}

	public function test_from_status_is_not_retryable_for_a_validation_error(): void {
		$response = $this->handler->from_status( 422, null, array(), 'send_offer' );

		self::assertFalse( $response->retryable, '422 must not be retried blindly — the payload is invalid.' );
	}

	public function test_from_status_extracts_field_level_details(): void {
		$body = json_encode(
			array(
				'errors' => array(
					array( 'field' => 'product.ean', 'message' => 'is required' ),
				),
			)
		);

		$response = $this->handler->from_status( 422, (string) $body, array(), 'send_offer' );

		self::assertSame(
			array( array( 'field' => 'product.ean', 'message' => 'is required' ) ),
			$response->error_details
		);
	}

	public function test_from_status_falls_back_to_a_generic_message_when_body_has_none(): void {
		$response = $this->handler->from_status( 500, 'not json', array(), 'send_offer' );

		self::assertStringContainsString( '500', $response->error );
	}

	public function test_from_status_reads_the_message_of_an_inpost_error_response(): void {
		$body = '{"errorCode":"VALIDATION_FAILED","errorMessage":"Category 123 does not exist"}';

		$response = $this->handler->from_status( 400, $body, array(), 'send_offer' );

		self::assertSame( 'Category 123 does not exist', $response->error );
		self::assertSame( ApiErrorHandler::BAD_REQUEST, $response->error_type );
	}

	public function test_from_status_prefers_error_message_over_other_message_keys(): void {
		$body = '{"errorCode":"RESOURCE_NOT_FOUND","errorMessage":"No results found","message":"Not Found"}';

		$response = $this->handler->from_status( 404, $body, array(), 'offers.hint' );

		self::assertSame( 'No results found', $response->error );
	}

	public function test_from_status_falls_back_to_the_http_status_when_inpost_sends_only_a_code(): void {
		$response = $this->handler->from_status( 400, '{"errorCode":"BAD_REQUEST","errorMessage":""}', array(), 'send_offer' );

		self::assertSame( 'InPost zwrócił błąd HTTP 400.', $response->error );
	}

	public function test_from_wp_error_is_always_retryable(): void {
		$error = new \WP_Error( 'http_request_failed', 'Connection timed out' );

		$response = $this->handler->from_wp_error( $error, 'send_offer' );

		self::assertFalse( $response->success );
		self::assertSame( ApiErrorHandler::NETWORK_ERROR, $response->error_type );
		self::assertTrue( $response->retryable, 'A transport failure teaches us nothing about the request, so it must be retried.' );
	}

	public function test_from_exception_prefers_an_http_status_over_message_classification(): void {
		$exception = new class( 'Bad request', 400 ) extends \Exception {};

		$response = $this->handler->from_exception( $exception, 'send_offer' );

		self::assertSame( ApiErrorHandler::BAD_REQUEST, $response->error_type );
	}

	public function test_from_exception_classifies_by_message_only_without_a_usable_status(): void {
		$exception = new \RuntimeException( 'cURL error: Connection timed out' );

		$response = $this->handler->from_exception( $exception, 'send_offer' );

		self::assertSame( ApiErrorHandler::NETWORK_ERROR, $response->error_type );
		self::assertTrue( $response->retryable );
	}

	public function test_from_exception_unknown_message_is_not_retryable(): void {
		$exception = new \RuntimeException( 'Something went sideways' );

		$response = $this->handler->from_exception( $exception, 'send_offer' );

		self::assertSame( ApiErrorHandler::UNKNOWN, $response->error_type );
		self::assertFalse( $response->retryable );
	}

	/**
	 * @dataProvider message_classification_provider
	 */
	public function test_classify_message( string $message, string $expected ): void {
		self::assertSame( $expected, $this->handler->classify_message( $message ) );
	}

	/**
	 * @return array<string, array{0:string, 1:string}>
	 */
	public static function message_classification_provider(): array {
		return array(
			'timeout'              => array( 'Operation timed out after 30000 milliseconds', ApiErrorHandler::NETWORK_ERROR ),
			'dns failure'          => array( 'cURL error 6: Could not resolve host', ApiErrorHandler::NETWORK_ERROR ),
			'connection refused'   => array( 'Connection refused', ApiErrorHandler::NETWORK_ERROR ),
			'ssl'                  => array( 'SSL certificate problem', ApiErrorHandler::NETWORK_ERROR ),
			'unauthorized wording' => array( 'Unauthorized access', ApiErrorHandler::UNAUTHORIZED ),
			'invalid_token wording' => array( 'invalid_token: token expired', ApiErrorHandler::UNAUTHORIZED ),
			'unrelated message'    => array( 'Something odd happened', ApiErrorHandler::UNKNOWN ),
		);
	}

	public function test_user_message_has_a_fallback_for_an_unknown_type(): void {
		self::assertNotSame( '', $this->handler->user_message( 'NOT_A_REAL_TYPE' ) );
	}

	/**
	 * @dataProvider field_name_provider
	 */
	public function test_format_field_name( string $path, string $expected ): void {
		self::assertSame( $expected, ApiErrorHandler::format_field_name( $path ) );
	}

	/**
	 * @return array<string, array{0:string, 1:string}>
	 */
	public static function field_name_provider(): array {
		return array(
			'dotted path'        => array( 'product.dimension.width', 'Product > Dimension > Width' ),
			'camelCase segment'  => array( 'product.categoryId', 'Product > Category Id' ),
			'array index'        => array( 'items[0].sku', 'Items > 0 > Sku' ),
			'snake_case segment' => array( 'gpsr.batch_number', 'Gpsr > Batch number' ),
		);
	}
}
