<?php
/**
 * Rate-limit awareness.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Support\Hash;

defined( 'ABSPATH' ) || exit;

/**
 * Remembers the last observed rate-limit headers and lets batch jobs stop before they get throttled.
 *
 * Magento extracts these headers and exposes canMakeRequest(), then never calls it — so the module
 * reports rate limiting without ever acting on it. Here a batch job asks allows() before each API call
 * and, when the budget is nearly spent, persists its cursor and reschedules itself for the reset
 * instant. That is the WordPress-native answer: rescheduling, never sleeping.
 */
final class RateLimitGate {

	/**
	 * Remaining-request threshold at which batch work pauses.
	 *
	 * A small reserve so interactive admin actions still work while a batch backs off.
	 */
	public const FLOOR = 10;

	private const TRANSIENT_PREFIX = 'inpost_vh_ratelimit_';

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Logger.
	 */
	public function __construct( private Logger $logger ) {}

	/**
	 * Record what a response told us.
	 *
	 * @param string      $host     API host the limit applies to.
	 * @param ApiResponse $response Response.
	 */
	public function record( string $host, ApiResponse $response ): void {
		$limit = $response->rate_limit;

		if ( null === $limit['remaining'] && null === $limit['retry_after'] ) {
			return;
		}

		$reset = $limit['reset'];
		$ttl   = 60;

		if ( null !== $reset ) {
			// `reset` may be an absolute timestamp or a number of seconds; both occur in the wild.
			$ttl = $reset > time() ? $reset - time() : $reset;
			$ttl = max( 1, min( $ttl, HOUR_IN_SECONDS ) );
		} elseif ( null !== $limit['retry_after'] ) {
			$ttl = max( 1, min( $limit['retry_after'], HOUR_IN_SECONDS ) );
		}

		set_transient(
			self::TRANSIENT_PREFIX . Hash::key( $host, 32 ),
			array(
				'remaining'   => $limit['remaining'],
				'limit'       => $limit['limit'],
				'resume_at'   => time() + $ttl,
				'observed_at' => time(),
			),
			$ttl
		);

		if ( null !== $limit['remaining'] && $limit['remaining'] <= self::FLOOR ) {
			$this->logger->warning(
				'InPost rate-limit budget nearly exhausted; batch work will pause.',
				array(
					'host'      => $host,
					'remaining' => $limit['remaining'],
					'resume_in' => $ttl,
				)
			);
		}
	}

	/**
	 * Whether a batch job may make another call.
	 *
	 * @param string $host  API host.
	 * @param int    $floor Threshold override.
	 */
	public function allows( string $host, int $floor = self::FLOOR ): bool {
		$state = get_transient( self::TRANSIENT_PREFIX . Hash::key( $host, 32 ) );

		if ( ! is_array( $state ) ) {
			return true;
		}

		$remaining = $state['remaining'] ?? null;
		$resume_at = (int) ( $state['resume_at'] ?? 0 );

		if ( null === $remaining ) {
			return true;
		}

		if ( (int) $remaining > $floor ) {
			return true;
		}

		return $resume_at <= time();
	}

	/**
	 * When it becomes safe to resume.
	 *
	 * @param string $host API host.
	 *
	 * @return int|null Unix timestamp, or null when not throttled.
	 */
	public function resume_at( string $host ): ?int {
		$state = get_transient( self::TRANSIENT_PREFIX . Hash::key( $host, 32 ) );

		if ( ! is_array( $state ) ) {
			return null;
		}

		$resume_at = (int) ( $state['resume_at'] ?? 0 );

		return $resume_at > time() ? $resume_at : null;
	}

	/**
	 * The last observed state, for the status screen.
	 *
	 * @param string $host API host.
	 *
	 * @return array<string, mixed>
	 */
	public function state( string $host ): array {
		$state = get_transient( self::TRANSIENT_PREFIX . Hash::key( $host, 32 ) );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Host component of a URL, for use as the bucket key.
	 *
	 * @param string $url URL.
	 */
	public static function host_of( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? $host : 'unknown';
	}
}
