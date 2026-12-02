<?php
/**
 * Configuration helpers.
 *
 * @package HarvestInvoiceShelfMigration
 */

use Dotenv\Dotenv;

const ENV_HARVEST_TOKEN        = 'HARVEST_TOKEN';
const ENV_HARVEST_ACCOUNT_ID   = 'HARVEST_ACCOUNT_ID';
const ENV_HARVEST_USER_AGENT   = 'HARVEST_USER_AGENT';
const ENV_HOURS_FIELD          = 'HARVEST_HOURS_FIELD';
const ENV_INVOICESHELF_URL     = 'INVOICESHELF_URL';
const ENV_INVOICESHELF_TOKEN   = 'INVOICESHELF_TOKEN';
const ENV_INVOICESHELF_COMPANY = 'INVOICESHELF_COMPANY_ID';
const ENV_TEMPLATE_NAME        = 'INVOICESHELF_TEMPLATE_NAME';

/**
 * Loads the .env file from the project root.
 *
 * @since 1.0.0
 *
 * @param string $root Absolute path to the project root.
 * @return void
 */
function config_load( string $root ): void {
	$dotenv = Dotenv::createImmutable( $root );
	$dotenv->load();
}

/**
 * Reads one setting. A missing setting without a default stops the script.
 *
 * @since 1.0.0
 *
 * @param string      $key     The setting name.
 * @param string|null $default Value to use when the setting is empty.
 * @return string
 */
function config_get( string $key, ?string $default = null ): string {
	$value = $_ENV[ $key ] ?? getenv( $key );

	if ( false === $value || null === $value || '' === $value ) {
		if ( null === $default ) {
			fail( __FUNCTION__, 'The setting ' . $key . ' is missing from .env.' );
		}
		return $default;
	}

	$text = (string) $value;
	return $text;
}

/**
 * Logs a message and stops the script.
 *
 * @since 1.0.0
 *
 * @param string $where   The function that failed.
 * @param string $message What went wrong.
 * @return never
 */
function fail( string $where, string $message ): never {
	error_log( $where . ': ' . $message );
	exit( 1 );
}

/**
 * Prints one line of progress.
 *
 * @since 1.0.0
 *
 * @param string $line The text to print.
 * @return void
 */
function out( string $line ): void {
	echo $line . PHP_EOL;
}
