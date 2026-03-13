<?php

function http_request(
    string $method,
    string $url,
    array $headers = [],
    ?array $payload = null,
    int $timeout = 30,
    string $bodyFormat = 'form'
): array {
    $ch = curl_init();

    if ($ch === false) {
        return [
            'success' => false,
            'http_code' => 0,
            'error' => 'Failed to initialize cURL.',
            'raw_body' => null,
            'json' => null,
        ];
    }

    $method = strtoupper(trim($method));
    $finalHeaders = $headers;

    $options = [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_HTTPHEADER => $finalHeaders,
    ];

    if ($payload !== null) {
        if ($bodyFormat === 'json') {
            $encodedPayload = json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );

            if ($encodedPayload === false) {
                return [
                    'success' => false,
                    'http_code' => 0,
                    'error' => 'Failed to encode JSON payload.',
                    'raw_body' => null,
                    'json' => null,
                ];
            }

            $finalHeaders[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = $encodedPayload;
        } else {
            $finalHeaders[] = 'Content-Type: application/x-www-form-urlencoded; charset=UTF-8';
            $options[CURLOPT_POSTFIELDS] = http_build_query($payload);
        }
    }

    $options[CURLOPT_HTTPHEADER] = $finalHeaders;

    curl_setopt_array($ch, $options);

    $responseBody = curl_exec($ch);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    if ($curlErrno !== 0) {
        log_message(
            'HTTP_ERROR',
            'cURL error on request to ' . $url . ': ' . $curlError
        );

        return [
            'success' => false,
            'http_code' => $httpCode,
            'error' => 'cURL error: ' . $curlError,
            'raw_body' => null,
            'json' => null,
        ];
    }

    $decoded = null;

    if (is_string($responseBody) && trim($responseBody) !== '') {
        $trimmedBody = trim($responseBody);

        $decoded = json_decode($trimmedBody, true);

        if (!is_array($decoded)) {
            $jsonStart = strpos($trimmedBody, '{');
            $jsonArrayStart = strpos($trimmedBody, '[');

            $startPos = false;

            if ($jsonStart !== false && $jsonArrayStart !== false) {
                $startPos = min($jsonStart, $jsonArrayStart);
            } elseif ($jsonStart !== false) {
                $startPos = $jsonStart;
            } elseif ($jsonArrayStart !== false) {
                $startPos = $jsonArrayStart;
            }

            if ($startPos !== false) {
                $possibleJson = substr($trimmedBody, $startPos);
                $decoded = json_decode($possibleJson, true);
            }
        }
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        log_message(
            'HTTP_ERROR',
            'HTTP ' . $httpCode . ' returned from ' . $url . '. Body: ' . (string) $responseBody
        );

        return [
            'success' => false,
            'http_code' => $httpCode,
            'error' => 'HTTP error ' . $httpCode,
            'raw_body' => $responseBody,
            'json' => $decoded,
        ];
    }

    return [
        'success' => true,
        'http_code' => $httpCode,
        'error' => null,
        'raw_body' => $responseBody,
        'json' => $decoded,
    ];
}

function http_get(string $url, array $headers = [], int $timeout = 30): array
{
    return http_request('GET', $url, $headers, null, $timeout);
}

function http_post(
    string $url,
    array $headers = [],
    ?array $payload = null,
    int $timeout = 30,
    string $bodyFormat = 'form'
): array {
    return http_request('POST', $url, $headers, $payload, $timeout, $bodyFormat);
}