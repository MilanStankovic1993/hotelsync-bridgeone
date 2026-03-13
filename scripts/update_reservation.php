<?php

require_once __DIR__ . '/../bootstrap/bootstrap.php';

function update_reservation_print_usage(): void
{
    echo 'Usage: php scripts/update_reservation.php --reservation_id=XXXX' . PHP_EOL;
}

function update_reservation_extract_external_id(array $reservation): ?string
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

function update_reservation_get_search_window(?array $existingReservation): array
{
    if ($existingReservation !== null) {
        $arrival = trim((string) ($existingReservation['arrival_date'] ?? ''));
        $departure = trim((string) ($existingReservation['departure_date'] ?? ''));

        if ($arrival !== '' && $departure !== '') {
            $fromTs = strtotime($arrival . ' -30 days');
            $toTs = strtotime($departure . ' +30 days');

            if ($fromTs !== false && $toTs !== false) {
                return [
                    'from' => date('Y-m-d', $fromTs),
                    'to' => date('Y-m-d', $toTs),
                ];
            }
        }
    }

    $fromTs = strtotime('-365 days');
    $toTs = strtotime('+365 days');

    return [
        'from' => date('Y-m-d', $fromTs),
        'to' => date('Y-m-d', $toTs),
    ];
}

function update_reservation_find_remote_reservation(array $loginJson, string $reservationId, ?array $existingReservation = null): array
{
    $window = update_reservation_get_search_window($existingReservation);
    $from = $window['from'];
    $to = $window['to'];

    $page = 1;
    $maxPages = 100;

    log_message(
        'INFO',
        'Searching remote reservation via Get Reservations endpoint. Range=' . $from . ' -> ' . $to,
        $reservationId
    );

    while ($page <= $maxPages) {
        $response = hotelsync_get_reservations($loginJson, $from, $to, $page);

        if (!hotelsync_is_successful_response($response)) {
            throw new RuntimeException(
                'Failed to fetch reservations from HotelSync API on page ' . $page . ': '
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

            $externalId = update_reservation_extract_external_id($row);

            if ($externalId !== null && $externalId === $reservationId) {
                log_message(
                    'INFO',
                    'Remote reservation found on page ' . $page . '.',
                    $reservationId
                );

                return $row;
            }
        }

        $page++;
    }

    throw new RuntimeException(
        'Reservation not found in HotelSync API via Get Reservations endpoint for reservation_id=' . $reservationId
    );
}

$options = getopt('', ['reservation_id:']);

$reservationId = isset($options['reservation_id'])
    ? trim((string) $options['reservation_id'])
    : '';

if ($reservationId === '') {
    echo 'Error: Missing required argument --reservation_id.' . PHP_EOL;
    update_reservation_print_usage();
    exit(1);
}

log_message(
    'INFO',
    'Reservation update started.',
    $reservationId
);

echo 'Reservation update started.' . PHP_EOL;
echo 'Reservation ID: ' . $reservationId . PHP_EOL;

try {
    hotelsync_assert_credentials();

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

    echo 'Authentication check passed.' . PHP_EOL;

    $existing = reservation_find_by_external_id($reservationId);

    if ($existing !== null) {
        echo 'Local reservation found. Local ID: ' . (int) $existing['id'] . PHP_EOL;
    } else {
        echo 'Local reservation not found. Will try remote fetch and insert if found.' . PHP_EOL;
    }

    $reservationPayload = update_reservation_find_remote_reservation($loginJson, $reservationId, $existing);
    $externalReservationId = reservation_extract_external_id($reservationPayload);
    $newHash = payload_hash($reservationPayload);

    echo 'Fetched reservation from API. External ID: ' . $externalReservationId . PHP_EOL;
    echo 'New hash: ' . $newHash . PHP_EOL;

    if ($existing === null) {
        $result = reservation_upsert($reservationPayload);

        log_message(
            'INFO',
            'Reservation inserted during update flow because it did not exist locally.',
            $externalReservationId
        );

        echo 'Done. Action=' . strtoupper($result['action'] ?? 'inserted') . PHP_EOL;
        exit(0);
    }

    $oldHash = (string) ($existing['payload_hash'] ?? '');
    echo 'Old hash: ' . $oldHash . PHP_EOL;

    if ($oldHash === $newHash) {
        log_message(
            'INFO',
            'Reservation update skipped because payload hash is unchanged.',
            $externalReservationId
        );

        echo 'No changes detected. Reservation is unchanged.' . PHP_EOL;
        exit(0);
    }

    $result = reservation_upsert($reservationPayload);
    $action = $result['action'] ?? 'updated';

    log_message(
        'INFO',
        'Reservation update flow completed with action=' . $action . '.',
        $externalReservationId
    );

    echo 'Done. Action=' . strtoupper($action) . PHP_EOL;
} catch (Throwable $e) {
    log_message(
        'ERROR',
        'Reservation update failed: ' . $e->getMessage(),
        $reservationId
    );

    echo 'Error: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

exit(0);