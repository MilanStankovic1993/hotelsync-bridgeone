<?php

function audit_log_write(
    string $entityType,
    ?int $entityId,
    ?string $externalId,
    string $eventType,
    ?string $oldHash,
    ?string $newHash,
    string $message,
    $rawPayload = null
): bool {
    $mysqli = db();

    $rawPayloadJson = null;

    if ($rawPayload !== null) {
        $rawPayloadJson = json_encode_pretty($rawPayload);
    }

    $createdAt = date('Y-m-d H:i:s');

    $sql = "
        INSERT INTO audit_logs (
            entity_type,
            entity_id,
            external_id,
            event_type,
            old_hash,
            new_hash,
            message,
            raw_payload_json,
            created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        log_message('ERROR', 'Failed to prepare audit log insert: ' . $mysqli->error);
        return false;
    }

    $stmt->bind_param(
        'sisssssss',
        $entityType,
        $entityId,
        $externalId,
        $eventType,
        $oldHash,
        $newHash,
        $message,
        $rawPayloadJson,
        $createdAt
    );

    $success = $stmt->execute();

    if (!$success) {
        log_message('ERROR', 'Failed to execute audit log insert: ' . $stmt->error, null, $externalId);
        $stmt->close();
        return false;
    }

    $stmt->close();

    return true;
}

function audit_log_created(
    string $entityType,
    ?int $entityId,
    ?string $externalId,
    string $message,
    $rawPayload = null,
    ?string $newHash = null
): bool {
    return audit_log_write(
        $entityType,
        $entityId,
        $externalId,
        'created',
        null,
        $newHash,
        $message,
        $rawPayload
    );
}

function audit_log_updated(
    string $entityType,
    ?int $entityId,
    ?string $externalId,
    string $message,
    ?string $oldHash,
    ?string $newHash,
    $rawPayload = null
): bool {
    return audit_log_write(
        $entityType,
        $entityId,
        $externalId,
        'updated',
        $oldHash,
        $newHash,
        $message,
        $rawPayload
    );
}

function audit_log_cancelled(
    string $entityType,
    ?int $entityId,
    ?string $externalId,
    string $message,
    ?string $oldHash = null,
    ?string $newHash = null,
    $rawPayload = null
): bool {
    return audit_log_write(
        $entityType,
        $entityId,
        $externalId,
        'cancelled',
        $oldHash,
        $newHash,
        $message,
        $rawPayload
    );
}

function audit_log_processed(
    string $entityType,
    ?int $entityId,
    ?string $externalId,
    string $message,
    $rawPayload = null,
    ?string $oldHash = null,
    ?string $newHash = null
): bool {
    return audit_log_write(
        $entityType,
        $entityId,
        $externalId,
        'processed',
        $oldHash,
        $newHash,
        $message,
        $rawPayload
    );
}

function audit_log_failed(
    string $entityType,
    ?int $entityId,
    ?string $externalId,
    string $message,
    $rawPayload = null,
    ?string $oldHash = null,
    ?string $newHash = null
): bool {
    return audit_log_write(
        $entityType,
        $entityId,
        $externalId,
        'failed',
        $oldHash,
        $newHash,
        $message,
        $rawPayload
    );
}