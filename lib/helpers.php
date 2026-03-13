<?php

function app_config(): array
{
    static $config = null;

    if ($config === null) {
        $config = require __DIR__ . '/../config/config.php';
    }

    return $config;
}

function app_config_get(string $key, $default = null)
{
    $config = app_config();
    $segments = explode('.', $key);
    $value = $config;

    foreach ($segments as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            return $default;
        }

        $value = $value[$segment];
    }

    return $value;
}

function slugify(string $value): string
{
    $value = trim($value);
    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9]+/i', '-', $value);
    $value = trim($value, '-');

    return $value !== '' ? $value : 'n-a';
}

function json_encode_pretty($data): string
{
    $json = json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );

    return $json !== false ? $json : 'null';
}

function normalize_for_hash($data)
{
    if (!is_array($data)) {
        return $data;
    }

    if (array_keys($data) !== range(0, count($data) - 1)) {
        ksort($data);
    }

    foreach ($data as $key => $value) {
        $data[$key] = normalize_for_hash($value);
    }

    return $data;
}

function stable_json_encode($data): string
{
    $normalized = normalize_for_hash($data);

    $json = json_encode(
        $normalized,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    return $json !== false ? $json : 'null';
}

function payload_hash($data): string
{
    return hash('sha256', stable_json_encode($data));
}