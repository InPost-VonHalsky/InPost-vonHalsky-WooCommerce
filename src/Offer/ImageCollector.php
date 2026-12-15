<?php
/**
 * Offer image collection (F09).
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Offer;

use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;
use Inpost\VonHalsky\Offer\Validation\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Gathers a product's images as InPost expects them, and reports the ones that will fail.
 *
 * Images are sent as URLs inside the offer payload — `{fileName, fileUrl, priority}` — not uploaded as
 * attachments. Both source modules converged on this after starting the other way, and the PrestaShop port
 * still carries its attachment code marked "legacy diagnostic".
 *
 * The consequence, and the reason this class exists separately: InPost must fetch every URL itself, so an
 * image link that is not publicly reachable over HTTPS makes the whole offer fail. That is named in the
 * requirements as the most common cause of publication failure, and neither source module checks for it.
 *
 * The `image_base_url` setting is the escape hatch for shops behind a reverse proxy that terminates TLS,
 * where WordPress generates http:// attachment URLs even though the site is reachable over https://.
 *
 * The test-only `image_override_url` setting replaces every sent `fileUrl` with one fixed public URL, for shops
 * InPost cannot reach (e.g. behind a VPN).
 */
final class ImageCollector {

	/**
	 * How many images to send at most.
	 *
	 * Sending an entire 40-image gallery inflates the payload and slows the merchant's own send; the first
	 * dozen is what a marketplace listing shows.
	 */
	public const MAX_IMAGES = 12;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct(
		private Settings $settings,
		private Logger $logger
	) {}

	/**
	 * Collect a product's images.
	 *
	 * @param \WC_Product $product Product.
	 *
	 * @return array{images:array<int, array{fileName:string, fileUrl:string, priority:int}>, problems:array<int, array{url:string, reason:string, attachment_id:int}>}
	 */
	public function collect( \WC_Product $product ): array {
		$attachment_ids = $this->attachment_ids( $product );

		$images   = array();
		$problems = array();
		$seen     = array();
		$override = trim( $this->settings->get_string( Settings::IMAGE_OVERRIDE_URL ) );

		foreach ( $attachment_ids as $attachment_id ) {
			$url = $this->attachment_url( $attachment_id );

			if ( '' === $url ) {
				$problems[] = array(
					'url'           => '',
					'reason'        => 'missing_file',
					'attachment_id' => $attachment_id,
				);

				continue;
			}

			if ( '' !== $override ) {
				$url = $override;
			}

			// The same file can be attached twice (gallery plus featured image). Skipped for the override, where
			// every URL is equal by design.
			if ( '' === $override && isset( $seen[ $url ] ) ) {
				continue;
			}

			$seen[ $url ] = true;

			$problem = Rules::image_url_problem( $url );

			if ( '' !== $problem ) {
				$problems[] = array(
					'url'           => $url,
					'reason'        => $problem,
					'attachment_id' => $attachment_id,
				);

				continue;
			}

			$images[] = array(
				'fileName' => $this->file_name( $attachment_id, $url ),
				'fileUrl'  => $url,
				// Assigned after the loop so priorities stay contiguous even when entries are skipped.
				'priority' => 0,
			);

			if ( count( $images ) >= self::MAX_IMAGES ) {
				break;
			}
		}

		foreach ( $images as $index => $image ) {
			$images[ $index ]['priority'] = $index + 1;
		}

		if ( '' !== $override ) {
			$this->logger->info(
				'Test image URL override is active; all offer images use the placeholder URL.',
				array(
					'product_id'   => $product->get_id(),
					'override_url' => $override,
					'images'       => count( $images ),
				)
			);
		}

		if ( array() !== $problems ) {
			$this->logger->info(
				'Some product images cannot be sent to InPost.',
				array(
					'product_id' => $product->get_id(),
					'usable'     => count( $images ),
					'problems'   => array_map(
						static fn( array $p ): string => $p['reason'],
						$problems
					),
				)
			);
		}

		return array(
			'images'   => $images,
			'problems' => $problems,
		);
	}

