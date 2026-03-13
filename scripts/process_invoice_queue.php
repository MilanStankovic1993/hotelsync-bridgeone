<?php

require_once __DIR__ . '/../bootstrap/bootstrap.php';

function process_invoice_queue_print_usage(): void
{
    echo 'Usage:' . PHP_EOL;
    echo '  php scripts/process_invoice_queue.php' . PHP_EOL;
    echo '  php scripts/process_invoice_queue.php --invoice_queue_id=1' . PHP_EOL;
    echo '  php scripts/process_invoice_queue.php --limit=10' . PHP_EOL;
}

function process_invoice_queue_is_positive_int($value): bool
{
    return is_string($value) && ctype_digit($value) && (int) $value > 0;
}

function process_invoice_queue_find_pending_items(int $limit = 20): array
{
    $mysqli = db();

    $sql = "
        SELECT *
        FROM invoice_queue
        WHERE status = 'pending'
          AND retry_count < ?
        ORDER BY id ASC
        LIMIT ?
    ";

    $stmt = $mysqli->prepare($sql);

    if (!$stmt) {
        throw new RuntimeException('Failed to prepare pending invoice queue lookup: ' . $mysqli->error);
    }

    $maxRetries = invoice_get_max_retries();
    $stmt->bind_param('ii', $maxRetries, $limit);
    $stmt->execute();

    $result = $stmt->get_result();
    $rows = [];

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
    }

    $stmt->close();

    return $rows;
}

function process_invoice_queue_find_target_items(?int $invoiceQueueId, int $limit): array
{
    if ($invoiceQueueId !== null) {
        $item = invoice_find_queue_by_id($invoiceQueueId);

        if ($item === null) {
            throw new RuntimeException('Invoice queue item not found for ID ' . $invoiceQueueId . '.');
        }

        return [$item];
    }

    return process_invoice_queue_find_pending_items($limit);
}

$options = getopt('', ['invoice_queue_id::', 'limit::', 'help']);

if (isset($options['help'])) {
    process_invoice_queue_print_usage();
    exit(0);
}

$invoiceQueueId = null;
if (isset($options['invoice_queue_id']) && $options['invoice_queue_id'] !== false && $options['invoice_queue_id'] !== '') {
    $rawId = trim((string) $options['invoice_queue_id']);

    if (!process_invoice_queue_is_positive_int($rawId)) {
        echo 'Error: --invoice_queue_id must be a positive integer.' . PHP_EOL;
        exit(1);
    }

    $invoiceQueueId = (int) $rawId;
}

$limit = 20;
if (isset($options['limit']) && $options['limit'] !== false && $options['limit'] !== '') {
    $rawLimit = trim((string) $options['limit']);

    if (!process_invoice_queue_is_positive_int($rawLimit)) {
        echo 'Error: --limit must be a positive integer.' . PHP_EOL;
        exit(1);
    }

    $limit = (int) $rawLimit;
}

log_message(
    'INFO',
    'Invoice queue processor started.'
    . ($invoiceQueueId !== null ? ' invoice_queue_id=' . $invoiceQueueId : '')
    . ' limit=' . $limit
);

echo 'Invoice queue processor started.' . PHP_EOL;
if ($invoiceQueueId !== null) {
    echo 'Target queue ID: ' . $invoiceQueueId . PHP_EOL;
} else {
    echo 'Mode: pending queue batch' . PHP_EOL;
    echo 'Limit: ' . $limit . PHP_EOL;
}

