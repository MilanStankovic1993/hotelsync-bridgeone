<?php

return [
    'app_name' => 'HotelSync BridgeOne Integration',
    'timezone' => getenv('APP_TIMEZONE') ?: 'Europe/Belgrade',

    'hotelsync' => [
        'base_url' => getenv('HOTELSYNC_BASE_URL') ?: 'https://app.otasync.me',
        'token' => getenv('HOTELSYNC_TOKEN') ?: '',
        'username' => getenv('HOTELSYNC_USERNAME') ?: '',
        'password' => getenv('HOTELSYNC_PASSWORD') ?: '',
        'id_properties' => getenv('HOTELSYNC_ID_PROPERTIES') ?: '',
        'timeout' => (int) (getenv('HOTELSYNC_TIMEOUT') ?: 30),
    ],

    'logging' => [
        'file' => getenv('LOG_FILE') ?: (__DIR__ . '/../logs/app.log'),
    ],

    'invoice' => [
        'prefix' => getenv('INVOICE_PREFIX') ?: 'HS-INV',
        'max_retries' => (int) (getenv('INVOICE_MAX_RETRIES') ?: 5),
        'number_padding' => (int) (getenv('INVOICE_NUMBER_PADDING') ?: 6),
    ],
];