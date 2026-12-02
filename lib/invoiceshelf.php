<?php
/**
 * Writes data to the InvoiceShelf API.
 *
 * @package HarvestInvoiceShelfMigration
 */

use GuzzleHttp\Client;

const INVOICESHELF_API_PATH = '/api/v1';

/**
 * Sends one request to InvoiceShelf and returns the decoded JSON.
 *
 * Any answer other than a success stops the script with InvoiceShelf's message.
 *
 * @since 1.0.0
 *
 * @param string $method HTTP method.
 * @param string $path   Path after /api/v1, starting with a slash.
 * @param array  $body   JSON body for POST requests.
 * @return array
 */
function invoiceshelf_request( string $method, string $path, array $body = array() ): array {
	$client  = new Client(
		array(
			'http_errors' => false,
			'timeout'     => 120,
		)
	);
	$url     = rtrim( config_get( ENV_INVOICESHELF_URL ), '/' ) . INVOICESHELF_API_PATH . $path;
	$headers = array(
		'Authorization' => 'Bearer ' . config_get( ENV_INVOICESHELF_TOKEN ),
		'Accept'        => 'application/json',
	);

	$company = config_get( ENV_INVOICESHELF_COMPANY, '' );
	if ( '' !== $company ) {
		$headers['company'] = $company;
	}

	$options = array( 'headers' => $headers );
	if ( 'POST' === $method ) {
		$options['json'] = $body;
	}

	$response = $client->request( $method, $url, $options );
	$status   = $response->getStatusCode();

	if ( $status < 200 || $status >= 300 ) {
		fail( __FUNCTION__, 'InvoiceShelf answered ' . $status . ' for ' . $method . ' ' . $path . ': ' . $response->getBody() );
	}

	$decoded = json_decode( (string) $response->getBody(), true );
	if ( ! is_array( $decoded ) ) {
		$decoded = array();
	}

	return $decoded;
}

/**
 * Creates a record and returns the whole response.
 *
 * @since 1.0.0
 *
 * @param string $path    Collection path, such as /customers.
 * @param array  $payload The record to create.
 * @return array
 */
function invoiceshelf_create( string $path, array $payload ): array {
	$response = invoiceshelf_request( 'POST', $path, $payload );
	return $response;
}

/**
 * Pulls the new record's id out of a create response.
 *
 * @since 1.0.0
 *
 * @param array $response The decoded create response.
 * @return int
 */
function response_id( array $response ): int {
	if ( ! isset( $response['data']['id'] ) ) {
		fail( __FUNCTION__, 'The response had no data.id: ' . json_encode( $response ) );
	}

	$id = (int) $response['data']['id'];
	return $id;
}

/**
 * Marks an invoice as sent. Does not send email.
 *
 * @since 1.0.0
 *
 * @param int $invoice_id The InvoiceShelf invoice id.
 * @return void
 */
function invoiceshelf_mark_sent( int $invoice_id ): void {
	invoiceshelf_request( 'POST', '/invoices/' . $invoice_id . '/status', array( 'status' => 'SENT' ) );
}

/**
 * Creates a credit note that reverses the whole invoice.
 *
 * @since 1.0.0
 *
 * @param int    $invoice_id The InvoiceShelf invoice id.
 * @param string $reason     The reason stored on the credit note.
 * @return void
 */
function invoiceshelf_write_off( int $invoice_id, string $reason ): void {
	invoiceshelf_request( 'POST', '/invoices/' . $invoice_id . '/credit-note', array( 'reason' => $reason ) );
}

/**
 * Links invoice lines to the time entries behind them.
 *
 * @since 1.0.0
 *
 * @param int   $invoice_id The InvoiceShelf invoice id.
 * @param array $items      Rows of invoice_item_id and entry_ids.
 * @return void
 */
function invoiceshelf_confirm_billing( int $invoice_id, array $items ): void {
	$payload = array(
		'invoice_id' => $invoice_id,
		'items'      => $items,
	);
	invoiceshelf_request( 'POST', '/tasks-projects/billing/confirm', $payload );
}
