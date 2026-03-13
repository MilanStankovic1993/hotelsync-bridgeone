<?php

require_once __DIR__ . '/../bootstrap/bootstrap.php';

function generate_invoice_print_usage(): void
{
    echo 'Usage: php scripts/generate_invoice.php --reservation_id=XXXX' . PHP_EOL;
}

$options = getopt('', ['reservation_id:']);

$reservationId = isset($options['reservation_id'])
    ? trim((string) $options['reservation_id'])
    : '';

if ($reservationId === '') {
    echo 'Error: Missing required argument --reservation_id.' . PHP_EOL;
    generate_invoice_print_usage();
    exit(1);
}

if (!ctype_digit($reservationId)) {
    echo 'Error: reservation_id must be a numeric local reservation ID.' . PHP_EOL;
    exit(1);
}

log_message(
    'INFO',
    'Invoice generation started.',
    $reservationId
);

echo 'Invoice generation started.' . PHP_EOL;
echo 'Reservation ID: ' . $reservationId . PHP_EOL;

try {
    $reservation = invoice_find_reservation_by_id((int) $reservationId);

    if ($reservation === null) {
        throw new RuntimeException('Reservation not found.');
    }

    echo 'Reservation found. External ID: ' . ($reservation['external_reservation_id'] ?? 'N/A') . PHP_EOL;

    if ((int) ($reservation['is_cancelled'] ?? 0) === 1) {
        throw new RuntimeException('Cannot generate invoice for a cancelled reservation.');
    }

    $existingInvoice = invoice_find_existing_for_reservation((int) $reservation['id']);

    if ($existingInvoice !== null) {
        echo 'Invoice already exists for this reservation.' . PHP_EOL;
        echo 'Invoice number: ' . $existingInvoice['invoice_number'] . PHP_EOL;
        echo 'Status: ' . $existingInvoice['status'] . PHP_EOL;

        log_message(
            'INFO',
            'Invoice generation skipped because invoice already exists.',
            $reservationId,
            (string) ($reservation['external_reservation_id'] ?? '')
        );

        exit(0);
    }

    $invoicePayload = invoice_build_payload_from_reservation($reservation);

    $invoiceYear = (int) date('Y', strtotime((string) $reservation['arrival_date']));
    if ($invoiceYear <= 0) {
        $invoiceYear = (int) date('Y');
    }

    $invoiceNumber = invoice_generate_next_number($invoiceYear);
    $invoiceQueueId = invoice_queue_insert_from_payload($invoicePayload, $invoiceNumber);

    audit_log_created(
        'invoice_queue',
        $invoiceQueueId,
        (string) ($reservation['external_reservation_id'] ?? null),
        'Invoice queued successfully.',
        [
            'invoice_queue_id' => $invoiceQueueId,
            'invoice_number' => $invoiceNumber,
            'payload' => $invoicePayload,
        ],
        null
    );

    log_message(
        'INFO',
        'Invoice queued successfully. invoice_number=' . $invoiceNumber . ', invoice_queue_id=' . $invoiceQueueId,
        $reservationId,
        (string) ($reservation['external_reservation_id'] ?? '')
    );

    echo 'Invoice created successfully.' . PHP_EOL;
    echo 'Invoice Queue ID: ' . $invoiceQueueId . PHP_EOL;
    echo 'Invoice Number: ' . $invoiceNumber . PHP_EOL;
    echo 'Status: pending' . PHP_EOL;
} catch (Throwable $e) {
    log_message(
        'ERROR',
        'Invoice generation failed: ' . $e->getMessage(),
        $reservationId
    );

    echo 'Error: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

exit(0);