try {
    $items = process_invoice_queue_find_target_items($invoiceQueueId, $limit);

    if (empty($items)) {
        echo 'No pending invoice queue items found.' . PHP_EOL;

        log_message('INFO', 'Invoice queue processor finished. No pending items found.');
        exit(0);
    }

    $stats = [
        'processed' => 0,
        'sent' => 0,
        'failed' => 0,
        'skipped' => 0,
    ];

    foreach ($items as $item) {
        $queueId = (int) ($item['id'] ?? 0);
        $status = trim((string) ($item['status'] ?? ''));
        $retryCount = (int) ($item['retry_count'] ?? 0);
        $reservationId = isset($item['reservation_id']) ? (string) $item['reservation_id'] : null;
        $invoiceNumber = (string) ($item['invoice_number'] ?? '');

        echo PHP_EOL . 'Processing queue item #' . $queueId;
        if ($invoiceNumber !== '') {
            echo ' (' . $invoiceNumber . ')';
        }
        echo PHP_EOL;

        if ($status !== 'pending') {
            echo 'Skipped: status is "' . $status . '"' . PHP_EOL;
            $stats['skipped']++;

            log_message(
                'INFO',
                'Invoice queue item skipped because status is not pending.',
                $reservationId
            );

            continue;
        }

        if ($retryCount >= invoice_get_max_retries()) {
            echo 'Skipped: retry_count already reached max retries.' . PHP_EOL;
            $stats['skipped']++;

            log_message(
                'INFO',
                'Invoice queue item skipped because retry_count reached max retries.',
                $reservationId
            );

            continue;
        }

        try {
            $result = invoice_send_queue_item($queueId);
            $stats['processed']++;

            if (($result['success'] ?? false) === true) {
                $stats['sent']++;

                echo 'Result: SENT' . PHP_EOL;

                log_message(
                    'INFO',
                    'Invoice queue item sent successfully.',
                    $reservationId
                );
            } else {
                $stats['failed']++;

                $currentItem = invoice_find_queue_by_id($queueId);
                $currentStatus = (string) ($currentItem['status'] ?? 'pending');
                $currentRetryCount = (int) ($currentItem['retry_count'] ?? $retryCount);
                $errorMessage = (string) ($result['error'] ?? 'Unknown invoice send error');

                echo 'Result: FAILED' . PHP_EOL;
                echo 'Status after failure: ' . $currentStatus . PHP_EOL;
                echo 'Retry count: ' . $currentRetryCount . PHP_EOL;
                echo 'Error: ' . $errorMessage . PHP_EOL;

                log_message(
                    'ERROR',
                    'Invoice queue item failed to send. status=' . $currentStatus . ', retry_count=' . $currentRetryCount . ', error=' . $errorMessage,
                    $reservationId
                );
            }
        } catch (Throwable $e) {
            $stats['processed']++;
            $stats['failed']++;

            $currentItem = invoice_find_queue_by_id($queueId);
            $currentStatus = (string) ($currentItem['status'] ?? $status);
            $currentRetryCount = (int) ($currentItem['retry_count'] ?? $retryCount);

            echo 'Result: ERROR' . PHP_EOL;
            echo 'Status after error: ' . $currentStatus . PHP_EOL;
            echo 'Retry count: ' . $currentRetryCount . PHP_EOL;
            echo 'Error: ' . $e->getMessage() . PHP_EOL;

            log_message(
                'ERROR',
                'Invoice queue processor crashed on item. status=' . $currentStatus . ', retry_count=' . $currentRetryCount . ', error=' . $e->getMessage(),
                $reservationId
            );
        }
    }

    echo PHP_EOL . 'Summary:' . PHP_EOL;
    echo 'Processed: ' . $stats['processed'] . PHP_EOL;
    echo 'Sent: ' . $stats['sent'] . PHP_EOL;
    echo 'Failed: ' . $stats['failed'] . PHP_EOL;
    echo 'Skipped: ' . $stats['skipped'] . PHP_EOL;

    log_message(
        'INFO',
        'Invoice queue processor finished. processed=' . $stats['processed']
        . ', sent=' . $stats['sent']
        . ', failed=' . $stats['failed']
        . ', skipped=' . $stats['skipped']
    );

    exit(0);
} catch (Throwable $e) {
    log_message('ERROR', 'Invoice queue processor failed: ' . $e->getMessage());
    echo 'Error: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}