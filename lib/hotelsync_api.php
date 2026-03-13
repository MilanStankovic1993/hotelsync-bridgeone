<?php

function hotelsync_config(): array
{
    return (array) app_config_get('hotelsync', []);
}

function hotelsync_base_url(): string
{
    return rtrim((string) app_config_get('hotelsync.base_url', ''), '/');
}

function hotelsync_timeout(): int
{
    return (int) app_config_get('hotelsync.timeout', 30);
}

function hotelsync_build_url(string $path): string
{
    return hotelsync_base_url() . '/' . ltrim($path, '/');
}

function hotelsync_token(): string
{
    return trim((string) app_config_get('hotelsync.token', ''));
}

function hotelsync_username(): string
{
    return trim((string) app_config_get('hotelsync.username', ''));
}

function hotelsync_password(): string
{
    return trim((string) app_config_get('hotelsync.password', ''));
}

function hotelsync_config_property_id(): string
{
    return trim((string) app_config_get('hotelsync.id_properties', ''));
}

function hotelsync_missing_login_credentials(): array
{
    $missing = [];

    if (hotelsync_token() === '') {
        $missing[] = 'token';
    }

    if (hotelsync_username() === '') {
        $missing[] = 'username';
    }

    if (hotelsync_password() === '') {
        $missing[] = 'password';
    }

    return $missing;
}

function hotelsync_has_required_login_credentials(): bool
{
    return empty(hotelsync_missing_login_credentials());
}

function hotelsync_assert_credentials(): void
{
    $missing = hotelsync_missing_login_credentials();

    if (!empty($missing)) {
        $message = 'Missing HotelSync credentials: ' . implode(', ', $missing);

        log_message('API_ERROR', $message);

        throw new RuntimeException($message);
    }
}

function hotelsync_error_response(string $message): array
{
    return [
        'success' => false,
        'http_code' => 0,
        'error' => $message,
        'raw_body' => null,
        'json' => null,
    ];
}

function hotelsync_is_successful_response(array $response): bool
{
    return isset($response['success']) && $response['success'] === true;
}

function hotelsync_default_headers(): array
{
    return [
        'Accept: application/json',
        'X-Requested-With: XMLHttpRequest',
    ];
}

function hotelsync_login(): array
{
    $missing = hotelsync_missing_login_credentials();

    if (!empty($missing)) {
        $message = 'Missing HotelSync login credentials: ' . implode(', ', $missing);
        log_message('API_ERROR', $message);

        return hotelsync_error_response($message);
    }

    $url = hotelsync_build_url('/api/user/auth/login');

    $payload = [
        'token' => hotelsync_token(),
        'username' => hotelsync_username(),
        'password' => hotelsync_password(),
        'remember' => 0,
    ];

    log_message('INFO', 'HotelSync login request started.');

    $response = http_post(
        $url,
        hotelsync_default_headers(),
        $payload,
        hotelsync_timeout(),
        'json'
    );

    if (!hotelsync_is_successful_response($response)) {
        log_message(
            'API_ERROR',
            'HotelSync login failed: ' . ($response['error'] ?? 'Unknown error')
        );

        return $response;
    }

    $json = hotelsync_response_json($response);

    if ($json === []) {
        log_message(
            'API_ERROR',
            'HotelSync login response did not return valid JSON. Raw body: ' . (string) ($response['raw_body'] ?? '')
        );

        return hotelsync_error_response('HotelSync login response did not return valid JSON.');
    }

    $pkey = hotelsync_extract_pkey($json);
    if ($pkey === '') {
        log_message(
            'API_ERROR',
            'HotelSync login response is missing pkey. JSON: ' . json_encode_pretty($json)
        );

        log_message(
            'API_ERROR',
            'HotelSync login raw body: ' . (string) ($response['raw_body'] ?? '')
        );

        return hotelsync_error_response('HotelSync login response is missing pkey.');
    }

    log_message('INFO', 'HotelSync login successful.');

    return $response;
}

function hotelsync_response_json(array $response): array
{
    if (!isset($response['json']) || !is_array($response['json'])) {
        return [];
    }

    return $response['json'];
}

function hotelsync_extract_pkey(array $loginJson): string
{
    $candidatePaths = [
        ['userInf', 'pkey'],
        ['userInfo', 'pkey'],
        ['user', 'pkey'],
        ['data', 'userInf', 'pkey'],
        ['data', 'userInfo', 'pkey'],
        ['result', 'userInf', 'pkey'],
        ['result', 'userInfo', 'pkey'],
        ['pkey'],
        ['key'],
    ];

    foreach ($candidatePaths as $path) {
        $value = $loginJson;

        foreach ($path as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                $value = null;
                break;
            }

            $value = $value[$segment];
        }

        $value = trim((string) $value);
        if ($value !== '') {
            return $value;
        }
    }

    return '';
}

function hotelsync_extract_properties(array $loginJson): array
{
    $candidatePaths = [
        ['properties'],
        ['data', 'properties'],
        ['result', 'properties'],
        ['userInf', 'properties'],
        ['userInfo', 'properties'],
    ];

    foreach ($candidatePaths as $path) {
        $value = $loginJson;

        foreach ($path as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                $value = null;
                break;
            }

            $value = $value[$segment];
        }

        if (is_array($value)) {
            return $value;
        }
    }

    return [];
}

function hotelsync_resolve_property_id(array $loginJson): string
{
    $configuredPropertyId = hotelsync_config_property_id();
    $properties = hotelsync_extract_properties($loginJson);

    if ($configuredPropertyId !== '') {
        foreach ($properties as $property) {
            $propertyId = trim((string) ($property['id_properties'] ?? ''));
            if ($propertyId === $configuredPropertyId) {
                return $configuredPropertyId;
            }
        }

        return '';
    }

    foreach ($properties as $property) {
        $propertyId = trim((string) ($property['id_properties'] ?? ''));
        if ($propertyId !== '') {
            return $propertyId;
        }
    }

    return '';
}

