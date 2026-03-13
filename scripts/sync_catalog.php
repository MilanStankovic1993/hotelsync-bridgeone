<?php

require_once __DIR__ . '/../bootstrap/bootstrap.php';

function sync_catalog_print_section(string $title): void
{
    echo PHP_EOL . '=== ' . $title . ' ===' . PHP_EOL;
}

function sync_catalog_print_credentials_status(): void
{
    echo 'Base URL: ' . hotelsync_base_url() . PHP_EOL;
    echo 'Token set: ' . (hotelsync_token() !== '' ? 'YES' : 'NO') . PHP_EOL;
    echo 'Username set: ' . (hotelsync_username() !== '' ? 'YES' : 'NO') . PHP_EOL;
    echo 'Password set: ' . (hotelsync_password() !== '' ? 'YES' : 'NO') . PHP_EOL;
    echo 'Configured Property ID: ' . (hotelsync_config_property_id() !== '' ? 'YES' : 'NO') . PHP_EOL;
}

function sync_catalog_login_or_fail(): array
{
    $response = hotelsync_login();

    if (!hotelsync_is_successful_response($response)) {
        throw new RuntimeException(
            'HotelSync login failed: ' . ($response['error'] ?? 'Unknown API error')
        );
    }

    $loginJson = hotelsync_response_json($response);
    if ($loginJson === []) {
        throw new RuntimeException('HotelSync login returned empty JSON.');
    }

    return $loginJson;
}

function sync_catalog_assert_remote_auth(array $loginJson): void
{
    $response = hotelsync_ping_property_info($loginJson);

    if (!hotelsync_is_successful_response($response)) {
        throw new RuntimeException(
            'HotelSync authentication check failed: ' . ($response['error'] ?? 'Unknown API error')
        );
    }
}

function sync_catalog_fetch_rooms(array $loginJson): array
{
    $response = hotelsync_get_room_types_with_rooms($loginJson);

    if (!hotelsync_is_successful_response($response)) {
        throw new RuntimeException(
            'Failed to fetch rooms: ' . ($response['error'] ?? 'Unknown API error')
        );
    }

    $rooms = hotelsync_extract_list($response, [
        'room_types',
        'rooms',
        'roomTypes',
        'roomTypesWithRooms',
        'data',
        'items',
        'results',
    ]);

    return is_array($rooms) ? $rooms : [];
}

function sync_catalog_fetch_rate_plans(array $loginJson): array
{
    $response = hotelsync_get_pricing_plans($loginJson);

    if (!hotelsync_is_successful_response($response)) {
        throw new RuntimeException(
            'Failed to fetch rate plans: ' . ($response['error'] ?? 'Unknown API error')
        );
    }

    $ratePlans = hotelsync_extract_list($response, [
        'pricing_plans',
        'pricingPlans',
        'rate_plans',
        'ratePlans',
        'data',
        'items',
        'results',
    ]);

    return is_array($ratePlans) ? $ratePlans : [];
}

function sync_catalog_normalize_room_row(array $room, array $parent = []): array
{
    if (!isset($room['room_type_name']) && isset($parent['name'])) {
        $room['room_type_name'] = $parent['name'];
    }

    if (!isset($room['room_type_id']) && isset($parent['id_room_types'])) {
        $room['room_type_id'] = $parent['id_room_types'];
    }

    if (!isset($room['room_type_payload']) && !empty($parent)) {
        $room['room_type_payload'] = $parent;
    }

    return $room;
}

function sync_catalog_extract_room_rows(array $payload): array
{
    $rows = [];

    if (
        isset($payload['roomDetails']) &&
        is_array($payload['roomDetails']) &&
        isset($payload['roomDetails']['roomNumber']) &&
        is_array($payload['roomDetails']['roomNumber'])
    ) {
        foreach ($payload['roomDetails']['roomNumber'] as $room) {
            if (!is_array($room)) {
                continue;
            }

            $rows[] = sync_catalog_normalize_room_row($room, $payload);
        }

        return $rows;
    }

    if (isset($payload['rooms']) && is_array($payload['rooms'])) {
        foreach ($payload['rooms'] as $room) {
            if (!is_array($room)) {
                continue;
            }

            $rows[] = sync_catalog_normalize_room_row($room, $payload);
        }

        return $rows;
    }

    if (isset($payload['room_types']) && is_array($payload['room_types'])) {
        foreach ($payload['room_types'] as $room) {
            if (!is_array($room)) {
                continue;
            }

            $rows[] = sync_catalog_normalize_room_row($room, $payload);
        }

        return $rows;
    }

    if (isset($payload['id_rooms']) || isset($payload['id'])) {
        $rows[] = sync_catalog_normalize_room_row($payload);
    }

    return $rows;
}

