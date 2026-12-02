<?php
/**
 * Helpers used by the import steps.
 *
 * @package HarvestInvoiceShelfMigration
 */

const LINE_PREVIEW_LENGTH = 70;

/**
 * Picks the invoices to import: not drafts, and inside the --from and --invoice options.
 *
 * @since 1.0.0
 *
 * @param array $invoices All Harvest invoices.
 * @param array $context  The run options.
 * @return array Invoices in issue date order.
 */
function select_invoices( array $invoices, array $context ): array {
	$selected = array();

	foreach ( $invoices as $invoice ) {
		if ( INVOICE_STATE_DRAFT === $invoice['state'] ) {
			continue;
		}
		if ( null !== $context['from'] && $invoice['issue_date'] < $context['from'] ) {
			continue;
		}
		if ( null !== $context['invoice'] && $invoice['number'] !== $context['invoice'] ) {
			continue;
		}
		$selected[] = $invoice;
	}

	usort( $selected, 'compare_invoices' );

	return $selected;
}

/**
 * Orders invoices by issue date, then id.
 *
 * @since 1.0.0
 *
 * @param array $left  A Harvest invoice.
 * @param array $right A Harvest invoice.
 * @return int
 */
function compare_invoices( array $left, array $right ): int {
	$result = array( $left['issue_date'], $left['id'] ) <=> array( $right['issue_date'], $right['id'] );
	return $result;
}

/**
 * Picks the time entries to import.
 *
 * An entry is imported when it was billed on a selected invoice, or when it is
 * unbilled and not older than --from. Running timers are skipped.
 *
 * @since 1.0.0
 *
 * @param array $entries  All Harvest time entries.
 * @param array $invoices The selected invoices.
 * @param array $context  The run options.
 * @return array
 */
function select_entries( array $entries, array $invoices, array $context ): array {
	$invoice_ids = array();
	foreach ( $invoices as $invoice ) {
		$invoice_ids[ $invoice['id'] ] = true;
	}

	$selected = array();

	foreach ( $entries as $entry ) {
		if ( $entry['is_running'] ) {
			continue;
		}

		$invoice_id = $entry['invoice']['id'] ?? null;

		if ( null !== $invoice_id ) {
			if ( isset( $invoice_ids[ $invoice_id ] ) ) {
				$selected[] = $entry;
			}
			continue;
		}

		if ( null === $context['from'] || $entry['spent_date'] >= $context['from'] ) {
			$selected[] = $entry;
		}
	}

	return $selected;
}

/**
 * Groups time entries under the Harvest invoice they were billed on.
 *
 * @since 1.0.0
 *
 * @param array $entries Harvest time entries.
 * @return array Invoice id => entries.
 */
function group_entries_by_invoice( array $entries ): array {
	$grouped = array();

	foreach ( $entries as $entry ) {
		$invoice_id = $entry['invoice']['id'] ?? null;
		if ( null !== $invoice_id ) {
			$grouped[ $invoice_id ][] = $entry;
		}
	}

	return $grouped;
}

/**
 * Looks up the InvoiceShelf id for a Harvest id.
 *
 * A dry run has not created anything yet, so a missing id returns 0 there.
 * A real run stops, because an earlier step has not been run.
 *
 * @since 1.0.0
 *
 * @param array      $state      The saved state.
 * @param string     $section    Which section of the state to look in.
 * @param int|string $harvest_id The Harvest id.
 * @param bool       $execute    Whether this is a real run.
 * @param string     $what       A label for the error message.
 * @return int
 */
function lookup_id( array $state, string $section, $harvest_id, bool $execute, string $what ): int {
	$key = (string) $harvest_id;

	if ( isset( $state[ $section ][ $key ] ) ) {
		$id = (int) $state[ $section ][ $key ];
		return $id;
	}

	if ( $execute ) {
		fail( __FUNCTION__, 'No ' . $what . ' is saved for Harvest id ' . $key . '. Run the earlier step first.' );
	}

	return 0;
}

/**
 * Stops when a client is not in the expected currency.
 *
 * @since 1.0.0
 *
 * @param array $client A Harvest client.
 * @return void
 */
function assert_expected_currency( array $client ): void {
	if ( EXPECTED_CURRENCY !== $client['currency'] ) {
		fail( __FUNCTION__, 'Client "' . $client['name'] . '" is in ' . $client['currency'] . ', not ' . EXPECTED_CURRENCY . '.' );
	}
}

/**
 * Shortens a line description for display.
 *
 * @since 1.0.0
 *
 * @param string $text The description.
 * @return string
 */
function preview( string $text ): string {
	$short = mb_strimwidth( $text, 0, LINE_PREVIEW_LENGTH, '...' );
	return $short;
}

/**
 * Prints client problems: other currencies, and contact choices.
 *
 * @since 1.0.0
 *
 * @param array $clients  Harvest clients.
 * @param array $contacts Contacts grouped by client id.
 * @return void
 */
function report_clients( array $clients, array $contacts ): void {
	out( '--- Clients: ' . count( $clients ) );

	foreach ( $clients as $client ) {
		$client_contacts = $contacts[ $client['id'] ] ?? array();
		$recipients      = count_invoice_contacts( $client_contacts );

		if ( EXPECTED_CURRENCY !== $client['currency'] ) {
			out( '  ' . $client['name'] . ' is in ' . $client['currency'] . '.' );
		}
		if ( 0 === $recipients ) {
			out( '  ' . $client['name'] . ' has no invoice contact, so no email.' );
		}
		if ( $recipients > 1 ) {
			out( '  ' . $client['name'] . ' has ' . $recipients . ' invoice contacts. The first is used.' );
		}
	}
}

