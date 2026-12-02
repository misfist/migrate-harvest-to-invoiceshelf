<?php
/**
 * The import steps, in the order they are run. Each step is safe to run again,
 * and none of them write to InvoiceShelf unless the script was started with
 * --execute. The functions the steps share are in helpers.php.
 *
 * @package HarvestInvoiceShelfMigration
 */

/**
 * Reads Harvest only and prints what the import would do, plus the checks that
 * decide which hours field to use. Never writes anywhere.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_report( array $context ): void {
	$clients  = harvest_get_clients();
	$contacts = group_contacts_by_client( harvest_get_contacts() );
	$all      = harvest_get_invoices();
	$invoices = select_invoices( $all, $context );
	$entries  = harvest_get_time_entries();
	$chosen   = select_entries( $entries, $invoices, $context );

	report_clients( $clients, $contacts );
	report_invoices( $all, $invoices );
	out( 'Time entries to import: ' . count( $chosen ) . ' of ' . count( $entries ) . '.' );
	report_lines( $invoices, $entries );
}

/**
 * Creates a customer for every Harvest client.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_customers( array $context ): void {
	$state     = state_load();
	$clients   = harvest_get_clients();
	$by_client = group_contacts_by_client( harvest_get_contacts() );

	foreach ( $clients as $client ) {
		$key = (string) $client['id'];

		if ( isset( $state[ STATE_CUSTOMERS ][ $key ] ) ) {
			out( 'Customer exists: ' . $client['name'] );
			continue;
		}

		assert_expected_currency( $client );

		$contact = pick_invoice_contact( $by_client[ $client['id'] ] ?? array() );
		$payload = build_customer_payload( $client, $contact );

		if ( ! $context['execute'] ) {
			out( 'Would create customer: ' . json_encode( $payload ) );
			continue;
		}

		$response                         = invoiceshelf_create( '/customers', $payload );
		$state[ STATE_CUSTOMERS ][ $key ] = response_id( $response );
		state_save( $state );
		out( 'Created customer: ' . $client['name'] );
	}
}

/**
 * Creates a project for every Harvest project.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_projects( array $context ): void {
	$state    = state_load();
	$projects = harvest_get_projects();

	foreach ( $projects as $project ) {
		$key = (string) $project['id'];

		if ( isset( $state[ STATE_PROJECTS ][ $key ] ) ) {
			out( 'Project exists: ' . $project['name'] );
			continue;
		}

		$customer_id = lookup_id( $state, STATE_CUSTOMERS, $project['client']['id'], $context['execute'], 'customer' );
		$payload     = build_project_payload( $project, $customer_id );

		if ( ! $context['execute'] ) {
			out( 'Would create project: ' . json_encode( $payload ) );
			continue;
		}

		$response                        = invoiceshelf_create( '/tasks-projects/projects', $payload );
		$state[ STATE_PROJECTS ][ $key ] = response_id( $response );
		state_save( $state );
		out( 'Created project: ' . $project['name'] );
	}
}

/**
 * Creates one task for each project and task pair used by the time entries.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_tasks( array $context ): void {
	$state    = state_load();
	$invoices = select_invoices( harvest_get_invoices(), $context );
	$entries  = select_entries( harvest_get_time_entries(), $invoices, $context );
	$groups   = group_entries_by_project_task( $entries );

	foreach ( $groups as $key => $group ) {
		if ( isset( $state[ STATE_TASKS ][ $key ] ) ) {
			continue;
		}

		$entry       = $group['entries'][0];
		$project_id  = lookup_id( $state, STATE_PROJECTS, $entry['project']['id'], $context['execute'], 'project' );
		$customer_id = lookup_id( $state, STATE_CUSTOMERS, $entry['client']['id'], $context['execute'], 'customer' );
		$payload     = build_task_payload( $entry, $project_id, $customer_id );

		if ( ! $context['execute'] ) {
			out( 'Would create task: ' . json_encode( $payload ) );
			continue;
		}

		$response                     = invoiceshelf_create( '/tasks-projects/tasks', $payload );
		$state[ STATE_TASKS ][ $key ] = response_id( $response );
		state_save( $state );
		out( 'Created task: ' . $group['task_name'] . ' (' . $key . ')' );
	}
}

/**
 * Creates the time entries. The module's rounding increment must be 1 minute
 * while this runs, or InvoiceShelf rounds the durations again.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_entries( array $context ): void {
	$state    = state_load();
	$invoices = select_invoices( harvest_get_invoices(), $context );
	$entries  = select_entries( harvest_get_time_entries(), $invoices, $context );
	$created  = 0;

	foreach ( $entries as $entry ) {
		$key = (string) $entry['id'];

		if ( isset( $state[ STATE_ENTRIES ][ $key ] ) ) {
			continue;
		}

		$task_id = lookup_id( $state, STATE_TASKS, task_key( $entry ), $context['execute'], 'task' );
		$payload = build_time_entry_payload( $entry, $task_id );

		if ( ! $context['execute'] ) {
			$created++;
			continue;
		}

		$response                       = invoiceshelf_create( '/tasks-projects/time-entries', $payload );
		$state[ STATE_ENTRIES ][ $key ] = response_id( $response );
		$created++;

		if ( 0 === $created % 50 ) {
			state_save( $state );
			out( 'Created ' . $created . ' time entries so far.' );
		}
	}

	state_save( $state );
	out( ( $context['execute'] ? 'Created ' : 'Would create ' ) . $created . ' time entries.' );
}

/**
 * Creates the invoices, marks them sent, and records payments and write-offs.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_invoices( array $context ): void {
	$state    = state_load();
	$invoices = select_invoices( harvest_get_invoices(), $context );

	foreach ( $invoices as $invoice ) {
		$key         = (string) $invoice['id'];
		$record      = $state[ STATE_INVOICES ][ $key ] ?? array();
		$customer_id = lookup_id( $state, STATE_CUSTOMERS, $invoice['client']['id'], $context['execute'], 'customer' );

		if ( ! $context['execute'] ) {
			$verb = isset( $record['id'] ) ? 'Already imported' : 'Would import';
			out( $verb . ' invoice ' . $invoice['number'] . ' (' . $invoice['state'] . ', ' . count( $invoice['line_items'] ) . ' lines).' );
			continue;
		}

		if ( ! isset( $record['id'] ) ) {
			$payload  = build_invoice_payload( $invoice, $customer_id );
			$response = invoiceshelf_create( '/invoices', $payload );
			$record   = array(
				'id'          => response_id( $response ),
				'item_ids'    => extract_item_ids( $response, $payload ),
				'sent'        => false,
				'paid'        => false,
				'written_off' => false,
				'confirmed'   => false,
			);

			$state[ STATE_INVOICES ][ $key ] = $record;
			state_save( $state );
			out( 'Created invoice ' . $invoice['number'] );
		}

		if ( ! $record['sent'] ) {
			invoiceshelf_mark_sent( $record['id'] );
			$record['sent'] = true;
		}

		if ( INVOICE_STATE_PAID === $invoice['state'] && ! $record['paid'] ) {
			invoiceshelf_create( '/payments', build_payment_payload( $invoice, $customer_id, $record['id'] ) );
			$record['paid'] = true;
			out( 'Recorded payment for invoice ' . $invoice['number'] );
		}

		if ( INVOICE_STATE_CLOSED === $invoice['state'] && ! $record['written_off'] ) {
			invoiceshelf_write_off( $record['id'], WRITE_OFF_REASON );
			$record['written_off'] = true;
			out( 'Wrote off invoice ' . $invoice['number'] );
		}

		$state[ STATE_INVOICES ][ $key ] = $record;
		state_save( $state );
	}
}

/**
 * Links each invoice line to its time entries so the time shows as invoiced.
 *
 * Run this after the invoices and time entries exist.
 *
 * @since 1.0.0
 *
 * @param array $context The run options.
 * @return void
 */
