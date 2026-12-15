<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Events;

use Inpost\VonHalsky\Events\CursorAdvance;
use Inpost\VonHalsky\Events\EventCursor;
use Inpost\VonHalsky\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Covers apply()'s handling of $sweep_newest_id (F12): a sweep that needs several runs to close the gap must
 * commit the newest event id seen on its FIRST run, not a later resumed run's own (much older) newest id —
 * see the class docblock on EventCursor and the "pending_newest_id" column in Db/Schema.php. Before this was
 * wired up, pending_newest_id was declared in the schema and described in a docblock but never actually
 * written or read, so a multi-run sweep silently committed a stale cursor and every future sweep re-walked an
 * already-processed range of events.
 */
final class EventCursorTest extends TestCase {

	private FakeWpdb $wpdb;
	private EventCursor $cursor;

	protected function setUp(): void {
		parent::setUp();

		$this->wpdb      = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->cursor    = new EventCursor();
	}

	private function commit_decision( string $commit_id ): array {
		return array(
			'action'          => CursorAdvance::COMMIT,
			'commit_id'       => $commit_id,
			'resume_until_id' => null,
			'reason'          => 'reached_cursor',
			'complete'        => true,
		);
	}

	private function resume_decision( string $resume_until_id ): array {
		return array(
			'action'          => CursorAdvance::RESUME,
			'commit_id'       => null,
			'resume_until_id' => $resume_until_id,
			'reason'          => 'page_cap',
			'complete'        => false,
		);
	}

	private function last_update(): array {
		$calls = $this->wpdb->calls_to( 'update' );
		self::assertNotEmpty( $calls, 'EventCursor::apply() must persist via $wpdb->update().' );

		// args: [ table, data, where, format, where_format ].
		return $calls[ count( $calls ) - 1 ]['args'][1];
	}

	public function test_commit_after_a_multi_run_sweep_uses_the_stashed_sweep_wide_newest_id(): void {
		// Run 2 of a resumed sweep only ever sees ids far below the true top of the stream — 'ev-2' here
		// stands in for that. The sweep-wide newest id ('ev-100', stashed on run 1) must win.
		$this->cursor->apply(
			EventCursor::STREAM_OFFER,
			'org-1',
			'pl',
			$this->commit_decision( 'ev-2' ),
			3,
			10,
			'ev-100'
		);

		$data = $this->last_update();

		self::assertSame( 'ev-100', $data['last_event_id'] );
		self::assertNull( $data['pending_newest_id'], 'The stashed value must be cleared once the sweep commits.' );
		self::assertNull( $data['resume_until_id'] );
	}

	public function test_commit_on_a_single_run_sweep_falls_back_to_the_decisions_own_commit_id(): void {
		// No resume ever happened, so there is nothing stashed — $sweep_newest_id is null, same as this
		// run's own newest id, and the decision's commit_id is correct as-is.
		$this->cursor->apply(
			EventCursor::STREAM_OFFER,
			'org-1',
			'pl',
			$this->commit_decision( 'ev-42' ),
			1,
			5,
			null
		);

		$data = $this->last_update();

		self::assertSame( 'ev-42', $data['last_event_id'] );
	}

	public function test_resume_stashes_the_sweep_wide_newest_id_and_leaves_last_event_id_untouched(): void {
		$this->cursor->apply(
			EventCursor::STREAM_OFFER,
			'org-1',
			'pl',
			$this->resume_decision( 'ev-1' ),
			10,
			50,
			'ev-100'
		);

		$data = $this->last_update();

		self::assertSame( 'ev-100', $data['pending_newest_id'] );
		self::assertSame( 'ev-1', $data['resume_until_id'] );
		self::assertArrayNotHasKey( 'last_event_id', $data, 'A RESUME must never touch the committed cursor.' );
	}
}
