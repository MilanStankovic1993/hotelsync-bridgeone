<?php

/**
 * Application bootstrap
 */

require_once __DIR__ . '/../lib/env.php';
load_env_file(__DIR__ . '/../.env');

require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/logger.php';
require_once __DIR__ . '/../lib/http_client.php';
require_once __DIR__ . '/../lib/hotelsync_api.php';
require_once __DIR__ . '/../lib/audit_service.php';
require_once __DIR__ . '/../lib/invoice_service.php';
require_once __DIR__ . '/../lib/reservation_service.php';

$config = app_config();

date_default_timezone_set($config['timezone'] ?? 'Europe/Belgrade');