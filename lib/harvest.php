<?php
/**
 * Reads data from the Harvest API v2. Nothing here writes to Harvest.
 *
 * @package HarvestInvoiceShelfMigration
 */

use GuzzleHttp\Client;

const HARVEST_API_BASE     = 'https://api.harvestapp.com/v2';
const HARVEST_PAGE_SIZE    = 2000;
const HARVEST_MAX_RETRIES  = 5;
const HARVEST_RETRY_WAIT   = 15;
const HARVEST_HTTP_OK      = 200;
const HARVEST_HTTP_LIMITED = 429;

/**
 * Sends one GET request to Harvest and returns the decoded JSON.
 *
 * Waits and tries again when Harvest says the rate limit was hit.
 *
 * @since 1.0.0
 *
 * @param string $url The full request URL.
 * @return array
 */
function harvest_request( string $url ): array {
	$client  = new Client(
		array(
			'http_errors' => false,
			'timeout'     => 60,
		)
	);
	$options = array(
		'headers' => array(
			'Authorization'      => 'Bearer ' . config_get( ENV_HARVEST_TOKEN ),
			'Harvest-Account-Id' => config_get( ENV_HARVEST_ACCOUNT_ID ),
			'User-Agent'         => config_get( ENV_HARVEST_USER_AGENT ),
		),
	);

	for ( $attempt = 1; $attempt <= HARVEST_MAX_RETRIES; $attempt++ ) {
		$response = $client->request( 'GET', $url, $options );
		$status   = $response->getStatusCode();

		if ( HARVEST_HTTP_LIMITED === $status ) {
			$wait = (int) ( $response->getHeaderLine( 'Retry-After' ) ?: HARVEST_RETRY_WAIT );
			out( 'Harvest rate limit reached. Waiting ' . $wait . ' seconds.' );
			sleep( $wait );
			continue;
		}

		if ( HARVEST_HTTP_OK !== $status ) {
			fail( __FUNCTION__, 'Harvest answered ' . $status . ' for ' . $url . ': ' . $response->getBody() );
		}

		$decoded = json_decode( (string) $response->getBody(), true );
		if ( ! is_array( $decoded ) ) {
			fail( __FUNCTION__, 'Harvest did not return JSON for ' . $url );
		}

		return $decoded;
	}

	fail( __FUNCTION__, 'Harvest kept refusing the request after ' . HARVEST_MAX_RETRIES . ' tries: ' . $url );
}

/**
 * Reads every page of one Harvest list.
 *
 * @since 1.0.0
 *
 * @param string $path           The endpoint path, such as /clients.
 * @param string $collection_key The key that holds the list in the response.
 * @return array
 */
function harvest_get_all( string $path, string $collection_key ): array {
	$url     = HARVEST_API_BASE . $path . '?per_page=' . HARVEST_PAGE_SIZE;
	$records = array();

	while ( null !== $url ) {
		$page    = harvest_request( $url );
		$records = array_merge( $records, $page[ $collection_key ] ?? array() );
		$url     = $page['links']['next'] ?? null;
	}

	out( 'Harvest ' . $path . ': ' . count( $records ) . ' records.' );
	return $records;
}

/**
 * Reads all clients.
 *
 * @since 1.0.0
 *
 * @return array
 */
function harvest_get_clients(): array {
	$clients = harvest_get_all( '/clients', 'clients' );
	return $clients;
}

/**
 * Reads all client contacts.
 *
 * @since 1.0.0
 *
 * @return array
 */
function harvest_get_contacts(): array {
	$contacts = harvest_get_all( '/contacts', 'contacts' );
	return $contacts;
}

/**
 * Reads all projects.
 *
 * @since 1.0.0
 *
 * @return array
 */
function harvest_get_projects(): array {
	$projects = harvest_get_all( '/projects', 'projects' );
	return $projects;
}

/**
 * Reads all invoices, including their line items.
 *
 * @since 1.0.0
 *
 * @return array
 */
function harvest_get_invoices(): array {
	$invoices = harvest_get_all( '/invoices', 'invoices' );
	return $invoices;
}

/**
 * Reads all time entries.
 *
 * @since 1.0.0
 *
 * @return array
 */
function harvest_get_time_entries(): array {
	$entries = harvest_get_all( '/time_entries', 'time_entries' );
	return $entries;
}
