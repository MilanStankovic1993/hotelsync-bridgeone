CREATE TABLE IF NOT EXISTS rooms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    external_room_id VARCHAR(100) NOT NULL,
    room_code VARCHAR(255) NOT NULL,
    name VARCHAR(255) NOT NULL,
    slug_name VARCHAR(255) NOT NULL,
    raw_payload_json LONGTEXT NULL,
    payload_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_rooms_external_room_id (external_room_id),
    UNIQUE KEY uq_rooms_room_code (room_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS rate_plans (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    external_rate_plan_id VARCHAR(100) NOT NULL,
    rate_plan_code VARCHAR(255) NOT NULL,
    name VARCHAR(255) NOT NULL,
    meal_plan VARCHAR(100) NOT NULL,
    raw_payload_json LONGTEXT NULL,
    payload_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_rate_plans_external_rate_plan_id (external_rate_plan_id),
    UNIQUE KEY uq_rate_plans_rate_plan_code (rate_plan_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS reservations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    external_reservation_id VARCHAR(100) NOT NULL,
    lock_id VARCHAR(255) NOT NULL,
    status VARCHAR(100) NOT NULL,
    guest_name VARCHAR(255) NOT NULL,
    guest_email VARCHAR(255) NULL,
    arrival_date DATE NOT NULL,
    departure_date DATE NOT NULL,
    currency VARCHAR(10) NOT NULL,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    payload_hash CHAR(64) NOT NULL,
    raw_payload_json LONGTEXT NULL,
    is_cancelled TINYINT(1) NOT NULL DEFAULT 0,
    cancelled_at DATETIME NULL,
    last_synced_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_reservations_external_reservation_id (external_reservation_id),
    UNIQUE KEY uq_reservations_lock_id (lock_id),
    KEY idx_reservations_arrival_date (arrival_date),
    KEY idx_reservations_departure_date (departure_date),
    KEY idx_reservations_status (status),
    KEY idx_reservations_is_cancelled (is_cancelled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS reservation_rooms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reservation_id INT UNSIGNED NOT NULL,
    room_id INT UNSIGNED NULL,
    external_room_id VARCHAR(100) NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    raw_payload_json LONGTEXT NULL,
    payload_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_reservation_rooms_reservation_external_room (reservation_id, external_room_id),
    KEY idx_reservation_rooms_room_id (room_id),
    KEY idx_reservation_rooms_external_room_id (external_room_id),
    CONSTRAINT fk_reservation_rooms_reservation
        FOREIGN KEY (reservation_id) REFERENCES reservations(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_reservation_rooms_room
        FOREIGN KEY (room_id) REFERENCES rooms(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS reservation_rate_plans (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reservation_id INT UNSIGNED NOT NULL,
    rate_plan_id INT UNSIGNED NULL,
    external_rate_plan_id VARCHAR(100) NOT NULL,
    raw_payload_json LONGTEXT NULL,
    payload_hash CHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_reservation_rate_plans_reservation_external_rate_plan (reservation_id, external_rate_plan_id),
    KEY idx_reservation_rate_plans_rate_plan_id (rate_plan_id),
    KEY idx_reservation_rate_plans_external_rate_plan_id (external_rate_plan_id),
    CONSTRAINT fk_reservation_rate_plans_reservation
        FOREIGN KEY (reservation_id) REFERENCES reservations(id)
        ON DELETE CASCADE,
    CONSTRAINT fk_reservation_rate_plans_rate_plan
        FOREIGN KEY (rate_plan_id) REFERENCES rate_plans(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS audit_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entity_type VARCHAR(100) NOT NULL,
    entity_id INT UNSIGNED NULL,
    external_id VARCHAR(100) NULL,
    event_type VARCHAR(100) NOT NULL,
    old_hash CHAR(64) NULL,
    new_hash CHAR(64) NULL,
    message TEXT NOT NULL,
    raw_payload_json LONGTEXT NULL,
    created_at DATETIME NOT NULL,
    KEY idx_audit_logs_entity_type (entity_type),
    KEY idx_audit_logs_entity_id (entity_id),
    KEY idx_audit_logs_external_id (external_id),
    KEY idx_audit_logs_event_type (event_type),
    KEY idx_audit_logs_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS invoice_queue (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_number VARCHAR(50) NOT NULL,
    reservation_id INT UNSIGNED NOT NULL,
    guest_name VARCHAR(255) NOT NULL,
    arrival_date DATE NOT NULL,
    departure_date DATE NOT NULL,
    line_items_json LONGTEXT NOT NULL,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    currency VARCHAR(10) NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'pending',
    retry_count INT NOT NULL DEFAULT 0,
    last_error TEXT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_invoice_queue_invoice_number (invoice_number),
    UNIQUE KEY uq_invoice_queue_reservation_id (reservation_id),
    KEY idx_invoice_queue_status (status),
    KEY idx_invoice_queue_retry_count (retry_count),
    CONSTRAINT fk_invoice_queue_reservation
        FOREIGN KEY (reservation_id) REFERENCES reservations(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS webhook_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_type VARCHAR(100) NOT NULL,
    external_reservation_id VARCHAR(100) NULL,
    payload_hash CHAR(64) NOT NULL,
    raw_payload_json LONGTEXT NOT NULL,
    is_processed TINYINT(1) NOT NULL DEFAULT 0,
    processed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_webhook_events_payload_hash (payload_hash),
    KEY idx_webhook_events_event_type (event_type),
    KEY idx_webhook_events_external_reservation_id (external_reservation_id),
    KEY idx_webhook_events_is_processed (is_processed)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS invoice_sequences (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sequence_year INT NOT NULL,
    last_number INT NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_invoice_sequences_sequence_year (sequence_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;