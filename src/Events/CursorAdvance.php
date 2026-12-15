<?php
/**
 * Event cursor advancement rules (F12).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether an event sweep may commit its cursor, as a pure function.
 *
 * The events API is newest-first and paginated with `untilId`, so a sweep walks backwards until it recognises
 * where it stopped last time. The cursor may only move forward when the sweep actually got there.
 *
 * This is the single most consequential rule in the event subsystem, because getting it wrong loses data
 * silently:
 *
 *   - The **PrestaShop port** advances its cursor unconditionally at the end of a run, including when the run
 *     bailed on its iteration cap. Every event in the un-walked gap is then permanently skipped — the next run
 *     starts from the new cursor and never looks below it. Nothing reports an error; orders and offer statuses
 *     simply never arrive.
 *   - The **Magento module** never paginates past page one at all (left unfinished there, and documented as such in its own source), so any burst
 *     larger than one page is lost to the same gap.
 *
 * The rule here: commit only when the sweep reached the previous cursor or exhausted the stream. Otherwise keep
 * the old cursor and remember where to resume, so the next run continues the walk instead of abandoning it.
 * Events have limited retention, which is why resuming promptly matters rather than waiting for a full sweep.
 *
 * Pure and static: no database, no HTTP, no WordPress.
 */
final class CursorAdvance {

	/** The sweep reached the old cursor: the gap is closed. */
	public const COMMIT = 'commit';

	/** More pages remain: keep the old cursor, resume from the oldest event seen. */
	public const RESUME = 'resume';

	/** Nothing came back at all: leave everything alone. */
	public const IDLE = 'idle';

	/**
	 * Decide what to do with the cursor after a sweep.
	 *
	 * @param string|null $previous_cursor The cursor this run started from, or null on a first run.
	 * @param string|null $newest_id       The newest event id seen this run, or null when none.
	 * @param string|null $oldest_id       The oldest event id seen this run, or null when none.
	 * @param bool        $reached_cursor  Whether an event matching the previous cursor was seen.
	 * @param bool        $stream_ended    Whether the API returned a short or empty page.
	 * @param int         $pages_walked    Pages fetched.
	 * @param int         $max_pages       Page cap for one run.
	 *
	 * @return array{action:string, commit_id:?string, resume_until_id:?string, reason:string, complete:bool}
	 */
	public static function decide(
		?string $previous_cursor,
		?string $newest_id,
		?string $oldest_id,
		bool $reached_cursor,
		bool $stream_ended,
		int $pages_walked,
		int $max_pages
	): array {
		$newest_id = self::clean( $newest_id );
		$oldest_id = self::clean( $oldest_id );
		$previous  = self::clean( $previous_cursor );

		if ( null === $newest_id ) {
			// No events at all. Not an error, and emphatically not a reason to move the cursor.
			return self::result( self::IDLE, null, null, 'no_events', true );
		}

		if ( $reached_cursor ) {
			return self::result( self::COMMIT, $newest_id, null, 'reached_cursor', true );
		}

		if ( $stream_ended ) {
			// The API ran out of events before we found the old cursor. That happens on a first run, and after
			// the retention window has discarded everything we previously saw. Either way there is no gap left
			// to walk, so committing is correct.
			return self::result(
				self::COMMIT,
				$newest_id,
				null,
				null === $previous ? 'first_run' : 'stream_exhausted',
				true
			);
		}

		if ( $pages_walked >= $max_pages ) {
			// The cap stopped us mid-walk. This is the case both source modules get wrong.
			return self::result( self::RESUME, null, $oldest_id, 'page_cap', false );
		}

		// Did not reach the cursor, stream has not ended, cap not hit — the caller stopped for its own reason
		// (a time budget, an abort). Same treatment: keep the cursor, remember the resume point.
		return self::result( self::RESUME, null, $oldest_id, 'incomplete', false );
	}

	/**
	 * The `untilId` a run should start from.
	 *
	 * A pending resume point wins over nothing; on a clean start there is no `untilId` at all, because the API
	 * is newest-first and we want the newest events.
	 *
	 * @param string|null $resume_until_id Stored resume point.
	 */
	public static function start_from( ?string $resume_until_id ): ?string {
		return self::clean( $resume_until_id );
	}

	/**
	 * Whether a page counts as the end of the stream.
	 *
	 * A page shorter than requested means there is nothing older. An empty page means the same thing.
	 *
	 * @param int $returned  Events on this page.
	 * @param int $requested Page size requested.
	 */
	public static function is_last_page( int $returned, int $requested ): bool {
		return $returned < max( 1, $requested );
	}

	/**
	 * A human-readable explanation, for the log and the status screen.
	 *
	 * @param array<string, mixed> $decision Decision.
	 */
	public static function explain( array $decision ): string {
		return match ( (string) ( $decision['reason'] ?? '' ) ) {
			'no_events'         => __( 'Brak nowych zdarzeń.', 'inpost-vonhalsky' ),
			'reached_cursor'    => __( 'Dotarliśmy do poprzedniego punktu — wszystkie nowe zdarzenia pobrane.', 'inpost-vonhalsky' ),
			'first_run'         => __( 'Pierwszy przebieg — pobrano dostępne zdarzenia.', 'inpost-vonhalsky' ),
			'stream_exhausted'  => __( 'Wyczerpano strumień zdarzeń przed osiągnięciem poprzedniego punktu (prawdopodobnie minęła retencja).', 'inpost-vonhalsky' ),
			'page_cap'          => __( 'Osiągnięto limit stron w jednym przebiegu — kursor nie został przesunięty, następny przebieg dokończy zaległość.', 'inpost-vonhalsky' ),
			'incomplete'        => __( 'Przebieg nie został ukończony — kursor pozostaje bez zmian.', 'inpost-vonhalsky' ),
			default             => '',
		};
	}

	/**
	 * Normalise an id.
	 *
	 * @param string|null $value Raw id.
	 */
	private static function clean( ?string $value ): ?string {
		if ( null === $value ) {
			return null;
		}

		$value = trim( $value );

		return '' === $value ? null : $value;
	}

	/**
	 * Build a decision.
	 *
	 * @param string      $action          Action.
	 * @param string|null $commit_id       Cursor to commit.
	 * @param string|null $resume_until_id Resume point.
	 * @param string      $reason          Machine reason.
	 * @param bool        $complete        Whether the stream is fully caught up.
	 *
	 * @return array{action:string, commit_id:?string, resume_until_id:?string, reason:string, complete:bool}
	 */
	private static function result( string $action, ?string $commit_id, ?string $resume_until_id, string $reason, bool $complete ): array {
		return array(
			'action'          => $action,
			'commit_id'       => $commit_id,
			'resume_until_id' => $resume_until_id,
			'reason'          => $reason,
			'complete'        => $complete,
		);
	}
}
