<?php
/**
 * Remembers which Harvest records already exist in InvoiceShelf.
 *
 * The state file maps each Harvest id to the InvoiceShelf id it became, so a step
 * can be run again without creating duplicates.
 *
 * @package HarvestInvoiceShelfMigration
 */

const STATE_CUSTOMERS = 'customers';
const STATE_PROJECTS  = 'projects';
const STATE_TASKS     = 'tasks';
const STATE_ENTRIES   = 'entries';
const STATE_INVOICES  = 'invoices';

/**
 * Returns the path of the state file.
 *
 * @since 1.0.0
 *
 * @return string
 */
function state_path(): string {
	$path = MIGRATION_ROOT . '/state/state.json';
	return $path;
}

/**
 * Loads the saved state, or an empty one on the first run.
 *
 * @since 1.0.0
 *
 * @return array
 */
function state_load(): array {
	$empty = array(
		STATE_CUSTOMERS => array(),
		STATE_PROJECTS  => array(),
		STATE_TASKS     => array(),
		STATE_ENTRIES   => array(),
		STATE_INVOICES  => array(),
	);

	if ( ! file_exists( state_path() ) ) {
		return $empty;
	}

	$decoded = json_decode( (string) file_get_contents( state_path() ), true );
	if ( ! is_array( $decoded ) ) {
		fail( __FUNCTION__, 'The state file is not valid JSON: ' . state_path() );
	}

	$state = array_merge( $empty, $decoded );
	return $state;
}

/**
 * Saves the state to disk.
 *
 * @since 1.0.0
 *
 * @param array $state The state to save.
 * @return void
 */
function state_save( array $state ): void {
	$directory = dirname( state_path() );
	if ( ! is_dir( $directory ) ) {
		mkdir( $directory, 0775, true );
	}

	file_put_contents( state_path(), json_encode( $state, JSON_PRETTY_PRINT ) );
}
