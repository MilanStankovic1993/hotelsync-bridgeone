<?php

function invoice_get_prefix(): string
{
    $config = app_config();

    return isset($config['invoice']['prefix'])
        ? (string) $config['invoice']['prefix']
        : 'HS-INV';
}

function invoice_get_max_retries(): int
{
    $config = app_config();

    return isset($config['invoice']['max_retries'])
        ? (int) $config['invoice']['max_retries']
        : 5;
}

function invoice_format_number(int $year, int $sequenceNumber): string
{
    $padding = (int) app_config_get('invoice.number_padding', 6);

    return invoice_get_prefix()
        . '-'
        . $year
        . '-'
        . str_pad((string) $sequenceNumber, $padding, '0', STR_PAD_LEFT);
}

function invoice_generate_next_number(?int $year = null): string
{
    $mysqli = db();

    if ($year === null) {
        $year = (int) date('Y');
    }

    $now = date('Y-m-d H:i:s');

    try {
        $mysqli->begin_transaction();

        $selectSql = "
            SELECT id, last_number
            FROM invoice_sequences
            WHERE sequence_year = ?
            FOR UPDATE
        ";

        $selectStmt = $mysqli->prepare($selectSql);

        if (!$selectStmt) {
            throw new RuntimeException('Failed to prepare invoice sequence select: ' . $mysqli->error);
        }

        $selectStmt->bind_param('i', $year);
        $selectStmt->execute();

        $result = $selectStmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;

        $selectStmt->close();

        if ($row) {
            $nextNumber = ((int) $row['last_number']) + 1;

            $updateSql = "
                UPDATE invoice_sequences
                SET last_number = ?, updated_at = ?
                WHERE sequence_year = ?
            ";

            $updateStmt = $mysqli->prepare($updateSql);

            if (!$updateStmt) {
                throw new RuntimeException('Failed to prepare invoice sequence update: ' . $mysqli->error);
            }

            $updateStmt->bind_param('isi', $nextNumber, $now, $year);

            if (!$updateStmt->execute()) {
                $error = $updateStmt->error;
                $updateStmt->close();
                throw new RuntimeException('Failed to update invoice sequence: ' . $error);
            }

            $updateStmt->close();
        } else {
            $nextNumber = 1;

            $insertSql = "
                INSERT INTO invoice_sequences (
                    sequence_year,
                    last_number,
                    updated_at
                ) VALUES (?, ?, ?)
            ";

            $insertStmt = $mysqli->prepare($insertSql);

            if (!$insertStmt) {
                throw new RuntimeException('Failed to prepare invoice sequence insert: ' . $mysqli->error);
            }

            $insertStmt->bind_param('iis', $year, $nextNumber, $now);

            if (!$insertStmt->execute()) {
                $error = $insertStmt->error;
                $insertStmt->close();
                throw new RuntimeException('Failed to insert invoice sequence: ' . $error);
            }

            $insertStmt->close();
        }

        $invoiceNumber = invoice_format_number($year, $nextNumber);

        $mysqli->commit();

        return $invoiceNumber;
    } catch (Throwable $e) {
        $mysqli->rollback();

        log_message('ERROR', 'Invoice number generation failed: ' . $e->getMessage());

        throw $e;
    }
}

function invoice_find_reservation_by_id(int $reservationId): ?array
{
    $mysqli = db();

    $sql = "
        SELECT *
        FROM reservations
        WHERE id = ?
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare reservation lookup for invoice generation: ' . $mysqli->error);
    }

    $stmt->bind_param('i', $reservationId);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ?: null;
}

function invoice_find_existing_for_reservation(int $reservationId): ?array
{
    $mysqli = db();

    $sql = "
        SELECT *
        FROM invoice_queue
        WHERE reservation_id = ?
        ORDER BY id DESC
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare existing invoice lookup: ' . $mysqli->error);
    }

    $stmt->bind_param('i', $reservationId);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ?: null;
}

function invoice_find_queue_by_id(int $invoiceQueueId): ?array
{
    $mysqli = db();

    $sql = "
        SELECT *
        FROM invoice_queue
        WHERE id = ?
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare invoice queue lookup: ' . $mysqli->error);
    }

    $stmt->bind_param('i', $invoiceQueueId);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ?: null;
}