function hotelsync_authenticated_payload(array $loginJson, array $payload = [], bool $includeToken = false): array
{
    $pkey = hotelsync_extract_pkey($loginJson);
    $propertyId = hotelsync_resolve_property_id($loginJson);

    $authPayload = [
        'key' => $pkey,
        'id_properties' => $propertyId,
    ];

    if ($includeToken) {
        $authPayload['token'] = hotelsync_token();
    }

    return array_merge($authPayload, $payload);
}

function hotelsync_authenticated_request(
    array $loginJson,
    string $path,
    array $payload = [],
    string $bodyFormat = 'json',
    bool $includeToken = false
): array {
    $pkey = hotelsync_extract_pkey($loginJson);
    if ($pkey === '') {
        $message = 'Cannot perform HotelSync request without pkey.';
        log_message('API_ERROR', $message);

        return hotelsync_error_response($message);
    }

    $propertyId = hotelsync_resolve_property_id($loginJson);
    if ($propertyId === '') {
        $message = 'Cannot perform HotelSync request without id_properties.';
        log_message('API_ERROR', $message);

        return hotelsync_error_response($message);
    }

    $url = hotelsync_build_url($path);
    $finalPayload = hotelsync_authenticated_payload($loginJson, $payload, $includeToken);

    log_message(
        'INFO',
        'HotelSync request started: ' . $url
    );

    $response = http_post(
        $url,
        hotelsync_default_headers(),
        $finalPayload,
        hotelsync_timeout(),
        $bodyFormat
    );

    if (!hotelsync_is_successful_response($response)) {
        log_message(
            'API_ERROR',
            'HotelSync request failed for ' . $url . ' - ' . ($response['error'] ?? 'Unknown error')
        );
    }

    return $response;
}

function hotelsync_post_json(array $loginJson, string $path, array $payload = [], bool $includeToken = false): array
{
    return hotelsync_authenticated_request($loginJson, $path, $payload, 'json', $includeToken);
}

function hotelsync_post_form(array $loginJson, string $path, array $payload = [], bool $includeToken = false): array
{
    return hotelsync_authenticated_request($loginJson, $path, $payload, 'form', $includeToken);
}

function hotelsync_extract_list(array $response, array $candidateKeys = []): array
{
    $json = hotelsync_response_json($response);

    if ($json === []) {
        return [];
    }

    if (array_is_list($json)) {
        return $json;
    }

    foreach ($candidateKeys as $key) {
        if (isset($json[$key]) && is_array($json[$key])) {
            return $json[$key];
        }
    }

    foreach (['data', 'items', 'result', 'results'] as $fallbackKey) {
        if (isset($json[$fallbackKey]) && is_array($json[$fallbackKey])) {
            return $json[$fallbackKey];
        }
    }

    return [];
}

function hotelsync_ping_property_info(array $loginJson): array
{
    return hotelsync_get_property_info($loginJson);
}

/**
 * ROOM TYPES / ROOMS
 */
function hotelsync_get_room_type(array $loginJson, string $roomTypeId): array
{
    return hotelsync_post_json($loginJson, '/api/room/data/room', [
        'id_room_types' => $roomTypeId,
    ], true);
}

function hotelsync_get_room_types_with_rooms(array $loginJson): array
{
    return hotelsync_post_form($loginJson, '/api/room/data/rooms', [
        'type' => 'real',
        'details' => 1,
    ], true);
}

/**
 * PRICING / RATE PLANS
 */
function hotelsync_get_pricing_plan(array $loginJson, string $pricingPlanId): array
{
    return hotelsync_post_json($loginJson, '/api/pricingPlan/data/pricing_plan', [
        'id_pricing_plans' => $pricingPlanId,
    ], true);
}

function hotelsync_get_pricing_plans(array $loginJson): array
{
    return hotelsync_post_json($loginJson, '/api/pricingPlan/data/pricing_plans', [], true);
}

/**
 * PROPERTY INFO
 */
function hotelsync_get_property_info(array $loginJson): array
{
    return hotelsync_post_json($loginJson, '/api/property/data/propertyInfo', [], true);
}

/**
 * RESERVATIONS
 */
function hotelsync_get_reservations(array $loginJson, string $from, string $to, int $page = 1): array
{
    return hotelsync_post_json($loginJson, '/api/reservation/data/reservations', [
        'channels' => [],
        'countries' => [],
        'rooms' => [],
        'companies' => [],
        'contigents' => [],
        'pricing_plans' => [],
        'order_by' => 'date_received',
        'order_type' => 'desc',
        'filter_by' => 'date_received',
        'view_type' => 'reservations',
        'show_rooms' => 1,
        'show_nights' => 1,
        'dfrom' => $from,
        'dto' => $to,
        'page' => $page,
    ], true);
}

function hotelsync_get_reservation_by_id(array $loginJson, string $reservationId): array
{
    return hotelsync_post_json($loginJson, '/api/new_reservations/data/reservation', [
        'id_reservations' => $reservationId,
    ], true);
}

/**
 * EDIT RESERVATION BASIC
 */
function hotelsync_edit_reservation_basic(array $loginJson, array $payload): array
{
    return hotelsync_post_json($loginJson, '/api/new_reservations/action/editReservationBasic', $payload, true);
}

/**
 * INVOICE INSERT
 */
function hotelsync_insert_invoice(array $loginJson, array $payload): array
{
    return hotelsync_post_json($loginJson, '/api/invoices/data/invoice', $payload, true);
}