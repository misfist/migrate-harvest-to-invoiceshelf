<?php
/**
 * Harvest to InvoiceShelf import.
 *
 * Usage:
 *   php import.php <step> [--execute] [--from=YYYY-MM-DD] [--invoice=NUMBER]
 *
 * Steps, in the order to run them:
 *   report     Reads Harvest only. Prints what would be imported and the checks.
 *   customers  One customer per Harvest client.
 *   projects   One project per Harvest project.
 *   tasks      One task per project and task pair used by the time entries.
 *   entries    The time entries. Set the module's rounding to 1 minute first.
 *   invoices   Invoices, marked sent, with payments and write-offs.
 *   confirm    Links invoice lines to their time entries.
 *
 * Without --execute a step only prints what it would do. Nothing is written to
 * InvoiceShelf. --from limits invoices to those issued on or after a date.
 * --invoice limits the run to one invoice number.
 *
 * @package HarvestInvoiceShelfMigration
 */

define( 'MIGRATION_ROOT', __DIR__ );

/**
 * Loads Composer's autoloader, or stops with a plain message when it is missing.
 *
 * The shared fail() helper is not available yet, because it is loaded by this
 * autoloader.
 *
 * @since 1.0.0
 *
 * @return void
 */
function require_autoloader(): void {
	$autoloader = __DIR__ . '/vendor/autoload.php';

	if ( ! is_readable( $autoloader ) ) {
		error_log( __FUNCTION__ . ': Dependencies are not installed. Run "composer install" in ' . __DIR__ . ' first.' );
		exit( 1 );
	}

	require $autoloader;
}

require_autoloader();

const STEP_FUNCTIONS = array(
	'report'    => 'step_report',
	'customers' => 'step_customers',
	'projects'  => 'step_projects',
	'tasks'     => 'step_tasks',
	'entries'   => 'step_entries',
	'invoices'  => 'step_invoices',
	'confirm'   => 'step_confirm',
);

/**
 * Reads the command line into the run options.
 *
 * @since 1.0.0
 *
 * @param array $arguments The raw command line arguments.
 * @return array
 */
function parse_arguments( array $arguments ): array {
	$context = array(
		'step'    => $arguments[1] ?? '',
		'execute' => false,
		'from'    => null,
		'invoice' => null,
	);

	foreach ( array_slice( $arguments, 2 ) as $argument ) {
		if ( '--execute' === $argument ) {
			$context['execute'] = true;
		} elseif ( str_starts_with( $argument, '--from=' ) ) {
			$context['from'] = substr( $argument, strlen( '--from=' ) );
		} elseif ( str_starts_with( $argument, '--invoice=' ) ) {
			$context['invoice'] = substr( $argument, strlen( '--invoice=' ) );
		} else {
			fail( __FUNCTION__, 'Unknown option: ' . $argument );
		}
	}

	return $context;
}

/**
 * Runs the step named on the command line.
 *
 * @since 1.0.0
 *
 * @param array $arguments The raw command line arguments.
 * @return void
 */
function main( array $arguments ): void {
	$context = parse_arguments( $arguments );

	if ( ! isset( STEP_FUNCTIONS[ $context['step'] ] ) ) {
		fail( __FUNCTION__, 'Choose a step: ' . implode( ', ', array_keys( STEP_FUNCTIONS ) ) );
	}

	config_load( MIGRATION_ROOT );

	out( ( $context['execute'] ? 'EXECUTING' : 'DRY RUN' ) . ': ' . $context['step'] );

	$function = STEP_FUNCTIONS[ $context['step'] ];
	$function( $context );
}

main( $argv );
