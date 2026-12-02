<?php
/**
 * Turns Harvest records into InvoiceShelf request bodies.
 *
 * These functions only transform data. They never call either API.
 *
 * @package HarvestInvoiceShelfMigration
 */

const INVOICE_STATE_DRAFT     = 'draft';
const INVOICE_STATE_OPEN      = 'open';
const INVOICE_STATE_PAID      = 'paid';
const INVOICE_STATE_CLOSED    = 'closed';
const RECIPIENT_STATUS_NONE   = 'none';
const SUBJECT_FIELD_SLUG      = 'CUSTOM_INVOICE_SUBJECT';
const WRITE_OFF_REASON        = 'Written off';
const PROJECT_IDENTIFIER_MAX  = 32;
const EXPECTED_CURRENCY       = 'USD';
const PROJECT_STATUS_ACTIVE   = 'ACTIVE';
const PROJECT_STATUS_ARCHIVED = 'ARCHIVED';

/**
 * Converts a dollar amount to whole cents.
 *
 * @since 1.0.0
 *
 * @param float|int|string $amount Dollars.
 * @return int
 */
function dollars_to_cents( $amount ): int {
	$cents = (int) round( (float) $amount * 100 );
	return $cents;
}

/**
 * Converts hours to whole minutes.
 *
 * @since 1.0.0
 *
 * @param float|int|string $hours Hours.
 * @return int
 */
function hours_to_minutes( $hours ): int {
	$minutes = (int) round( (float) $hours * 60 );
	return $minutes;
}

/**
 * Returns the hours that become a time entry's duration.
 *
 * @since 1.0.0
 *
 * @param array $entry A Harvest time entry.
 * @return float
 */
function entry_hours( array $entry ): float {
	$field = config_get( ENV_HOURS_FIELD, 'rounded_hours' );
	$hours = (float) ( $entry[ $field ] ?? $entry['hours'] );
	return $hours;
}

/**
 * Turns Harvest's plain-text notes into the HTML InvoiceShelf stores.
 *
 * @since 1.0.0
 *
 * @param string|null $notes Plain-text notes.
 * @return string|null Null when there is nothing to store.
 */
function notes_to_html( ?string $notes ): ?string {
	$trimmed = trim( (string) $notes );
	if ( '' === $trimmed ) {
		return null;
	}

	$escaped     = htmlspecialchars( $trimmed, ENT_QUOTES, 'UTF-8' );
	$normalized  = str_replace( "\r\n", "\n", $escaped );
	$with_breaks = nl2br( $normalized, false );
	$html        = '<p>' . $with_breaks . '</p>';

	return $html;
}

/**
 * Groups contacts under their client id.
 *
 * @since 1.0.0
 *
 * @param array $contacts All Harvest contacts.
 * @return array Client id => list of contacts.
 */
function group_contacts_by_client( array $contacts ): array {
	$grouped = array();

	foreach ( $contacts as $contact ) {
		$client_id               = $contact['client']['id'];
		$grouped[ $client_id ][] = $contact;
	}

	return $grouped;
}

/**
 * Picks the contact that receives invoices: the first one not marked "none".
 *
 * @since 1.0.0
 *
 * @param array $contacts One client's contacts.
 * @return array|null
 */
function pick_invoice_contact( array $contacts ): ?array {
	foreach ( $contacts as $contact ) {
		if ( RECIPIENT_STATUS_NONE !== $contact['invoice_recipient_status'] ) {
			return $contact;
		}
	}

	return null;
}

/**
 * Counts the contacts that receive invoices.
 *
 * @since 1.0.0
 *
 * @param array $contacts One client's contacts.
 * @return int
 */
function count_invoice_contacts( array $contacts ): int {
	$count = 0;

	foreach ( $contacts as $contact ) {
		if ( RECIPIENT_STATUS_NONE !== $contact['invoice_recipient_status'] ) {
			$count++;
		}
	}

	return $count;
}

/**
 * Builds the body for a new InvoiceShelf customer.
 *
 * @since 1.0.0
 *
 * @param array      $client  A Harvest client.
 * @param array|null $contact The client's invoice contact, if any.
 * @return array
 */
