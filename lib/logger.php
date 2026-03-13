<?php

function log_message(
    string $eventType,
    string $message,
    ?string $reservationId = null,
    ?string $externalId = null
): void {
    $logFile = (string) app_config_get('logging.file', __DIR__ . '/../logs/app.log');
    $logDir = dirname($logFile);

    if (!is_dir($logDir)) {
        if (!mkdir($logDir, 0777, true) && !is_dir($logDir)) {
            return;
        }
    }

    $timestamp = date('Y-m-d H:i:s');

    $parts = [
        '[' . $timestamp . ']',
        '[' . strtoupper(trim($eventType)) . ']',
    ];

    if ($reservationId !== null && $reservationId !== '') {
        $parts[] = '[reservation_id:' . $reservationId . ']';
    }

    if ($externalId !== null && $externalId !== '') {
        $parts[] = '[external_id:' . $externalId . ']';
    }

    $parts[] = trim($message);

    $line = implode(' ', $parts) . PHP_EOL;

    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}