/**
 * Prints invoice counts and per-invoice warnings.
 *
 * @since 1.0.0
 *
 * @param array $all      Every Harvest invoice.
 * @param array $selected The invoices that would be imported.
 * @return void
 */
function report_invoices( array $all, array $selected ): void {
	$counts = array();
	foreach ( $all as $invoice ) {
		$counts[ $invoice['state'] ] = ( $counts[ $invoice['state'] ] ?? 0 ) + 1;
	}

	out( '--- Invoices in Harvest: ' . count( $all ) . ' (' . json_encode( $counts ) . ')' );
	out( 'Invoices to import: ' . count( $selected ) );

	foreach ( $selected as $invoice ) {
		foreach ( invoice_warnings( $invoice ) as $warning ) {
			out( '  Invoice ' . $invoice['number'] . ' ' . $warning . '.' );
		}
	}
}

/**
 * Compares each invoice line with the time entries behind it.
 *
 * Counts how many lines match the summed hours or rounded_hours, so the
 * HARVEST_HOURS_FIELD setting can be chosen from evidence.
 *
 * @since 1.0.0
 *
 * @param array $invoices The selected invoices.
 * @param array $entries  All Harvest time entries.
 * @return void
 */
function report_lines( array $invoices, array $entries ): void {
	$by_invoice    = group_entries_by_invoice( $entries );
	$matched_hours = 0;
	$matched_round = 0;
	$linked        = 0;
	$neither       = array();
	$unlinked      = array();

	foreach ( $invoices as $invoice ) {
		$groups = group_entries_by_project_task( $by_invoice[ $invoice['id'] ] ?? array() );

		foreach ( $invoice['line_items'] as $line ) {
			$group = find_group_for_line( $line, $groups );

			if ( null === $group ) {
				$unlinked[] = $invoice['number'] . ': ' . preview( (string) $line['description'] );
				continue;
			}

			$linked++;
			$quantity   = round( (float) $line['quantity'], 2 );
			$by_hours   = round( sum_entry_hours( $group['entries'], 'hours' ), 2 );
			$by_rounded = round( sum_entry_hours( $group['entries'], 'rounded_hours' ), 2 );

			if ( $quantity === $by_hours ) {
				$matched_hours++;
			}
			if ( $quantity === $by_rounded ) {
				$matched_round++;
			}
			if ( $quantity !== $by_hours && $quantity !== $by_rounded ) {
				$neither[] = $invoice['number'] . ': line ' . $quantity . ' h, entries ' . $by_hours . ' h / ' . $by_rounded . ' h';
			}
		}
	}

	out( '--- Lines linked to time entries: ' . $linked );
	out( 'Quantity equals summed hours: ' . $matched_hours . '. Equals summed rounded_hours: ' . $matched_round . '.' );
	out( 'Lines matching neither: ' . count( $neither ) );
	foreach ( $neither as $row ) {
		out( '  ' . $row );
	}
	out( 'Lines with no time entries found (credits and products are expected here): ' . count( $unlinked ) );
	foreach ( $unlinked as $row ) {
		out( '  ' . $row );
	}
}

/**
 * Pulls the new line ids out of a create invoice response.
 *
 * The ids are matched to the lines by position, so the count must agree.
 *
 * @since 1.0.0
 *
 * @param array $response The create invoice response.
 * @param array $payload  The body that was sent.
 * @return array List of invoice item ids, in line order.
 */
function extract_item_ids( array $response, array $payload ): array {
	$items = $response['data']['items'] ?? array();

	if ( count( $items ) !== count( $payload['items'] ) ) {
		fail( __FUNCTION__, 'Sent ' . count( $payload['items'] ) . ' lines but got ' . count( $items ) . ' back for invoice ' . $payload['invoice_number'] . '.' );
	}

	$ids = array();
	foreach ( $items as $item ) {
		$ids[] = (int) $item['id'];
	}

	return $ids;
}

/**
 * Builds the rows for the billing confirm call: one per line that has time.
 *
 * A line is skipped when no group of entries matches it, or when its group was
 * already used by an earlier line of the same invoice.
 *
 * @since 1.0.0
 *
 * @param array $invoice The Harvest invoice.
 * @param array $record  The saved state for the invoice.
 * @param array $entries Harvest entries billed on this invoice.
 * @param array $state   The saved state.
 * @return array
 */
function build_confirm_items( array $invoice, array $record, array $entries, array $state ): array {
	$groups = group_entries_by_project_task( $entries );
	$used   = array();
	$items  = array();

	foreach ( $invoice['line_items'] as $index => $line ) {
		$group = find_group_for_line( $line, $groups );

		if ( null === $group || isset( $used[ $group['key'] ] ) ) {
			continue;
		}

		$used[ $group['key'] ] = true;
		$entry_ids             = array();

		foreach ( $group['entries'] as $entry ) {
			$entry_ids[] = lookup_id( $state, STATE_ENTRIES, $entry['id'], true, 'time entry' );
		}

		$items[] = array(
			'invoice_item_id' => $record['item_ids'][ $index ],
			'entry_ids'       => $entry_ids,
		);
	}

	return $items;
}