function step_confirm( array $context ): void {
	$state      = state_load();
	$invoices   = select_invoices( harvest_get_invoices(), $context );
	$by_invoice = group_entries_by_invoice( harvest_get_time_entries() );

	foreach ( $invoices as $invoice ) {
		$key    = (string) $invoice['id'];
		$record = $state[ STATE_INVOICES ][ $key ] ?? array();

		if ( ! isset( $record['id'] ) ) {
			out( 'Skipping invoice ' . $invoice['number'] . ': not imported yet.' );
			continue;
		}
		if ( $record['confirmed'] ) {
			continue;
		}

		$items = build_confirm_items( $invoice, $record, $by_invoice[ $invoice['id'] ] ?? array(), $state );

		if ( array() === $items ) {
			out( 'Invoice ' . $invoice['number'] . ': no time entries to link.' );
			continue;
		}

		if ( ! $context['execute'] ) {
			out( 'Would link ' . count( $items ) . ' lines of invoice ' . $invoice['number'] . ' to time entries.' );
			continue;
		}

		invoiceshelf_confirm_billing( $record['id'], $items );
		$state[ STATE_INVOICES ][ $key ]['confirmed'] = true;
		state_save( $state );
		out( 'Linked ' . count( $items ) . ' lines of invoice ' . $invoice['number'] . '.' );
	}
}