function invoice_calculate_nights(array $reservation): int
{
    $arrivalDate = isset($reservation['arrival_date']) ? trim((string) $reservation['arrival_date']) : '';
    $departureDate = isset($reservation['departure_date']) ? trim((string) $reservation['departure_date']) : '';

    if ($arrivalDate === '' || $departureDate === '') {
        return 1;
    }

    $arrivalTs = strtotime($arrivalDate);
    $departureTs = strtotime($departureDate);

    if ($arrivalTs === false || $departureTs === false || $departureTs <= $arrivalTs) {
        return 1;
    }

    $nights = (int) round(($departureTs - $arrivalTs) / 86400);

    return $nights > 0 ? $nights : 1;
}

function invoice_build_line_items_from_reservation(array $reservation): array
{
    $totalAmount = isset($reservation['total_amount']) ? (float) $reservation['total_amount'] : 0.00;
    $nights = invoice_calculate_nights($reservation);
    $unitPrice = $nights > 0 ? round($totalAmount / $nights, 2) : $totalAmount;

    return [
        [
            'description' => 'Accommodation stay',
            'quantity' => $nights,
            'unit_price' => $unitPrice,
            'total' => $totalAmount,
        ],
    ];
}

function invoice_build_payload_from_reservation(array $reservation): array
{
    $reservationId = (int) ($reservation['id'] ?? 0);
    $guestName = trim((string) ($reservation['guest_name'] ?? 'Unknown guest'));
    $guestEmail = trim((string) ($reservation['guest_email'] ?? ''));
    $arrivalDate = trim((string) ($reservation['arrival_date'] ?? ''));
    $departureDate = trim((string) ($reservation['departure_date'] ?? ''));
    $currency = strtoupper(trim((string) ($reservation['currency'] ?? 'EUR')));
    $totalAmount = isset($reservation['total_amount']) ? (float) $reservation['total_amount'] : 0.00;
    $lineItems = invoice_build_line_items_from_reservation($reservation);

    if ($reservationId <= 0) {
        throw new RuntimeException('Invalid reservation ID for invoice payload.');
    }

    if ($arrivalDate === '' || $departureDate === '') {
        throw new RuntimeException('Reservation dates are required for invoice generation.');
    }

    return [
        'reservation_id' => $reservationId,
        'guest_name' => $guestName,
        'guest_email' => $guestEmail,
        'arrival_date' => $arrivalDate,
        'departure_date' => $departureDate,
        'line_items' => $lineItems,
        'total_amount' => $totalAmount,
        'currency' => $currency,
    ];
}

function invoice_queue_insert(
    int $reservationId,
    string $invoiceNumber,
    string $guestName,
    string $arrivalDate,
    string $departureDate,
    array $lineItems,
    float $totalAmount,
    string $currency
): int {
    $mysqli = db();

    $createdAt = date('Y-m-d H:i:s');
    $updatedAt = $createdAt;
    $status = 'pending';
    $retryCount = 0;
    $lineItemsJson = json_encode_pretty($lineItems);
    $lastError = null;

    $sql = "
        INSERT INTO invoice_queue (
            invoice_number,
            reservation_id,
            guest_name,
            arrival_date,
            departure_date,
            line_items_json,
            total_amount,
            currency,
            status,
            retry_count,
            last_error,
            created_at,
            updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare invoice queue insert: ' . $mysqli->error);
    }

    $stmt->bind_param(
        'sissssdssisss',
        $invoiceNumber,
        $reservationId,
        $guestName,
        $arrivalDate,
        $departureDate,
        $lineItemsJson,
        $totalAmount,
        $currency,
        $status,
        $retryCount,
        $lastError,
        $createdAt,
        $updatedAt
    );

    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Failed to insert invoice queue row: ' . $error);
    }

    $invoiceQueueId = (int) $stmt->insert_id;
    $stmt->close();

    return $invoiceQueueId;
}

function invoice_queue_insert_from_payload(array $payload, string $invoiceNumber): int
{
    return invoice_queue_insert(
        (int) $payload['reservation_id'],
        $invoiceNumber,
        (string) $payload['guest_name'],
        (string) $payload['arrival_date'],
        (string) $payload['departure_date'],
        (array) $payload['line_items'],
        (float) $payload['total_amount'],
        (string) $payload['currency']
    );
}

