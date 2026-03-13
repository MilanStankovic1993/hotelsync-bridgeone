<?php

require_once __DIR__ . '/../bootstrap/bootstrap.php';

function sync_reservations_print_usage(): void
{
    echo 'Usage: php scripts/sync_reservations.php --from=YYYY-MM-DD --to=YYYY-MM-DD' . PHP_EOL;
}

function sync_reservations_is_valid_date(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }

    $dt = DateTime::createFromFormat('Y-m-d', $value);

    return $dt !== false && $dt->format('Y-m-d') === $value;
}

function sync_reservations_extract_rows(array $response): array
{
    return hotelsync_extract_list($response, [
        'reservations',
        'reservation_list',
        'data',
        'items',
        'results',
    ]);
}

function sync_reservations_extract_external_id(array $reservation): ?string
{
    $candidates = [
        $reservation['id_reservations'] ?? null,
        $reservation['id'] ?? null,
        $reservation['reservation_id'] ?? null,
        $reservation['id_reservation'] ?? null,
        $reservation['external_reservation_id'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);

        if ($candidate !== '') {
            return $candidate;
        }
    }

    return null;
}

function sync_reservations_fetch_all(array $loginJson, string $from, string $to): array
{
    $allReservations = [];
    $seenIds = [];
    $page = 1;
    $maxPages = 100;

    while ($page <= $maxPages) {
        $response = hotelsync_get_reservations($loginJson, $from, $to, $page);

        if (!hotelsync_is_successful_response($response)) {
            throw new RuntimeException(
                'Failed to fetch reservations on page ' . $page . ': '
                . ($response['error'] ?? 'Unknown API error')
            );
        }

        $rows = sync_reservations_extract_rows($response);

        if (!is_array($rows) || empty($rows)) {
            break;
        }

        $newRowsOnThisPage = 0;

        foreach ($rows as $reservation) {
            if (!is_array($reservation)) {
                continue;
            }

            $externalReservationId = sync_reservations_extract_external_id($reservation);

            if ($externalReservationId !== null) {
                if (isset($seenIds[$externalReservationId])) {
                    continue;
                }

                $seenIds[$externalReservationId] = true;
            }

            $allReservations[] = $reservation;
            $newRowsOnThisPage++;
        }

        log_message(
            'INFO',
            'Fetched reservation page ' . $page . ' with ' . count($rows) . ' raw rows and '
            . $newRowsOnThisPage . ' new rows after deduplication.'
        );

        if ($newRowsOnThisPage === 0) {
            break;
        }

        $page++;
    }

    return $allReservations;
}

$options = getopt('', ['from:', 'to:']);

$from = isset($options['from']) ? trim((string) $options['from']) : '';
$to = isset($options['to']) ? trim((string) $options['to']) : '';

if ($from === '' || $to === '') {
    sync_reservations_print_usage();
    exit(1);
}

if (!sync_reservations_is_valid_date($from) || !sync_reservations_is_valid_date($to)) {
    echo 'Invalid date format. Use YYYY-MM-DD.' . PHP_EOL;
    exit(1);
}

if ($from > $to) {
    echo 'Invalid date range. --from must be less than or equal to --to.' . PHP_EOL;
    exit(1);
}

log_message('INFO', 'Reservation sync started for range ' . $from . ' -> ' . $to);
echo 'Reservation sync started for range ' . $from . ' -> ' . $to . PHP_EOL;

try {
    $loginResponse = hotelsync_login();

    if (!hotelsync_is_successful_response($loginResponse)) {
        throw new RuntimeException(
            'HotelSync login failed: ' . ($loginResponse['error'] ?? 'Unknown API error')
        );
    }

    $loginJson = hotelsync_response_json($loginResponse);

    $authCheck = hotelsync_ping_property_info($loginJson);

    if (!hotelsync_is_successful_response($authCheck)) {
        throw new RuntimeException(
            'HotelSync authentication check failed: ' . ($authCheck['error'] ?? 'Unknown API error')
        );
    }

    $reservations = sync_reservations_fetch_all($loginJson, $from, $to);

    if (!is_array($reservations)) {
        throw new RuntimeException('Reservations API response did not contain a valid list.');
    }

    echo 'Fetched reservations: ' . count($reservations) . PHP_EOL;

    $stats = [
        'inserted' => 0,
        'updated' => 0,
        'unchanged' => 0,
        'failed' => 0,
        'skipped' => 0,
    ];

    foreach ($reservations as $reservation) {
        if (!is_array($reservation)) {
            $stats['skipped']++;
            continue;
        }

        $externalReservationId = sync_reservations_extract_external_id($reservation);

        try {
            $result = reservation_upsert($reservation);
            $action = $result['action'] ?? 'unchanged';

            if (!isset($stats[$action])) {
                $stats[$action] = 0;
            }

            $stats[$action]++;

            log_message(
                'INFO',
                'Reservation sync action=' . $action,
                $result['external_reservation_id'] ?? $externalReservationId
            );

            echo 'Reservation '
                . ($result['external_reservation_id'] ?? $externalReservationId ?? 'UNKNOWN')
                . ' => ' . strtoupper($action) . PHP_EOL;
        } catch (Throwable $e) {
            log_message(
                'ERROR',
                'Reservation import failed: ' . $e->getMessage(),
                $externalReservationId
            );

            echo 'Reservation '
                . ($externalReservationId ?? 'UNKNOWN')
                . ' => FAILED (' . $e->getMessage() . ')' . PHP_EOL;

            $stats['failed']++;
        }
    }

    log_message(
        'INFO',
        'Reservation sync finished. '
        . 'Inserted=' . $stats['inserted']
        . ', Updated=' . $stats['updated']
        . ', Unchanged=' . $stats['unchanged']
        . ', Failed=' . $stats['failed']
        . ', Skipped=' . $stats['skipped']
    );

    echo 'Done. Inserted=' . $stats['inserted']
        . ', Updated=' . $stats['updated']
        . ', Unchanged=' . $stats['unchanged']
        . ', Failed=' . $stats['failed']
        . ', Skipped=' . $stats['skipped'] . PHP_EOL;

    exit(0);
} catch (Throwable $e) {
    log_message('ERROR', 'Reservation sync failed: ' . $e->getMessage());
    echo 'ERROR: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}