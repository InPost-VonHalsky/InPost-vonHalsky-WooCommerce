<?php
/**
 * The /organizations endpoint.
 *
 * @package Inpost\VonHalsky
 */

declare( strict_types=1 );

namespace Inpost\VonHalsky\Organization;

use Inpost\VonHalsky\Api\ApiResponse;
use Inpost\VonHalsky\Api\HttpClient;
use Inpost\VonHalsky\Config\Settings;
use Inpost\VonHalsky\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Reads organizations over plain HTTP.
 *
 * This endpoint is absent from the SDK, and it does not live where the rest of the API does: the list
 * sits at the API host ROOT, not under /inpsa/v1. Settings::organizations_url() strips the /inpsa suffix
 * for exactly this reason (Magento does the same with a regex, and it is easy to miss).
 *
 * Uses HttpClient (wp_remote_*) rather than Guzzle: no streaming, no PSR-7, no SDK models — nothing here
 * needs Guzzle, and using the site's HTTP stack means its proxy and filter configuration applies.
 */
final class OrganizationApiClient {

	/**
	 * Shorter than the general API timeout: this call gates the settings screen, and a slow answer
	 * should degrade to "couldn't refresh" rather than stall the page.
	 */
	private const TIMEOUT = 10;

	/**
	 * Constructor.
	 *
	 * @param Settings   $settings Settings.
	 * @param HttpClient $http     HTTP client.
	 * @param Logger     $logger   Logger.
	 */
	public function __construct(
		private Settings $settings,
		private HttpClient $http,
		private Logger $logger
	) {}

	/**
	 * Every organization the authenticated account can use.
	 *
	 * @return array<int, array{organization_id:string, name:string, type:string, status:string, is_active:bool}>
	 */
	public function list_all(): array {
		$url = $this->settings->organizations_url();

		if ( '' === $url ) {
			return array();
		}

		$response = $this->http->get(
			$url,
			array(
				'timeout'   => self::TIMEOUT,
				'operation' => 'organizations.list',
				'language'  => $this->settings->api_language(),
			)
		);

		if ( ! $response->success ) {
			$this->logger->warning(
				'Could not fetch organizations.',
				array(
					'status' => $response->status_code,
					'error'  => $response->error,
					'url'    => $url,
				)
			);

			return array();
		}

		$rows = OrganizationNormalizer::normalize_list( $response->data );

		if ( array() === $rows ) {
			// Distinguish "no organizations" from "a shape we do not understand" — the latter is a bug we
			// need to see, and logging only the key names keeps company data out of the log.
			$this->logger->warning(
				'The organizations response yielded no usable rows.',
				array( 'shape' => OrganizationNormalizer::describe_shape( $response->data ) )
			);
		}

		return $rows;
	}

	/**
	 * One organization by id.
	 *
	 * Unlike the list, this one IS under /v1.
	 *
	 * @param string $organization_id Organization id.
	 *
	 * @return array{organization_id:string, name:string, type:string, status:string, is_active:bool}|null
	 */
	public function get( string $organization_id ): ?array {
		if ( '' === $organization_id ) {
			return null;
		}

		$url = $this->settings->api_url() . '/v1/organizations/' . rawurlencode( $organization_id );

		$response = $this->http->get(
			$url,
			array(
				'timeout'   => self::TIMEOUT,
				'operation' => 'organizations.get',
				'language'  => $this->settings->api_language(),
			)
		);

		if ( ! $response->success ) {
			$this->logger->info(
				'Could not fetch a single organization.',
				array(
					'organization_id' => $organization_id,
					'status'          => $response->status_code,
				)
			);

			return null;
		}

		return OrganizationNormalizer::normalize_one( $response->data, $organization_id );
	}

	/**
	 * Whether the endpoint answers at all. Used by the status screen.
	 */
	public function ping(): ApiResponse {
		return $this->http->get(
			$this->settings->organizations_url(),
			array(
				'timeout'   => self::TIMEOUT,
				'operation' => 'organizations.ping',
			)
		);
	}
}
