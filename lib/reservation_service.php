<?php

function reservation_extract_external_id(array $reservationPayload): string
{
    $candidates = [
        $reservationPayload['id_reservations'] ?? null,
        $reservationPayload['id'] ?? null,
        $reservationPayload['reservation_id'] ?? null,
        $reservationPayload['id_reservation'] ?? null,
        $reservationPayload['external_reservation_id'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    throw new RuntimeException('Reservation external ID is missing.');
}

function reservation_extract_guest_name(array $reservationPayload): string
{
    $candidates = [
        $reservationPayload['guest_name'] ?? null,
        $reservationPayload['full_name'] ?? null,
        $reservationPayload['customer_name'] ?? null,
        $reservationPayload['name'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    $firstName = trim((string) ($reservationPayload['first_name'] ?? ''));
    $lastName = trim((string) ($reservationPayload['last_name'] ?? ''));
    $fullName = trim($firstName . ' ' . $lastName);

    if ($fullName !== '') {
        return $fullName;
    }

    return 'Unknown guest';
}

function reservation_extract_guest_email(array $reservationPayload): ?string
{
    $candidates = [
        $reservationPayload['guest_email'] ?? null,
        $reservationPayload['email'] ?? null,
        $reservationPayload['customer_email'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return null;
}

function reservation_normalize_date_string(string $value): string
{
    $value = trim($value);

    if ($value === '') {
        throw new RuntimeException('Date value is empty.');
    }

    $formats = [
        'Y-m-d',
        'Y-m-d H:i:s',
        'Y-m-d\TH:i:s',
        'Y-m-d\TH:i:sP',
        'd.m.Y',
        'd.m.Y H:i:s',
    ];

    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        if ($dt instanceof DateTime) {
            return $dt->format('Y-m-d');
        }
    }

    $timestamp = strtotime($value);
    if ($timestamp !== false) {
        return date('Y-m-d', $timestamp);
    }

    throw new RuntimeException('Invalid reservation date: ' . $value);
}

function reservation_extract_arrival_date(array $reservationPayload): string
{
    $candidates = [
        $reservationPayload['arrival_date'] ?? null,
        $reservationPayload['date_arrival'] ?? null,
        $reservationPayload['date_from'] ?? null,
        $reservationPayload['check_in'] ?? null,
        $reservationPayload['arrival'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return reservation_normalize_date_string($candidate);
        }
    }

    throw new RuntimeException('Reservation arrival date is missing.');
}

function reservation_extract_departure_date(array $reservationPayload): string
{
    $candidates = [
        $reservationPayload['departure_date'] ?? null,
        $reservationPayload['date_departure'] ?? null,
        $reservationPayload['date_to'] ?? null,
        $reservationPayload['check_out'] ?? null,
        $reservationPayload['departure'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return reservation_normalize_date_string($candidate);
        }
    }

    throw new RuntimeException('Reservation departure date is missing.');
}

function reservation_extract_status(array $reservationPayload): string
{
    $candidates = [
        $reservationPayload['status'] ?? null,
        $reservationPayload['reservation_status'] ?? null,
        $reservationPayload['state'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = strtolower(trim((string) $candidate));

        if ($candidate !== '') {
            if (in_array($candidate, ['cancelled', 'canceled'], true)) {
                return 'cancelled';
            }

            return $candidate;
        }
    }

    return 'confirmed';
}

function reservation_extract_currency(array $reservationPayload): string
{
    $candidates = [
        $reservationPayload['currency'] ?? null,
        $reservationPayload['currency_code'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = strtoupper(trim((string) $candidate));

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return 'EUR';
}

function reservation_extract_total_amount(array $reservationPayload): float
{
    $candidates = [
        $reservationPayload['total_amount'] ?? null,
        $reservationPayload['total_price'] ?? null,
        $reservationPayload['total'] ?? null,
        $reservationPayload['amount'] ?? null,
        $reservationPayload['price_total'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        if ($candidate === null || $candidate === '') {
            continue;
        }

        return (float) $candidate;
    }

    return 0.0;
}

function reservation_generate_lock_id(string $externalReservationId, string $arrivalDate): string
{
    return 'LOCK-' . $externalReservationId . '-' . $arrivalDate;
}

function reservation_find_by_external_id(string $externalReservationId): ?array
{
    $mysqli = db();

    $sql = "
        SELECT *
        FROM reservations
        WHERE external_reservation_id = ?
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare reservation lookup: ' . $mysqli->error);
    }

    $stmt->bind_param('s', $externalReservationId);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ?: null;
}

function reservation_find_room_id_by_external_room_id(string $externalRoomId): ?int
{
    $mysqli = db();

    $sql = "
        SELECT id
        FROM rooms
        WHERE external_room_id = ?
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare room mapping lookup: ' . $mysqli->error);
    }

    $stmt->bind_param('s', $externalRoomId);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ? (int) $row['id'] : null;
}

function reservation_find_rate_plan_id_by_external_rate_plan_id(string $externalRatePlanId): ?int
{
    $mysqli = db();

    $sql = "
        SELECT id
        FROM rate_plans
        WHERE external_rate_plan_id = ?
        LIMIT 1
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare rate plan mapping lookup: ' . $mysqli->error);
    }

    $stmt->bind_param('s', $externalRatePlanId);
    $stmt->execute();

    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;

    $stmt->close();

    return $row ? (int) $row['id'] : null;
}

function reservation_extract_room_links(array $reservationPayload): array
{
    $rows = [];

    $candidateCollections = [
        $reservationPayload['rooms'] ?? null,
        $reservationPayload['room_list'] ?? null,
        $reservationPayload['room_details'] ?? null,
        $reservationPayload['reservation_rooms'] ?? null,
    ];

    foreach ($candidateCollections as $collection) {
        if (!is_array($collection)) {
            continue;
        }

        foreach ($collection as $room) {
            if (!is_array($room)) {
                continue;
            }

            $externalRoomId = trim((string) (
                $room['id_rooms']
                ?? $room['external_room_id']
                ?? $room['room_id']
                ?? $room['id_room']
                ?? ''
            ));

            if ($externalRoomId === '') {
                continue;
            }

            $quantity = (int) (
                $room['quantity']
                ?? $room['qty']
                ?? $room['count']
                ?? 1
            );

            if ($quantity < 1) {
                $quantity = 1;
            }

            $rows[] = [
                'external_room_id' => $externalRoomId,
                'quantity' => $quantity,
                'payload' => $room,
            ];
        }

        if (!empty($rows)) {
            return $rows;
        }
    }

    $singleRoomId = trim((string) (
        $reservationPayload['id_rooms']
        ?? $reservationPayload['external_room_id']
        ?? $reservationPayload['room_id']
        ?? $reservationPayload['id_room']
        ?? ''
    ));

    if ($singleRoomId !== '') {
        $rows[] = [
            'external_room_id' => $singleRoomId,
            'quantity' => 1,
            'payload' => [
                'external_room_id' => $singleRoomId,
                'quantity' => 1,
            ],
        ];
    }

    return $rows;
}

function reservation_extract_rate_plan_links(array $reservationPayload): array
{
    $rows = [];

    $candidateCollections = [
        $reservationPayload['rate_plans'] ?? null,
        $reservationPayload['pricing_plans'] ?? null,
        $reservationPayload['reservation_rate_plans'] ?? null,
        $reservationPayload['pricing_plan_list'] ?? null,
    ];

    foreach ($candidateCollections as $collection) {
        if (!is_array($collection)) {
            continue;
        }

        foreach ($collection as $ratePlan) {
            if (!is_array($ratePlan)) {
                continue;
            }

            $externalRatePlanId = trim((string) (
                $ratePlan['id_pricing_plans']
                ?? $ratePlan['external_rate_plan_id']
                ?? $ratePlan['rate_plan_id']
                ?? $ratePlan['pricing_plan_id']
                ?? ''
            ));

            if ($externalRatePlanId === '') {
                continue;
            }

            $rows[] = [
                'external_rate_plan_id' => $externalRatePlanId,
                'payload' => $ratePlan,
            ];
        }

        if (!empty($rows)) {
            return $rows;
        }
    }

    $singleRatePlanId = trim((string) (
        $reservationPayload['id_pricing_plans']
        ?? $reservationPayload['external_rate_plan_id']
        ?? $reservationPayload['rate_plan_id']
        ?? $reservationPayload['pricing_plan_id']
        ?? ''
    ));

    if ($singleRatePlanId !== '') {
        $rows[] = [
            'external_rate_plan_id' => $singleRatePlanId,
            'payload' => [
                'external_rate_plan_id' => $singleRatePlanId,
            ],
        ];
    }

    return $rows;
}

function reservation_delete_links(int $reservationId): void
{
    $mysqli = db();

    $stmt1 = $mysqli->prepare('DELETE FROM reservation_rooms WHERE reservation_id = ?');
    if (!$stmt1) {
        throw new RuntimeException('Failed to prepare reservation room delete: ' . $mysqli->error);
    }

    $stmt1->bind_param('i', $reservationId);

    if (!$stmt1->execute()) {
        $error = $stmt1->error;
        $stmt1->close();
        throw new RuntimeException('Failed to delete reservation room links: ' . $error);
    }

    $stmt1->close();

    $stmt2 = $mysqli->prepare('DELETE FROM reservation_rate_plans WHERE reservation_id = ?');
    if (!$stmt2) {
        throw new RuntimeException('Failed to prepare reservation rate plan delete: ' . $mysqli->error);
    }

    $stmt2->bind_param('i', $reservationId);

    if (!$stmt2->execute()) {
        $error = $stmt2->error;
        $stmt2->close();
        throw new RuntimeException('Failed to delete reservation rate plan links: ' . $error);
    }

    $stmt2->close();
}

function reservation_insert_room_links(int $reservationId, array $reservationPayload): void
{
    $mysqli = db();
    $roomLinks = reservation_extract_room_links($reservationPayload);
    $now = date('Y-m-d H:i:s');

    foreach ($roomLinks as $roomLink) {
        $externalRoomId = $roomLink['external_room_id'];
        $quantity = (int) $roomLink['quantity'];
        $payload = $roomLink['payload'];
        $roomId = reservation_find_room_id_by_external_room_id($externalRoomId);
        $hash = payload_hash($payload);
        $rawPayloadJson = json_encode_pretty($payload);

        if ($roomId === null) {
            log_message(
                'WARNING',
                'Room mapping not found during reservation import for external_room_id=' . $externalRoomId,
                (string) $reservationId
            );
        }

        $sql = "
            INSERT INTO reservation_rooms (
                reservation_id,
                room_id,
                external_room_id,
                quantity,
                raw_payload_json,
                payload_hash,
                created_at,
                updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ";

        $stmt = $mysqli->prepare($sql);

        if (!$stmt) {
            throw new RuntimeException('Failed to prepare reservation room insert: ' . $mysqli->error);
        }

        $stmt->bind_param(
            'iissssss',
            $reservationId,
            $roomId,
            $externalRoomId,
            $quantity,
            $rawPayloadJson,
            $hash,
            $now,
            $now
        );

        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Failed to insert reservation room link: ' . $error);
        }

        $stmt->close();
    }
}

function reservation_insert_rate_plan_links(int $reservationId, array $reservationPayload): void
{
    $mysqli = db();
    $ratePlanLinks = reservation_extract_rate_plan_links($reservationPayload);
    $now = date('Y-m-d H:i:s');

    foreach ($ratePlanLinks as $ratePlanLink) {
        $externalRatePlanId = $ratePlanLink['external_rate_plan_id'];
        $payload = $ratePlanLink['payload'];
        $ratePlanId = reservation_find_rate_plan_id_by_external_rate_plan_id($externalRatePlanId);
        $hash = payload_hash($payload);
        $rawPayloadJson = json_encode_pretty($payload);

        if ($ratePlanId === null) {
            log_message(
                'WARNING',
                'Rate plan mapping not found during reservation import for external_rate_plan_id=' . $externalRatePlanId,
                (string) $reservationId
            );
        }

        $sql = "
            INSERT INTO reservation_rate_plans (
                reservation_id,
                rate_plan_id,
                external_rate_plan_id,
                raw_payload_json,
                payload_hash,
                created_at,
                updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?)
        ";

        $stmt = $mysqli->prepare($sql);

        if (!$stmt) {
            throw new RuntimeException('Failed to prepare reservation rate plan insert: ' . $mysqli->error);
        }

        $stmt->bind_param(
            'iisssss',
            $reservationId,
            $ratePlanId,
            $externalRatePlanId,
            $rawPayloadJson,
            $hash,
            $now,
            $now
        );

        if (!$stmt->execute()) {
            $error = $stmt->error;
            $stmt->close();
            throw new RuntimeException('Failed to insert reservation rate plan link: ' . $error);
        }

        $stmt->close();
    }
}

function reservation_insert(array $reservationPayload): int
{
    $mysqli = db();

    $externalReservationId = reservation_extract_external_id($reservationPayload);
    $guestName = reservation_extract_guest_name($reservationPayload);
    $guestEmail = reservation_extract_guest_email($reservationPayload);
    $arrivalDate = reservation_extract_arrival_date($reservationPayload);
    $departureDate = reservation_extract_departure_date($reservationPayload);
    $currency = reservation_extract_currency($reservationPayload);
    $totalAmount = reservation_extract_total_amount($reservationPayload);
    $status = reservation_extract_status($reservationPayload);
    $lockId = reservation_generate_lock_id($externalReservationId, $arrivalDate);
    $hash = payload_hash($reservationPayload);
    $rawPayloadJson = json_encode_pretty($reservationPayload);
    $now = date('Y-m-d H:i:s');
    $isCancelled = reservation_status_is_cancelled($status) ? 1 : 0;
    $cancelledAt = $isCancelled ? $now : null;

    $sql = "
        INSERT INTO reservations (
            external_reservation_id,
            lock_id,
            status,
            guest_name,
            guest_email,
            arrival_date,
            departure_date,
            currency,
            total_amount,
            payload_hash,
            raw_payload_json,
            is_cancelled,
            cancelled_at,
            last_synced_at,
            created_at,
            updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare reservation insert: ' . $mysqli->error);
    }

    $stmt->bind_param(
        'ssssssssdssissss',
        $externalReservationId,
        $lockId,
        $status,
        $guestName,
        $guestEmail,
        $arrivalDate,
        $departureDate,
        $currency,
        $totalAmount,
        $hash,
        $rawPayloadJson,
        $isCancelled,
        $cancelledAt,
        $now,
        $now,
        $now
    );

    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Failed to insert reservation: ' . $error);
    }

    $reservationId = (int) $stmt->insert_id;
    $stmt->close();

    reservation_insert_room_links($reservationId, $reservationPayload);
    reservation_insert_rate_plan_links($reservationId, $reservationPayload);

    audit_log_created(
        'reservation',
        $reservationId,
        $externalReservationId,
        'Reservation inserted from HotelSync API',
        $reservationPayload,
        $hash
    );

    return $reservationId;
}

function reservation_update(array $existingReservation, array $reservationPayload): bool
{
    $mysqli = db();

    $reservationId = (int) $existingReservation['id'];
    $externalReservationId = (string) $existingReservation['external_reservation_id'];
    $oldHash = (string) $existingReservation['payload_hash'];
    $newHash = payload_hash($reservationPayload);

    if ($oldHash === $newHash) {
        return false;
    }

    $guestName = reservation_extract_guest_name($reservationPayload);
    $guestEmail = reservation_extract_guest_email($reservationPayload);
    $arrivalDate = reservation_extract_arrival_date($reservationPayload);
    $departureDate = reservation_extract_departure_date($reservationPayload);
    $currency = reservation_extract_currency($reservationPayload);
    $totalAmount = reservation_extract_total_amount($reservationPayload);
    $status = reservation_extract_status($reservationPayload);
    $lockId = reservation_generate_lock_id($externalReservationId, $arrivalDate);
    $rawPayloadJson = json_encode_pretty($reservationPayload);
    $now = date('Y-m-d H:i:s');
    $isCancelled = reservation_status_is_cancelled($status) ? 1 : 0;

    $existingCancelledAt = isset($existingReservation['cancelled_at'])
        ? trim((string) $existingReservation['cancelled_at'])
        : '';

    $cancelledAt = $isCancelled
        ? ($existingCancelledAt !== '' ? $existingCancelledAt : $now)
        : null;

    $sql = "
        UPDATE reservations
        SET
            lock_id = ?,
            status = ?,
            guest_name = ?,
            guest_email = ?,
            arrival_date = ?,
            departure_date = ?,
            currency = ?,
            total_amount = ?,
            payload_hash = ?,
            raw_payload_json = ?,
            is_cancelled = ?,
            cancelled_at = ?,
            last_synced_at = ?,
            updated_at = ?
        WHERE id = ?
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare reservation update: ' . $mysqli->error);
    }

    $stmt->bind_param(
        'sssssssdssisssi',
        $lockId,
        $status,
        $guestName,
        $guestEmail,
        $arrivalDate,
        $departureDate,
        $currency,
        $totalAmount,
        $newHash,
        $rawPayloadJson,
        $isCancelled,
        $cancelledAt,
        $now,
        $now,
        $reservationId
    );

    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Failed to update reservation: ' . $error);
    }

    $stmt->close();

    reservation_delete_links($reservationId);
    reservation_insert_room_links($reservationId, $reservationPayload);
    reservation_insert_rate_plan_links($reservationId, $reservationPayload);

    if ($isCancelled && (($existingReservation['is_cancelled'] ?? 0) != 1)) {
        audit_log_cancelled(
            'reservation',
            $reservationId,
            $externalReservationId,
            'Reservation cancelled',
            $oldHash,
            $newHash,
            $reservationPayload
        );
    } else {
        audit_log_updated(
            'reservation',
            $reservationId,
            $externalReservationId,
            'Reservation updated from HotelSync API',
            $oldHash,
            $newHash,
            $reservationPayload
        );
    }

    return true;
}

function reservation_cancel(array $existingReservation, array $payload): bool
{
    $mysqli = db();

    $reservationId = (int) $existingReservation['id'];
    $externalReservationId = (string) $existingReservation['external_reservation_id'];
    $now = date('Y-m-d H:i:s');

    $sql = "
        UPDATE reservations
        SET
            status = 'cancelled',
            is_cancelled = 1,
            cancelled_at = ?,
            last_synced_at = ?,
            updated_at = ?
        WHERE id = ?
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare reservation cancel: ' . $mysqli->error);
    }

    $stmt->bind_param('sssi', $now, $now, $now, $reservationId);

    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Failed to cancel reservation: ' . $error);
    }

    $stmt->close();

    audit_log_cancelled(
        'reservation',
        $reservationId,
        $externalReservationId,
        'Reservation cancelled',
        $existingReservation['payload_hash'] ?? null,
        payload_hash($payload),
        $payload
    );

    return true;
}

function reservation_status_is_cancelled(string $status): bool
{
    return in_array(strtolower(trim($status)), ['cancelled', 'canceled'], true);
}

function reservation_upsert(array $reservationPayload): array
{
    $db = db();

    mysqli_begin_transaction($db);

    try {
        $externalReservationId = reservation_extract_external_id($reservationPayload);
        $existing = reservation_find_by_external_id($externalReservationId);

        if ($existing === null) {
            $reservationId = reservation_insert($reservationPayload);

            mysqli_commit($db);

            return [
                'action' => 'inserted',
                'reservation_id' => $reservationId,
                'external_reservation_id' => $externalReservationId,
            ];
        }

        $updated = reservation_update($existing, $reservationPayload);

        mysqli_commit($db);

        return [
            'action' => $updated ? 'updated' : 'unchanged',
            'reservation_id' => (int) $existing['id'],
            'external_reservation_id' => $externalReservationId,
        ];
    } catch (Throwable $e) {
        mysqli_rollback($db);
        throw $e;
    }
}