function sync_catalog_find_room_by_external_id(string $externalRoomId): ?array
{
    $mysqli = db();

    $sql = "
        SELECT id, payload_hash
        FROM rooms
        WHERE external_room_id = ?
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('s', $externalRoomId);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ?: null;
}

function sync_catalog_insert_room(
    string $externalRoomId,
    string $roomCode,
    string $roomName,
    string $slugName,
    string $rawPayloadJson,
    string $hash,
    string $now
): int {
    $mysqli = db();

    $sql = "
        INSERT INTO rooms (
            external_room_id,
            room_code,
            name,
            slug_name,
            raw_payload_json,
            payload_hash,
            created_at,
            updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param(
        'ssssssss',
        $externalRoomId,
        $roomCode,
        $roomName,
        $slugName,
        $rawPayloadJson,
        $hash,
        $now,
        $now
    );

    $stmt->execute();
    $id = (int) $mysqli->insert_id;
    $stmt->close();

    return $id;
}

function sync_catalog_update_room(
    int $id,
    string $roomCode,
    string $roomName,
    string $slugName,
    string $rawPayloadJson,
    string $hash,
    string $now
): void {
    $mysqli = db();

    $sql = "
        UPDATE rooms
        SET room_code = ?,
            name = ?,
            slug_name = ?,
            raw_payload_json = ?,
            payload_hash = ?,
            updated_at = ?
        WHERE id = ?
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param(
        'ssssssi',
        $roomCode,
        $roomName,
        $slugName,
        $rawPayloadJson,
        $hash,
        $now,
        $id
    );

    $stmt->execute();
    $stmt->close();
}

function sync_catalog_resolve_room_external_id(array $room): string
{
    $candidates = [
        $room['id_rooms'] ?? null,
        $room['external_room_id'] ?? null,
        $room['room_id'] ?? null,
        $room['id_room'] ?? null,
        $room['id'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

function sync_catalog_resolve_room_name(array $room): string
{
    $candidates = [
        $room['name'] ?? null,
        $room['room_name'] ?? null,
        $room['title'] ?? null,
        $room['number'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return 'Unnamed room';
}

function sync_catalog_handle_room(array $room): string
{
    $externalRoomId = sync_catalog_resolve_room_external_id($room);

    if ($externalRoomId === '') {
        echo 'Skipped room: missing external room ID.' . PHP_EOL;
        return 'skipped';
    }

    $roomName = sync_catalog_resolve_room_name($room);
    $slugName = slugify($roomName);
    $roomCode = 'HS-' . $externalRoomId . '-' . $slugName;
    $hash = payload_hash($room);
    $rawPayloadJson = json_encode_pretty($room);
    $now = date('Y-m-d H:i:s');

    $existing = sync_catalog_find_room_by_external_id($externalRoomId);

    if ($existing === null) {
        $roomId = sync_catalog_insert_room(
            $externalRoomId,
            $roomCode,
            $roomName,
            $slugName,
            $rawPayloadJson,
            $hash,
            $now
        );

        audit_log_created(
            'room',
            $roomId,
            $externalRoomId,
            'Room created during catalog sync.',
            $room,
            $hash
        );

        echo 'Inserted room: ' . $roomCode . PHP_EOL;
        return 'created';
    }

    if (($existing['payload_hash'] ?? '') === $hash) {
        echo 'Skipped room (no changes): ' . $roomCode . PHP_EOL;
        return 'unchanged';
    }

    sync_catalog_update_room(
        (int) $existing['id'],
        $roomCode,
        $roomName,
        $slugName,
        $rawPayloadJson,
        $hash,
        $now
    );

    audit_log_updated(
        'room',
        (int) $existing['id'],
        $externalRoomId,
        'Room updated during catalog sync.',
        $existing['payload_hash'] ?? null,
        $hash,
        $room
    );

    echo 'Updated room: ' . $roomCode . PHP_EOL;
    return 'updated';
}

function sync_catalog_find_rate_plan_by_external_id(string $externalRatePlanId): ?array
{
    $mysqli = db();

    $sql = "
        SELECT id, payload_hash
        FROM rate_plans
        WHERE external_rate_plan_id = ?
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param('s', $externalRatePlanId);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ?: null;
}

function sync_catalog_insert_rate_plan(
    string $externalRatePlanId,
    string $ratePlanCode,
    string $ratePlanName,
    string $mealPlan,
    string $rawPayloadJson,
    string $hash,
    string $now
): int {
    $mysqli = db();

    $sql = "
        INSERT INTO rate_plans (
            external_rate_plan_id,
            rate_plan_code,
            name,
            meal_plan,
            raw_payload_json,
            payload_hash,
            created_at,
            updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param(
        'ssssssss',
        $externalRatePlanId,
        $ratePlanCode,
        $ratePlanName,
        $mealPlan,
        $rawPayloadJson,
        $hash,
        $now,
        $now
    );

    $stmt->execute();
    $id = (int) $mysqli->insert_id;
    $stmt->close();

    return $id;
}

function sync_catalog_update_rate_plan(
    int $id,
    string $ratePlanCode,
    string $ratePlanName,
    string $mealPlan,
    string $rawPayloadJson,
    string $hash,
    string $now
): void {
    $mysqli = db();

    $sql = "
        UPDATE rate_plans
        SET rate_plan_code = ?,
            name = ?,
            meal_plan = ?,
            raw_payload_json = ?,
            payload_hash = ?,
            updated_at = ?
        WHERE id = ?
    ";

    $stmt = $mysqli->prepare($sql);
    $stmt->bind_param(
        'ssssssi',
        $ratePlanCode,
        $ratePlanName,
        $mealPlan,
        $rawPayloadJson,
        $hash,
        $now,
        $id
    );

    $stmt->execute();
    $stmt->close();
}

function sync_catalog_resolve_meal_plan(array $ratePlan): string
{
    $candidates = [
        $ratePlan['meal_plan'] ?? null,
        $ratePlan['first_meal'] ?? null,
        $ratePlan['board_name'] ?? null,
        $ratePlan['meal'] ?? null,
        $ratePlan['board'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return 'default';
}

function sync_catalog_resolve_rate_plan_external_id(array $ratePlan): string
{
    $candidates = [
        $ratePlan['id_pricing_plans'] ?? null,
        $ratePlan['external_rate_plan_id'] ?? null,
        $ratePlan['pricing_plan_id'] ?? null,
        $ratePlan['rate_plan_id'] ?? null,
        $ratePlan['id'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

function sync_catalog_handle_rate_plan(array $ratePlan): string
{
    $externalRatePlanId = sync_catalog_resolve_rate_plan_external_id($ratePlan);

    if ($externalRatePlanId === '') {
        echo 'Skipped rate plan: missing external rate plan ID.' . PHP_EOL;
        return 'skipped';
    }

    $mealPlan = sync_catalog_resolve_meal_plan($ratePlan);

    $ratePlanName = trim((string) ($ratePlan['name'] ?? ''));
    if ($ratePlanName === '') {
        $ratePlanName = 'Unnamed rate plan';
    }

    $ratePlanCode = 'RP-' . $externalRatePlanId . '-' . slugify($mealPlan);
    $hash = payload_hash($ratePlan);
    $rawPayloadJson = json_encode_pretty($ratePlan);
    $now = date('Y-m-d H:i:s');

    $existing = sync_catalog_find_rate_plan_by_external_id($externalRatePlanId);

    if ($existing === null) {
        $ratePlanId = sync_catalog_insert_rate_plan(
            $externalRatePlanId,
            $ratePlanCode,
            $ratePlanName,
            $mealPlan,
            $rawPayloadJson,
            $hash,
            $now
        );

        audit_log_created(
            'rate_plan',
            $ratePlanId,
            $externalRatePlanId,
            'Rate plan created during catalog sync.',
            $ratePlan,
            $hash
        );

        echo 'Inserted rate plan: ' . $ratePlanCode . PHP_EOL;
        return 'created';
    }

    if (($existing['payload_hash'] ?? '') === $hash) {
        echo 'Skipped rate plan (no changes): ' . $ratePlanCode . PHP_EOL;
        return 'unchanged';
    }

    sync_catalog_update_rate_plan(
        (int) $existing['id'],
        $ratePlanCode,
        $ratePlanName,
        $mealPlan,
        $rawPayloadJson,
        $hash,
        $now
    );

    audit_log_updated(
        'rate_plan',
        (int) $existing['id'],
        $externalRatePlanId,
        'Rate plan updated during catalog sync.',
        $existing['payload_hash'] ?? null,
        $hash,
        $ratePlan
    );

    echo 'Updated rate plan: ' . $ratePlanCode . PHP_EOL;
    return 'updated';
}

log_message('INFO', 'Catalog sync started.');
echo 'Catalog sync started.' . PHP_EOL;

sync_catalog_print_section('Credential Status');
sync_catalog_print_credentials_status();

try {
    $loginJson = sync_catalog_login_or_fail();

    sync_catalog_print_section('Authentication Check');
    sync_catalog_assert_remote_auth($loginJson);
    echo 'HotelSync credentials validated successfully.' . PHP_EOL;

    $resolvedPropertyId = hotelsync_resolve_property_id($loginJson);
    echo 'Resolved Property ID: ' . ($resolvedPropertyId !== '' ? $resolvedPropertyId : 'N/A') . PHP_EOL;

    $roomStats = [
        'created' => 0,
        'updated' => 0,
        'unchanged' => 0,
        'skipped' => 0,
    ];

    $ratePlanStats = [
        'created' => 0,
        'updated' => 0,
        'unchanged' => 0,
        'skipped' => 0,
    ];

    sync_catalog_print_section('Rooms');

    $roomPayloads = sync_catalog_fetch_rooms($loginJson);
    $roomRows = [];

    foreach ($roomPayloads as $payload) {
        if (!is_array($payload)) {
            continue;
        }

        foreach (sync_catalog_extract_room_rows($payload) as $roomRow) {
            $roomRows[] = $roomRow;
        }
    }

    echo 'Fetched room payload groups: ' . count($roomPayloads) . PHP_EOL;
    echo 'Normalized room rows: ' . count($roomRows) . PHP_EOL;

    if (empty($roomRows)) {
        echo 'No rooms returned from API.' . PHP_EOL;
    } else {
        foreach ($roomRows as $room) {
            $result = sync_catalog_handle_room($room);
            if (isset($roomStats[$result])) {
                $roomStats[$result]++;
            }
        }
    }

    sync_catalog_print_section('Rate Plans');

    $ratePlans = sync_catalog_fetch_rate_plans($loginJson);
    echo 'Fetched rate plans: ' . count($ratePlans) . PHP_EOL;

    if (empty($ratePlans)) {
        echo 'No rate plans returned from API.' . PHP_EOL;
    } else {
        foreach ($ratePlans as $ratePlan) {
            if (!is_array($ratePlan)) {
                $ratePlanStats['skipped']++;
                continue;
            }

            $result = sync_catalog_handle_rate_plan($ratePlan);
            if (isset($ratePlanStats[$result])) {
                $ratePlanStats[$result]++;
            }
        }
    }

    sync_catalog_print_section('Summary');
    echo 'Rooms => created=' . $roomStats['created']
        . ', updated=' . $roomStats['updated']
        . ', unchanged=' . $roomStats['unchanged']
        . ', skipped=' . $roomStats['skipped'] . PHP_EOL;

    echo 'Rate plans => created=' . $ratePlanStats['created']
        . ', updated=' . $ratePlanStats['updated']
        . ', unchanged=' . $ratePlanStats['unchanged']
        . ', skipped=' . $ratePlanStats['skipped'] . PHP_EOL;

    echo PHP_EOL . 'Catalog sync completed successfully.' . PHP_EOL;

    log_message(
        'INFO',
        'Catalog sync completed successfully. '
        . 'Rooms(created=' . $roomStats['created']
        . ', updated=' . $roomStats['updated']
        . ', unchanged=' . $roomStats['unchanged']
        . ', skipped=' . $roomStats['skipped']
        . '); RatePlans(created=' . $ratePlanStats['created']
        . ', updated=' . $ratePlanStats['updated']
        . ', unchanged=' . $ratePlanStats['unchanged']
        . ', skipped=' . $ratePlanStats['skipped'] . ').'
    );
} catch (Throwable $e) {
    log_message('ERROR', 'Catalog sync failed: ' . $e->getMessage());
    echo 'Error: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

exit(0);