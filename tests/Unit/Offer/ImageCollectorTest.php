<?php
/**
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Tests\Unit\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\ImageCollector;
use PHPUnit\Framework\TestCase;

/**
 * Covers ImageCollector::collect(): order, de-duplication, missing files and the image cap.
 */
final class ImageCollectorTest extends TestCase {

	private ImageCollector $collector;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['inpost_vh_test_options']     = array();
		$GLOBALS['inpost_vh_test_attachments'] = array();

		$settings        = new Settings();
		$this->collector = new ImageCollector( $settings, new Logger( $settings ) );
	}

	/**
	 * Seed attachments 1..$count (ids offset by $first) with distinct URLs.
	 *
	 * @return int[] Ids.
	 */
	private function seed( int $count, int $first = 11 ): array {
		$ids = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$id                                      = $first + $i;
			$GLOBALS['inpost_vh_test_attachments'][ $id ] = array(
				'url'  => 'https://cdn.example.com/uploads/img-' . $id . '.jpg',
				'file' => '/var/www/uploads/img-' . $id . '.jpg',
			);
			$ids[]                                   = $id;
		}

		return $ids;
	}

	public function test_collect_returns_attachment_urls_in_order_featured_first(): void {
		$this->seed( 3 );

		$result = $this->collector->collect( new \WC_Product( 1, 11, array( 12, 13 ) ) );

		self::assertCount( 3, $result['images'] );
		self::assertSame( 'https://cdn.example.com/uploads/img-11.jpg', $result['images'][0]['fileUrl'] );
		self::assertSame( 'img-12.jpg', $result['images'][1]['fileName'] );
		self::assertSame( array( 1, 2, 3 ), array_column( $result['images'], 'priority' ) );
		self::assertSame( array(), $result['problems'] );
	}

	public function test_collect_dedupes_identical_urls(): void {
		$GLOBALS['inpost_vh_test_attachments'][11] = array( 'url' => 'https://cdn.example.com/a.jpg', 'file' => '/u/a.jpg' );
		$GLOBALS['inpost_vh_test_attachments'][12] = array( 'url' => 'https://cdn.example.com/a.jpg', 'file' => '/u/a.jpg' );

		$result = $this->collector->collect( new \WC_Product( 1, 11, array( 12 ) ) );

		self::assertCount( 1, $result['images'] );
	}

	public function test_collect_reports_missing_file_problem(): void {
		$result = $this->collector->collect( new \WC_Product( 1, 99 ) );

		self::assertSame( array(), $result['images'] );
		self::assertSame( 'missing_file', $result['problems'][0]['reason'] );
	}

	public function test_collect_caps_at_max_images(): void {
		$ids = $this->seed( 14 );

		$result = $this->collector->collect( new \WC_Product( 1, $ids[0], array_slice( $ids, 1 ) ) );

		self::assertCount( ImageCollector::MAX_IMAGES, $result['images'] );
	}

	private const OVERRIDE = 'https://cdn.example.com/placeholder.png';

	private function set_override( string $url ): void {
		$GLOBALS['inpost_vh_test_options'][ Settings::OPTION ] = array( Settings::IMAGE_OVERRIDE_URL => $url );
	}

	public function test_override_replaces_every_file_url(): void {
		$this->seed( 3 );
		$this->set_override( self::OVERRIDE );

		$result = $this->collector->collect( new \WC_Product( 1, 11, array( 12, 13 ) ) );

		self::assertSame( array( self::OVERRIDE, self::OVERRIDE, self::OVERRIDE ), array_column( $result['images'], 'fileUrl' ) );
	}

	public function test_override_keeps_one_entry_per_attachment_despite_equal_urls(): void {
		$GLOBALS['inpost_vh_test_attachments'][11] = array( 'url' => 'https://cdn.example.com/a.jpg', 'file' => '/u/a.jpg' );
		$GLOBALS['inpost_vh_test_attachments'][12] = array( 'url' => 'https://cdn.example.com/a.jpg', 'file' => '/u/a.jpg' );
		$this->set_override( self::OVERRIDE );

		$result = $this->collector->collect( new \WC_Product( 1, 11, array( 12 ) ) );

		self::assertCount( 2, $result['images'] );
	}

	public function test_override_keeps_original_file_name_and_contiguous_priorities(): void {
		$this->seed( 3 );
		$this->set_override( self::OVERRIDE );

		$result = $this->collector->collect( new \WC_Product( 1, 11, array( 12, 13 ) ) );

		self::assertSame( array( 'img-11.jpg', 'img-12.jpg', 'img-13.jpg' ), array_column( $result['images'], 'fileName' ) );
		self::assertSame( array( 1, 2, 3 ), array_column( $result['images'], 'priority' ) );
	}

	public function test_override_still_respects_max_images(): void {
		$ids = $this->seed( 14 );
		$this->set_override( self::OVERRIDE );

		$result = $this->collector->collect( new \WC_Product( 1, $ids[0], array_slice( $ids, 1 ) ) );

		self::assertCount( ImageCollector::MAX_IMAGES, $result['images'] );
	}

	public function test_override_with_no_attachments_sends_no_images(): void {
		$this->set_override( self::OVERRIDE );

		$result = $this->collector->collect( new \WC_Product( 1 ) );

		self::assertSame( array(), $result['images'] );
	}

	public function test_override_does_not_hide_missing_file_problem(): void {
		$this->set_override( self::OVERRIDE );

		$result = $this->collector->collect( new \WC_Product( 1, 99 ) );

		self::assertSame( array(), $result['images'] );
		self::assertSame( 'missing_file', $result['problems'][0]['reason'] );
	}

	public function test_override_empty_string_keeps_original_urls(): void {
		$this->seed( 1 );
		$this->set_override( '' );

		$result = $this->collector->collect( new \WC_Product( 1, 11 ) );

		self::assertSame( 'https://cdn.example.com/uploads/img-11.jpg', $result['images'][0]['fileUrl'] );
	}
}
