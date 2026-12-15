<?php
/**
 * Retry and backoff rules.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Api;

defined( 'ABSPATH' ) || exit;

/**
 * When to retry, and how long to wait.
 *
 * Pure and static so the curve is unit-testable.
 *
 * The rule that matters: NEVER retry inside a web request. Action Scheduler does not automatically
 * re-run a failed action (it only re-runs actions whose worker timed out), so a retry is an explicit
 * re-schedule of the same action with an incremented attempt counter. Sleeping in a request or a worker
 * to "wait out" a 429 burns a PHP process and, behind a proxy, risks the request being killed
 * mid-write.
 */
final class RetryPolicy {

	/**
	 * Attempts before giving up, including the first.
	 */
	public const MAX_ATTEMPTS = 5;

	/**
	 * Upper bound on a computed backoff, in seconds.
	 */
	public const MAX_DELAY = 60;

	/**
	 * Whether another attempt should be made.
	 *
	 * @param ApiResponse $response Response.
	 * @param int         $attempt  Zero-based attempt already made.
	 * @param int         $max      Attempt cap.
	 */
	public static function should_retry( ApiResponse $response, int $attempt, int $max = self::MAX_ATTEMPTS ): bool {
		if ( $response->success ) {
			return false;
		}

		if ( $attempt + 1 >= $max ) {
			return false;
		}

		return $response->is_retryable();
	}

	/**
	 * How long to wait before the next attempt.
	 *
	 * A server-supplied Retry-After always wins: it is the only figure that reflects the actual reset
	 * window, and ignoring it is how a client gets itself rate-limited for longer.
	 *
	 * @param int      $attempt     Zero-based attempt already made.
	 * @param int|null $retry_after Server-supplied value, if any.
	 */
	public static function delay( int $attempt, ?int $retry_after = null ): int {
		if ( null !== $retry_after && $retry_after > 0 ) {
			return min( $retry_after, 3600 );
		}

		return (int) min( 2 ** max( 0, $attempt ), self::MAX_DELAY );
	}

	/**
	 * Backoff for the image-upload loop, which runs inline within one long operation.
	 *
	 * Magento's curve, kept: min(2^n, 10) seconds.
	 *
	 * @param int $attempt Zero-based attempt already made.
	 */
	public static function inline_delay( int $attempt ): int {
		return (int) min( 2 ** max( 0, $attempt ), 10 );
	}
}