function build_customer_payload( array $client, ?array $contact ): array {
	$payload = array( 'name' => $client['name'] );

	if ( null !== $contact ) {
		$full_name = trim( $contact['first_name'] . ' ' . $contact['last_name'] );

		if ( '' !== (string) $contact['email'] ) {
			$payload['email'] = $contact['email'];
		}
		if ( '' !== $full_name ) {
			$payload['contact_name'] = $full_name;
		}
		if ( '' !== (string) $contact['phone_office'] ) {
			$payload['phone'] = $contact['phone_office'];
		}
	}

	return $payload;
}

/**
 * Builds the body for a new project.
 *
 * @since 1.0.0
 *
 * @param array $project     A Harvest project.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @return array
 */
function build_project_payload( array $project, int $customer_id ): array {
	$payload = array(
		'name'        => $project['name'],
		'customer_id' => $customer_id,
		'status'      => $project['is_active'] ? PROJECT_STATUS_ACTIVE : PROJECT_STATUS_ARCHIVED,
	);

	if ( '' !== (string) ( $project['code'] ?? '' ) ) {
		$payload['identifier'] = substr( $project['code'], 0, PROJECT_IDENTIFIER_MAX );
	}
	if ( null !== ( $project['hourly_rate'] ?? null ) ) {
		$payload['default_rate'] = dollars_to_cents( $project['hourly_rate'] );
	}

	return $payload;
}

/**
 * Builds the body for a new task.
 *
 * @since 1.0.0
 *
 * @param array $entry       A Harvest time entry that uses the task.
 * @param int   $project_id  The InvoiceShelf project id.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @return array
 */
function build_task_payload( array $entry, int $project_id, int $customer_id ): array {
	$payload = array(
		'name'        => $entry['task']['name'],
		'project_id'  => $project_id,
		'customer_id' => $customer_id,
	);

	return $payload;
}

/**
 * Builds the body for a new time entry.
 *
 * @since 1.0.0
 *
 * @param array $entry   A Harvest time entry.
 * @param int   $task_id The InvoiceShelf task id.
 * @return array
 */
function build_time_entry_payload( array $entry, int $task_id ): array {
	$payload = array(
		'task_id'          => $task_id,
		'started_at'       => $entry['spent_date'],
		'duration_minutes' => hours_to_minutes( entry_hours( $entry ) ),
		'description'      => $entry['notes'],
		'billable'         => (bool) $entry['billable'],
	);

	if ( null !== $entry['billable_rate'] ) {
		$payload['rate'] = dollars_to_cents( $entry['billable_rate'] );
	}

	return $payload;
}

/**
 * Builds the body for a new invoice.
 *
 * Credit lines keep their negative price. InvoiceShelf recalculates the totals,
 * so the totals sent here only need to be present.
 *
 * @since 1.0.0
 *
 * @param array $invoice     A Harvest invoice with its line items.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @return array
 */
function build_invoice_payload( array $invoice, int $customer_id ): array {
	$items = array();

	foreach ( $invoice['line_items'] as $line ) {
		$items[] = array(
			'name'          => $line['description'],
			'quantity'      => (float) $line['quantity'],
			'price'         => dollars_to_cents( $line['unit_price'] ),
			'discount_type' => 'fixed',
			'discount'      => 0,
			'discount_val'  => 0,
			'tax'           => 0,
		);
	}

	$total = dollars_to_cents( $invoice['amount'] );

	$payload = array(
		'invoice_date'  => $invoice['issue_date'],
		'due_date'      => $invoice['due_date'],
		'customer_id'   => $customer_id,
		'invoice_number' => $invoice['number'],
		'exchange_rate' => 1,
		'discount'      => 0,
		'discount_val'  => 0,
		'sub_total'     => $total,
		'total'         => $total,
		'tax'           => 0,
		'template_name' => config_get( ENV_TEMPLATE_NAME, 'invoice1' ),
		'notes'         => notes_to_html( $invoice['notes'] ),
		'customFields'  => array(
			array(
				'slug'  => SUBJECT_FIELD_SLUG,
				'value' => (string) $invoice['subject'],
			),
		),
		'items'         => $items,
	);

	return $payload;
}

