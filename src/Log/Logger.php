<?php
/**
 * The plugin's only logger.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Log;

use Inpost\VonHalsky\Config\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Logging on top of WC_Logger.
 *
 * Chosen over a bespoke file logger because WooCommerce already provides a viewer, download, delete,
 * rotation and 30-day retention at WooCommerce → Status → Logs, honours WC_LOG_HANDLER (file or DB)
 * and protects the log directory. Magento ships its own /var/log/inpost_debug.log because Magento has
 * no shared log UI; WooCommerce does, and shop-manager familiarity is worth more than a custom file.
 *
 * The gating policy, which is a rule rather than a preference:
 *
 *   debug/info   - suppressed unless extended logging is enabled
 *   warning/error - ALWAYS emitted
 *
 * That preserves Magento's intent (verbose output behind a flag) while avoiding the PrestaShop
 * defect of gating ERROR-level logging behind the debug flag, which silences real failures on every
 * production install. Related: the PrestaShop port emits roughly eight info-level DB log writes per
 * single API call in the hot path. There is exactly one logger here, and there is no error_log() call
 * anywhere in this plugin (PHPCS-enforced).
 */
final class Logger {

	public const SOURCE = 'inpost-vonhalsky';

	/**
	 * Cached WC logger.
	 *
	 * @var \WC_Logger_Interface|null
	 */
	private ?\WC_Logger_Interface $wc_logger = null;

	/**
	 * Memoised verbosity, so a hot loop does not re-read the option.
	 *
	 * @var bool|null
	 */
	private ?bool $verbose = null;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings facade.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Whether verbose (debug/info) logging is on.
	 */
	public function is_verbose(): bool {
		if ( null === $this->verbose ) {
			$this->verbose = $this->settings->get_bool( 'extended_logs', false );
		}

		return $this->verbose;
	}

	/**
	 * Forget the memoised verbosity. Called after a settings save.
	 */
	public function reset_verbosity(): void {
		$this->verbose = null;
	}

	/**
	 * Gated.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function debug( string $message, array $context = array() ): void {
		if ( $this->is_verbose() ) {
			$this->write( 'debug', $message, $context );
		}
	}

	/**
	 * Gated.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function info( string $message, array $context = array() ): void {
		if ( $this->is_verbose() ) {
			$this->write( 'info', $message, $context );
		}
	}

	/**
	 * Never gated.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->write( 'warning', $message, $context );
	}

	/**
	 * Never gated.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	public function error( string $message, array $context = array() ): void {
		$this->write( 'error', $message, $context );
	}

	/**
	 * Log an outbound API request. Verbose only.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $uri    Request URI.
	 * @param string|null $body   Request body.
	 */
	public function api_request( string $method, string $uri, ?string $body = null ): void {
		if ( ! $this->is_verbose() ) {
			return;
		}

		$this->write(
			'debug',
			sprintf( 'API request %s %s', strtoupper( $method ), Sanitizer::redact_url( $uri ) ),
			array( 'body' => Sanitizer::truncate( $body ) )
		);
	}

	/**
	 * Log an API response. Verbose only.
	 *
	 * @param string      $method      HTTP method.
	 * @param string      $uri         Request URI.
	 * @param int         $status      HTTP status.
	 * @param float       $duration_ms Duration in milliseconds.
	 * @param string|null $body        Response body.
	 */
	public function api_response( string $method, string $uri, int $status, float $duration_ms, ?string $body = null ): void {
		if ( ! $this->is_verbose() ) {
			return;
		}

		$this->write(
			'debug',
			sprintf( 'API response %s %s -> %d', strtoupper( $method ), Sanitizer::redact_url( $uri ), $status ),
			array_merge(
				array( 'duration_ms' => round( $duration_ms, 1 ) ),
				Sanitizer::response_metadata( $body )
			)
		);
	}

	/**
	 * Write to the log.
	 *
	 * Context is masked, then rendered into the message: WooCommerce's file handler formats the
	 * $context argument poorly (and the DB handler stores it separately), so a compact JSON tail is
	 * the only rendering that is readable under both handlers.
	 *
	 * @param string               $level   PSR level.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 */
	private function write( string $level, string $message, array $context ): void {
		$context = Sanitizer::mask_context( $context );

		/**
		 * Filter the log context immediately before it is written.
		 *
		 * @param array<string, mixed> $context Masked context.
		 * @param string               $level   PSR level.
		 * @param string               $message Message.
		 */
		$context = (array) apply_filters( 'inpost_vh_log_context', $context, $level, $message );

		$line = $message;
		if ( array() !== $context ) {
			$encoded = wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( is_string( $encoded ) ) {
				$line .= ' ' . $encoded;
			}
		}

		$logger = $this->wc_logger();
		if ( null === $logger ) {
			return;
		}

		$logger->log( $level, $line, array( 'source' => self::SOURCE ) );
	}

	/**
	 * Resolve the WooCommerce logger, or null when WooCommerce is not ready.
	 *
	 * Returning null rather than falling back to error_log() is deliberate: a log line lost during
	 * early bootstrap is not worth a second, unmanaged log destination.
	 */
	private function wc_logger(): ?\WC_Logger_Interface {
		if ( null !== $this->wc_logger ) {
			return $this->wc_logger;
		}

		if ( ! function_exists( 'wc_get_logger' ) ) {
			return null;
		}

		$logger = wc_get_logger();
		if ( ! $logger instanceof \WC_Logger_Interface ) {
			return null;
		}

		$this->wc_logger = $logger;

		return $this->wc_logger;
	}
}
