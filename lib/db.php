<?php

function db(): mysqli
{
    static $connection = null;

    if ($connection instanceof mysqli) {
        return $connection;
    }

    $dbConfig = require __DIR__ . '/../config/database.php';

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    try {
        $connection = new mysqli(
            $dbConfig['host'],
            $dbConfig['username'],
            $dbConfig['password'],
            $dbConfig['database'],
            (int) $dbConfig['port']
        );

        $connection->set_charset((string) $dbConfig['charset']);

        return $connection;
    } catch (Throwable $e) {
        log_message('ERROR', 'Database connection failed: ' . $e->getMessage());
        throw new RuntimeException('Database connection failed.');
    }
}