	/**
	 * Fingerprint a product's currently resolvable image attachments.
	 *
	 * This deliberately uses the raw attachment URL and does not call the image-probing or logging paths used
	 * by collect(). The ordered attachment list is part of the fingerprint because it determines image priority
	 * in the payload.
	 *
	 * @param \WC_Product $product Product.
	 *
	 * @return string Stable fingerprint.
	 */
	public function fingerprint( \WC_Product $product ): string {
		$entries = array();

		foreach ( $this->attachment_ids( $product ) as $attachment_id ) {
			$url = wp_get_attachment_url( $attachment_id );

			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}

			$entries[] = $attachment_id . ':' . $url;
		}

		return md5( implode( '|', $entries ) );
	}

	/**
	 * A human-readable explanation for an image problem.
	 *
	 * @param string $reason Machine reason from Rules::image_url_problem().
	 */
	public static function explain( string $reason ): string {
		return match ( $reason ) {
			'not_https'        => __( 'Adres zdjęcia nie używa HTTPS — InPost odrzuci ofertę. Włącz HTTPS w sklepie albo ustaw alternatywny adres bazowy zdjęć w ustawieniach.', 'inpost-vonhalsky' ),
			'unreachable_host' => __( 'Adres zdjęcia wskazuje na host nieosiągalny z internetu (localhost, .local, .test lub adres prywatny). InPost musi móc pobrać plik.', 'inpost-vonhalsky' ),
			'malformed'        => __( 'Adres zdjęcia jest nieprawidłowy.', 'inpost-vonhalsky' ),
			'too_long'         => __( 'Adres zdjęcia przekracza 2048 znaków.', 'inpost-vonhalsky' ),
			'missing_file'     => __( 'Załącznik nie ma pliku — prawdopodobnie został usunięty z biblioteki mediów.', 'inpost-vonhalsky' ),
			'empty'            => __( 'Brak adresu zdjęcia.', 'inpost-vonhalsky' ),
			default            => __( 'Zdjęcia nie można wysłać.', 'inpost-vonhalsky' ),
		};
	}

	/**
	 * A product's attachment ids, featured image first.
	 *
	 * @param \WC_Product $product Product.
	 *
	 * @return int[]
	 */
	private function attachment_ids( \WC_Product $product ): array {
		$ids = array();

		$featured = (int) $product->get_image_id();

		if ( $featured > 0 ) {
			$ids[] = $featured;
		}

		foreach ( (array) $product->get_gallery_image_ids() as $id ) {
			$ids[] = (int) $id;
		}

		// A variation usually has no gallery of its own; fall back to the parent so variations are not sent
		// imageless.
		if ( array() === $ids && $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );

			if ( $parent instanceof \WC_Product ) {
				return $this->attachment_ids( $parent );
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * The URL to send for an attachment.
	 *
	 * @param int $attachment_id Attachment id.
	 */
	private function attachment_url( int $attachment_id ): string {
		$url = wp_get_attachment_url( $attachment_id );

		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}

		return $this->rebase( $url );
	}

	/**
	 * Rewrite an attachment URL onto the configured image base.
	 *
	 * Only the scheme and host are replaced; the path is preserved, because that is what identifies the file.
	 *
	 * @param string $url Original URL.
	 */
	private function rebase( string $url ): string {
		$base = trim( $this->settings->get_string( Settings::IMAGE_BASE_URL ) );

		if ( '' === $base ) {
			return $url;
		}

		$base_parts = wp_parse_url( $base );
		$url_parts  = wp_parse_url( $url );

		if ( ! is_array( $base_parts ) || ! isset( $base_parts['host'] ) || ! is_array( $url_parts ) ) {
			return $url;
		}

		$scheme = strtolower( (string) ( $base_parts['scheme'] ?? 'https' ) );
		$host   = (string) $base_parts['host'];
		$port   = isset( $base_parts['port'] ) ? ':' . $base_parts['port'] : '';

		$path = (string) ( $url_parts['path'] ?? '' );

		// A base URL with a path prefix (e.g. a CDN mount point) is honoured.
		$prefix = rtrim( (string) ( $base_parts['path'] ?? '' ), '/' );

		return $scheme . '://' . $host . $port . $prefix . $path;
	}

	/**
	 * The file name to report.
	 *
	 * @param int    $attachment_id Attachment id.
	 * @param string $url           Attachment URL.
	 */
	private function file_name( int $attachment_id, string $url ): string {
		$file = get_attached_file( $attachment_id );

		$name = is_string( $file ) && '' !== $file
			? basename( $file )
			: basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );

		// The API caps the name at 500 characters.
		return Rules::clamp( $name, 500 );
	}
}
