<?php

require_once __DIR__ . '/../bootstrap/bootstrap.php';

header('Content-Type: application/json');

function webhook_json_response(int $statusCode, array $payload): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function webhook_extract_event_type(array $payload): string
{
    $candidates = [
        $payload['event_type'] ?? null,
        $payload['event'] ?? null,
        $payload['type'] ?? null,
        $payload['action'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = strtolower(trim((string) $candidate));

        if ($candidate !== '') {
            if (str_contains($candidate, 'cancel')) {
                return 'cancelled';
            }

            if (
                str_contains($candidate, 'update')
                || str_contains($candidate, 'modify')
                || str_contains($candidate, 'edit')
            ) {
                return 'updated';
            }

            if (
                str_contains($candidate, 'new')
                || str_contains($candidate, 'create')
                || str_contains($candidate, 'insert')
            ) {
                return 'created';
            }

            return $candidate;
        }
    }

    try {
        $status = reservation_extract_status($payload);

        if ($status === 'cancelled') {
            return 'cancelled';
        }
    } catch (Throwable $e) {
        // ignore
    }

    return 'updated';
}

function webhook_extract_external_reservation_id(array $payload): ?string
{
    $candidates = [
        $payload['reservation_id'] ?? null,
        $payload['id_reservations'] ?? null,
        $payload['id_reservation'] ?? null,
        $payload['external_reservation_id'] ?? null,
        $payload['id'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return null;
}

function webhook_find_event_by_hash(string $payloadHash): ?array
{
    $mysqli = db();

    $sql = "
        SELECT *
        FROM webhook_events
        WHERE payload_hash = ?
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('s', $payloadHash);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ?: null;
}

function webhook_insert_event(
    string $eventType,
    ?string $externalReservationId,
    string $payloadHash,
    string $rawPayloadJson
): int {
    $mysqli = db();
    $createdAt = date('Y-m-d H:i:s');
    $isProcessed = 0;
    $processedAt = null;

    $sql = "
        INSERT INTO webhook_events (
            event_type,
            external_reservation_id,
            payload_hash,
            raw_payload_json,
            is_processed,
            processed_at,
            created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?)
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param(
        'ssssiss',
        $eventType,
        $externalReservationId,
        $payloadHash,
        $rawPayloadJson,
        $isProcessed,
        $processedAt,
        $createdAt
    );

    $stmt->execute();

    $id = (int) $stmt->insert_id;
    $stmt->close();

    return $id;
}

function webhook_mark_processed(int $webhookEventId): void
{
    $mysqli = db();
    $processedAt = date('Y-m-d H:i:s');
    $isProcessed = 1;

    $sql = "
        UPDATE webhook_events
        SET
            is_processed = ?,
            processed_at = ?
        WHERE id = ?
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('isi', $isProcessed, $processedAt, $webhookEventId);
    $stmt->execute();
    $stmt->close();
}

function webhook_payload_has_full_reservation_data(array $payload): bool
{
    try {
        reservation_extract_external_id($payload);
        reservation_extract_arrival_date($payload);
        reservation_extract_departure_date($payload);
    } catch (Throwable $e) {
        return false;
    }

    return true;
}

function webhook_extract_single_reservation_payload(array $response): array
{
    $json = hotelsync_response_json($response);

    if (empty($json)) {
        throw new RuntimeException('Remote reservation response is empty.');
    }

    foreach (['reservation', 'data', 'result', 'item'] as $key) {
        if (isset($json[$key]) && is_array($json[$key])) {
            return $json[$key];
        }
    }

    if (array_is_list($json) && isset($json[0]) && is_array($json[0])) {
        return $json[0];
    }

    return $json;
}

function webhook_login_or_fail(): array
{
    $loginResponse = hotelsync_login();

    if (!hotelsync_is_successful_response($loginResponse)) {
        throw new RuntimeException(
            'HotelSync login failed during webhook processing: '
            . ($loginResponse['error'] ?? 'Unknown API error')
        );
    }

    $loginJson = hotelsync_response_json($loginResponse);

    if ($loginJson === []) {
        throw new RuntimeException('HotelSync login returned empty JSON during webhook processing.');
    }

    return $loginJson;
}

function webhook_find_remote_reservation_via_list(array $loginJson, string $reservationId, ?array $existingReservation = null): array
{
    if ($existingReservation !== null) {
        $arrival = trim((string) ($existingReservation['arrival_date'] ?? ''));
        $departure = trim((string) ($existingReservation['departure_date'] ?? ''));

        if ($arrival !== '' && $departure !== '') {
            $from = date('Y-m-d', strtotime($arrival . ' -30 days'));
            $to = date('Y-m-d', strtotime($departure . ' +30 days'));
        } else {
            $from = date('Y-m-d', strtotime('-365 days'));
            $to = date('Y-m-d', strtotime('+365 days'));
        }
    } else {
        $from = date('Y-m-d', strtotime('-365 days'));
        $to = date('Y-m-d', strtotime('+365 days'));
    }

    $page = 1;
    $maxPages = 100;

    while ($page <= $maxPages) {
        $response = hotelsync_get_reservations($loginJson, $from, $to, $page);

        if (!hotelsync_is_successful_response($response)) {
            throw new RuntimeException(
                'Failed to fetch reservation list from HotelSync API on page ' . $page . ': '
                . ($response['error'] ?? 'Unknown API error')
            );
        }

        $rows = hotelsync_extract_list($response, [
            'reservations',
            'reservation_list',
            'data',
            'items',
            'results',
        ]);

        if (!is_array($rows) || empty($rows)) {
            break;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $externalId = webhook_extract_external_reservation_id($row);

            if ($externalId !== null && $externalId === $reservationId) {
                return $row;
            }
        }

        $page++;
    }

    throw new RuntimeException('Reservation not found remotely for reservation_id=' . $reservationId);
}

function webhook_fetch_full_reservation_payload(array $loginJson, string $reservationId): array
{
    $existing = reservation_find_by_external_id($reservationId);

    $directResponse = hotelsync_get_reservation_by_id($loginJson, $reservationId);

    if (hotelsync_is_successful_response($directResponse)) {
        try {
            $payload = webhook_extract_single_reservation_payload($directResponse);

            if (webhook_payload_has_full_reservation_data($payload)) {
                return $payload;
            }
        } catch (Throwable $e) {
            // ignore and fallback
        }
    }

    return webhook_find_remote_reservation_via_list($loginJson, $reservationId, $existing);
}

function webhook_resolve_reservation_payload(array $loginJson, array $payload): array
{
    if (webhook_payload_has_full_reservation_data($payload)) {
        return $payload;
    }

    $reservationId = webhook_extract_external_reservation_id($payload);

    if ($reservationId === null) {
        throw new RuntimeException('Webhook payload does not contain reservation ID.');
    }

    return webhook_fetch_full_reservation_payload($loginJson, $reservationId);
}

function webhook_process_reservation_payload(array $loginJson, array $payload, string $eventType): array
{
    $resolvedPayload = webhook_resolve_reservation_payload($loginJson, $payload);
    $externalReservationId = reservation_extract_external_id($resolvedPayload);
    $existing = reservation_find_by_external_id($externalReservationId);

    if ($eventType === 'cancelled' && $existing !== null) {
        reservation_cancel($existing, $resolvedPayload);

        return [
            'reservation_action' => 'cancelled',
            'external_reservation_id' => $externalReservationId,
        ];
    }

    $result = reservation_upsert($resolvedPayload);

    if ($existing === null) {
        return [
            'reservation_action' => $result['action'] ?? 'inserted',
            'external_reservation_id' => $externalReservationId,
        ];
    }

    if ($eventType === 'cancelled') {
        return [
            'reservation_action' => 'cancelled',
            'external_reservation_id' => $externalReservationId,
        ];
    }

    return [
        'reservation_action' => $result['action'] ?? 'updated',
        'external_reservation_id' => $externalReservationId,
    ];
}

$rawBody = file_get_contents('php://input');
$receivedAt = date('Y-m-d H:i:s');

log_message('INFO', 'Webhook request received');

if ($rawBody === false || trim($rawBody) === '') {
    log_message('ERROR', 'Webhook request body is empty');

    webhook_json_response(400, [
        'success' => false,
        'message' => 'Empty request body',
    ]);
}

$payload = json_decode($rawBody, true);

if (!is_array($payload)) {
    log_message('ERROR', 'Webhook payload is not valid JSON');

    webhook_json_response(400, [
        'success' => false,
        'message' => 'Invalid JSON payload',
    ]);
}

$payloadHash = payload_hash($payload);
$eventType = webhook_extract_event_type($payload);
$externalReservationId = webhook_extract_external_reservation_id($payload);

log_message(
    'INFO',
    'Webhook payload parsed successfully',
    null,
    $externalReservationId
);

try {
    $existingWebhookEvent = webhook_find_event_by_hash($payloadHash);

    if ($existingWebhookEvent !== null) {
        log_message(
            'INFO',
            'Duplicate webhook ignored because payload hash already exists.',
            null,
            $externalReservationId
        );

        webhook_json_response(200, [
            'success' => true,
            'message' => 'Duplicate webhook ignored',
            'event_type' => $existingWebhookEvent['event_type'],
            'external_reservation_id' => $existingWebhookEvent['external_reservation_id'],
            'payload_hash' => $payloadHash,
            'received_at' => $receivedAt,
        ]);
    }

    $rawPayloadJson = json_encode_pretty($payload);
    $webhookEventId = webhook_insert_event(
        $eventType,
        $externalReservationId,
        $payloadHash,
        $rawPayloadJson
    );

    $loginJson = webhook_login_or_fail();
    $reservationResult = webhook_process_reservation_payload($loginJson, $payload, $eventType);

    webhook_mark_processed($webhookEventId);

    audit_log_processed(
        'webhook_event',
        $webhookEventId,
        $externalReservationId,
        'Webhook processed successfully.',
        $payload
    );

    log_message(
        'INFO',
        'Webhook processed successfully. event_type=' . $eventType
            . ', reservation_action=' . ($reservationResult['reservation_action'] ?? 'unknown'),
        null,
        $externalReservationId
    );

    webhook_json_response(200, [
        'success' => true,
        'message' => 'Webhook processed successfully',
        'event_type' => $eventType,
        'external_reservation_id' => $reservationResult['external_reservation_id'] ?? $externalReservationId,
        'reservation_action' => $reservationResult['reservation_action'] ?? 'updated',
        'payload_hash' => $payloadHash,
        'webhook_event_id' => $webhookEventId,
        'received_at' => $receivedAt,
    ]);
} catch (Throwable $e) {
    audit_log_failed(
        'webhook_event',
        null,
        $externalReservationId,
        'Webhook processing failed: ' . $e->getMessage(),
        $payload
    );

    log_message(
        'ERROR',
        'Webhook processing failed: ' . $e->getMessage(),
        null,
        $externalReservationId
    );

    webhook_json_response(500, [
        'success' => false,
        'message' => 'Webhook processing failed',
        'error' => $e->getMessage(),
        'event_type' => $eventType,
        'external_reservation_id' => $externalReservationId,
    ]);
}