/**
 * Builds the body for a payment that covers a whole invoice.
 *
 * @since 1.0.0
 *
 * @param array $invoice     A paid Harvest invoice.
 * @param int   $customer_id The InvoiceShelf customer id.
 * @param int   $invoice_id  The InvoiceShelf invoice id.
 * @return array
 */
function build_payment_payload( array $invoice, int $customer_id, int $invoice_id ): array {
	$amount = dollars_to_cents( $invoice['amount'] );

	$payload = array(
		'payment_date'   => $invoice['paid_date'],
		'customer_id'    => $customer_id,
		'amount'         => $amount,
		'payment_number' => $invoice['number'],
		'allocations'    => array(
			array(
				'invoice_id' => $invoice_id,
				'amount'     => $amount,
			),
		),
	);

	return $payload;
}

/**
 * Lists things in a Harvest invoice that this import does not carry over.
 *
 * @since 1.0.0
 *
 * @param array $invoice A Harvest invoice.
 * @return array List of warning strings.
 */
function invoice_warnings( array $invoice ): array {
	$warnings = array();

	if ( 0.0 !== (float) $invoice['tax_amount'] || 0.0 !== (float) $invoice['tax2_amount'] ) {
		$warnings[] = 'has tax, which is not imported';
	}
	if ( 0.0 !== (float) $invoice['discount_amount'] ) {
		$warnings[] = 'has a discount, which is not imported';
	}
	if ( EXPECTED_CURRENCY !== $invoice['currency'] ) {
		$warnings[] = 'is in ' . $invoice['currency'];
	}

	$line_total = 0;
	foreach ( $invoice['line_items'] as $line ) {
		$line_total += dollars_to_cents( $line['unit_price'] * $line['quantity'] );
	}
	if ( $line_total !== dollars_to_cents( $invoice['amount'] ) ) {
		$warnings[] = 'lines add up to ' . $line_total . ' cents but Harvest says ' . dollars_to_cents( $invoice['amount'] );
	}

	return $warnings;
}

/**
 * Groups time entries by project and task.
 *
 * @since 1.0.0
 *
 * @param array $entries Harvest time entries.
 * @return array Key "projectId:taskId" => project code, task name and entries.
 */
function group_entries_by_project_task( array $entries ): array {
	$groups = array();

	foreach ( $entries as $entry ) {
		$key = task_key( $entry );

		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = array(
				'key'          => $key,
				'project_code' => (string) ( $entry['project']['code'] ?? '' ),
				'task_name'    => $entry['task']['name'],
				'entries'      => array(),
			);
		}

		$groups[ $key ]['entries'][] = $entry;
	}

	return $groups;
}

/**
 * Returns the key that identifies a project and task pair.
 *
 * @since 1.0.0
 *
 * @param array $entry A Harvest time entry.
 * @return string
 */
function task_key( array $entry ): string {
	$key = $entry['project']['id'] . ':' . $entry['task']['id'];
	return $key;
}

/**
 * Finds the one group of time entries that an invoice line was built from.
 *
 * Harvest writes lines like "[CODE] Project: Task (date range)", so a group
 * matches when the line holds its project code and ": Task name". A line that
 * matches no group, or more than one, returns null.
 *
 * @since 1.0.0
 *
 * @param array $line   A Harvest invoice line.
 * @param array $groups Output of group_entries_by_project_task().
 * @return array|null
 */
function find_group_for_line( array $line, array $groups ): ?array {
	$description = (string) $line['description'];
	$matches     = array();

	foreach ( $groups as $group ) {
		$has_code = '' === $group['project_code'] || str_contains( $description, '[' . $group['project_code'] . ']' );
		$has_task = str_contains( $description, ': ' . $group['task_name'] . ' (' )
			|| str_ends_with( $description, ': ' . $group['task_name'] );

		if ( $has_code && $has_task ) {
			$matches[] = $group;
		}
	}

	if ( 1 !== count( $matches ) ) {
		return null;
	}

	return $matches[0];
}

/**
 * Adds up one hours field across a list of entries.
 *
 * @since 1.0.0
 *
 * @param array  $entries Harvest time entries.
 * @param string $field   hours or rounded_hours.
 * @return float
 */
function sum_entry_hours( array $entries, string $field ): float {
	$total = 0.0;

	foreach ( $entries as $entry ) {
		$total += (float) $entry[ $field ];
	}

	return $total;
}