function invoice_queue_mark_failed(int $invoiceQueueId, string $errorMessage): bool
{
    $mysqli = db();
    $updatedAt = date('Y-m-d H:i:s');
    $maxRetries = invoice_get_max_retries();

    $current = invoice_find_queue_by_id($invoiceQueueId);

    if ($current === null) {
        log_message('ERROR', 'Invoice queue item not found for failure update.');
        return false;
    }

    $newRetryCount = ((int) ($current['retry_count'] ?? 0)) + 1;
    $newStatus = $newRetryCount >= $maxRetries ? 'failed' : 'pending';

    $sql = "
        UPDATE invoice_queue
        SET
            retry_count = ?,
            last_error = ?,
            status = ?,
            updated_at = ?
        WHERE id = ?
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        log_message('ERROR', 'Failed to prepare invoice queue failure update: ' . $mysqli->error);
        return false;
    }

    $stmt->bind_param(
        'isssi',
        $newRetryCount,
        $errorMessage,
        $newStatus,
        $updatedAt,
        $invoiceQueueId
    );

    $success = $stmt->execute();

    if (!$success) {
        log_message('ERROR', 'Failed to execute invoice queue failure update: ' . $stmt->error);
        $stmt->close();
        return false;
    }

    $stmt->close();

    return true;
}

function invoice_queue_mark_sent(int $invoiceQueueId): bool
{
    $mysqli = db();
    $updatedAt = date('Y-m-d H:i:s');
    $status = 'sent';

    $sql = "
        UPDATE invoice_queue
        SET
            status = ?,
            updated_at = ?,
            last_error = NULL
        WHERE id = ?
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        log_message('ERROR', 'Failed to prepare invoice queue sent update: ' . $mysqli->error);
        return false;
    }

    $stmt->bind_param('ssi', $status, $updatedAt, $invoiceQueueId);

    $success = $stmt->execute();

    if (!$success) {
        log_message('ERROR', 'Failed to execute invoice queue sent update: ' . $stmt->error);
        $stmt->close();
        return false;
    }

    $stmt->close();

    return true;
}

function invoice_split_guest_name(string $guestName): array
{
    $guestName = trim($guestName);

    if ($guestName === '') {
        return [
            'first_name' => 'Unknown',
            'last_name' => 'Guest',
        ];
    }

    $parts = preg_split('/\s+/', $guestName);

    if (!$parts || count($parts) === 1) {
        return [
            'first_name' => $guestName,
            'last_name' => '',
        ];
    }

    $firstName = array_shift($parts);
    $lastName = implode(' ', $parts);

    return [
        'first_name' => $firstName,
        'last_name' => $lastName,
    ];
}

function invoice_build_remote_payload(array $loginJson, array $reservation, string $invoiceNumber): array
{
    $guestName = trim((string) ($reservation['guest_name'] ?? 'Unknown guest'));
    $guestEmail = trim((string) ($reservation['guest_email'] ?? ''));
    $nameParts = invoice_split_guest_name($guestName);
    $lineItems = invoice_build_line_items_from_reservation($reservation);
    $arrivalDate = trim((string) ($reservation['arrival_date'] ?? ''));
    $issuedDate = date('Y-m-d');
    $reservationIdExternal = trim((string) ($reservation['external_reservation_id'] ?? ''));
    $propertyId = hotelsync_resolve_property_id($loginJson);
    $totalAmount = isset($reservation['total_amount']) ? (float) $reservation['total_amount'] : 0.00;

    if ($reservationIdExternal === '') {
        throw new RuntimeException('External reservation ID is required for remote invoice payload.');
    }

    if ($propertyId === '') {
        throw new RuntimeException('HotelSync property ID is required for remote invoice payload.');
    }

    $services = [];
    foreach ($lineItems as $index => $lineItem) {
        $services[] = [
            'name' => (string) ($lineItem['description'] ?? 'Accommodation stay'),
            'quantity' => (int) ($lineItem['quantity'] ?? 1),
            'price_per_unit' => (float) ($lineItem['unit_price'] ?? 0),
            'discount_amount' => 0,
            'discount_type' => 'percent',
            'tax' => '0',
            'relationship_id' => 0,
            'id_reservations_rooms' => 0,
            'id_extras' => 0,
            'id_minimax_extras' => 0,
            'exchange_rate' => 1,
            'type' => 'custom',
            'data_num' => $index,
            'is_fiscalized' => 0,
        ];
    }

    return [
        'order_montenegro' => 0,
        'id_invoices' => '0',
        'services' => $services,
        'id_companies' => '0',
        'company' => 0,
        'guest_data' => [
            'id_guests' => 0,
            'first_name' => $nameParts['first_name'],
            'last_name' => $nameParts['last_name'],
            'address' => '',
            'zip' => null,
            'travel_document_number' => '',
            'travel_document_type' => null,
            'email' => $guestEmail,
        ],
        'invoice_exists' => false,
        'guests_note' => [],
        'user' => [
            'name' => 'BridgeOne Integration',
        ],
        'payments' => [],
        'payments_advance' => [],
        'additional_exchange_rate' => 1,
        'reservation_rooms' => [],
        'fiscalized' => 0,
        'invoice_services' => $services,
        'id_reservations' => $reservationIdExternal,
        'payment_types' => [
            [
                'payment_type' => 'other',
                'price' => number_format($totalAmount, 2, '.', ''),
                'id_invoices_advance' => 0,
                'id_reservations' => 0,
                'is_advance' => 0,
            ],
        ],
        'price_total' => number_format($totalAmount, 2, '.', ''),
        'client_type' => 1,
        'id_properties' => $propertyId,
        'address' => '',
        'date_delivered' => $issuedDate,
        'date_issued' => $issuedDate,
        'date_turnover' => $arrivalDate !== '' ? $arrivalDate : $issuedDate,
        'type' => 'invoice',
        'invoice_number' => $invoiceNumber,
        'note' => '',
        'country' => '',
        'postal_code' => '',
        'city_customer' => '',
        'advance_remaining_pay_variation_type' => 'percent',
        'advance_remaining_pay_remaining_amount' => 0,
        'name' => $guestName,
        'id_guests' => '0',
        'pib' => '',
        'mb' => '',
        'reservation_holder' => $guestName,
        'paid' => 0,
        'currency' => (string) ($reservation['currency'] ?? 'EUR'),
        'mark' => '',
    ];
}

function invoice_response_looks_successful(array $response): bool
{
    if (!hotelsync_is_successful_response($response)) {
        return false;
    }

    $json = hotelsync_response_json($response);

    if (isset($json['id_invoices']) && (int) $json['id_invoices'] > 0) {
        return true;
    }

    if (
        isset($json['invoice_number'])
        || isset($json['mark'])
        || isset($json['date_created'])
    ) {
        return true;
    }

    return false;
}

function invoice_send_queue_item(int $invoiceQueueId): array
{
    $queueItem = invoice_find_queue_by_id($invoiceQueueId);

    if ($queueItem === null) {
        throw new RuntimeException('Invoice queue item not found.');
    }

    $reservation = invoice_find_reservation_by_id((int) $queueItem['reservation_id']);

    if ($reservation === null) {
        throw new RuntimeException('Reservation not found for queued invoice.');
    }

    $loginResponse = hotelsync_login();
    if (!hotelsync_is_successful_response($loginResponse)) {
        $errorMessage = $loginResponse['error'] ?? 'HotelSync login failed.';
        invoice_queue_mark_failed($invoiceQueueId, $errorMessage);

        $updatedQueueItem = invoice_find_queue_by_id($invoiceQueueId);

        audit_log_failed(
            'invoice_queue',
            $invoiceQueueId,
            (string) $reservation['external_reservation_id'],
            'Invoice send failed during login: ' . $errorMessage,
            [
                'queue' => $queueItem,
                'login_response' => $loginResponse,
            ]
        );

        return [
            'success' => false,
            'status' => $updatedQueueItem['status'] ?? 'pending',
            'response' => $loginResponse,
            'error' => $errorMessage,
        ];
    }

    $loginJson = hotelsync_response_json($loginResponse);
    $remotePayload = invoice_build_remote_payload($loginJson, $reservation, (string) $queueItem['invoice_number']);
    $response = hotelsync_insert_invoice($loginJson, $remotePayload);

    if (invoice_response_looks_successful($response)) {
        if (!invoice_queue_mark_sent($invoiceQueueId)) {
            throw new RuntimeException('Invoice sent remotely, but failed to mark queue row as sent.');
        }

        audit_log_processed(
            'invoice_queue',
            $invoiceQueueId,
            (string) $reservation['external_reservation_id'],
            'Invoice sent successfully to HotelSync.',
            [
                'queue' => $queueItem,
                'remote_payload' => $remotePayload,
                'remote_response' => hotelsync_response_json($response),
            ]
        );

        return [
            'success' => true,
            'status' => 'sent',
            'response' => $response,
        ];
    }

    $errorMessage = $response['error'] ?? 'HotelSync invoice insert failed.';

    invoice_queue_mark_failed($invoiceQueueId, $errorMessage);

    $updatedQueueItem = invoice_find_queue_by_id($invoiceQueueId);

    audit_log_failed(
        'invoice_queue',
        $invoiceQueueId,
        (string) $reservation['external_reservation_id'],
        'Invoice send failed: ' . $errorMessage,
        [
            'queue' => $updatedQueueItem,
            'remote_payload' => $remotePayload,
            'remote_response' => $response,
        ]
    );

    return [
        'success' => false,
        'status' => $updatedQueueItem['status'] ?? 'pending',
        'response' => $response,
        'error' => $errorMessage,
    ];
}