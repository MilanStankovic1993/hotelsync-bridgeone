# HotelSync ↔ BridgeOne Integration Service

A small procedural PHP integration service that synchronizes catalog and reservation data from the HotelSync / OTAsync API into a local BridgeOne-style MySQL database, tracks changes via payload hashes and audit logs, queues invoices with concurrency-safe numbering, and processes webhook events idempotently.

## Tech stack

This project intentionally follows the task constraints:

- PHP (procedural approach)
- MySQL
- `mysqli` extension
- `cURL`
- No framework
- No PDO

## Project structure

```text
bootstrap/
  bootstrap.php
config/
  config.php
  database.php
lib/
  audit_service.php
  db.php
  env.php
  helpers.php
  hotelsync_api.php
  http_client.php
  invoice_service.php
  logger.php
  reservation_service.php
logs/
  app.log (created automatically at runtime)
scripts/
  generate_invoice.php
  process_invoice_queue.php
  sync_catalog.php
  sync_reservations.php
  update_reservation.php
sql/
  schema.sql
webhooks/
  otasync.php
```

## What the service does

### 1. Authentication and catalog sync

- Logs in to HotelSync / OTAsync using:
  - `token`
  - `username`
  - `password`
- Extracts the runtime API `pkey` from the login response
- Resolves the property ID from the login response and/or configuration
- Fetches:
  - rooms
  - rate plans
- Stores them locally
- Detects changes using SHA-256 payload hashes
- Writes audit log entries for created/updated records

Generated local codes:

- Room code: `HS-{ROOM_ID}-{slug_room_name}`
- Rate plan code: `RP-{RATE_PLAN_ID}-{meal_plan}`

### 2. Reservation import

- Fetches reservations for a given date range
- Stores them into local `reservations`
- Maps linked rooms into `reservation_rooms`
- Maps linked rate plans into `reservation_rate_plans`
- Generates lock IDs in this format:

`LOCK-{reservation_id}-{arrival_date}`

- Uses payload hashes to detect changes
- Is idempotent: repeated imports do not create duplicates

### 3. Reservation update / cancel flow

- Fetches a reservation by external ID (using reservation list lookup flow)
- Compares remote and local payload hashes
- Skips unchanged reservations
- Updates changed reservations
- Preserves cancelled reservations in the database
- Writes audit log entries for updates and cancellations

### 4. Invoice queue and invoice numbering

- Generates invoice payloads from local reservations
- Stores them in `invoice_queue`
- Prevents duplicate invoice queue creation for the same reservation
- Generates invoice numbers with concurrency-safe sequencing:

`HS-INV-YYYY-000001`

- Uses `invoice_sequences` with transactional locking to avoid duplicate numbers

### 5. Invoice queue processor

- Processes a specific queue item or a batch of pending items
- Attempts remote invoice creation through the HotelSync invoice endpoint
- On failure:
  - increments `retry_count`
  - stores `last_error`
  - keeps status `pending` until retry limit is reached
  - sets status to `failed` after 5 failed attempts
- On success:
  - sets status to `sent`
  - writes audit log entry

### 6. Webhook endpoint

- Endpoint: `POST /webhooks/otasync.php`
- Validates JSON payload
- Computes payload hash
- Stores webhook events in `webhook_events`
- Prevents duplicate processing for identical payloads
- Supports:
  - new / created reservation events
  - updated reservation events
  - cancelled reservation events
- Updates local reservation state accordingly
- Writes audit log entries

## Database schema overview

Main tables:

- `rooms`
- `rate_plans`
- `reservations`
- `reservation_rooms`
- `reservation_rate_plans`
- `audit_logs`
- `invoice_queue`
- `invoice_sequences`
- `webhook_events`

### Design notes

- Business entities store `raw_payload_json` for traceability
- `payload_hash` is used for change detection and idempotency
- `audit_logs` records important lifecycle actions
- `webhook_events.payload_hash` is unique to prevent duplicate processing
- `invoice_queue.invoice_number` is unique to prevent duplicate invoice numbers

## Configuration

Create a `.env` file in the project root.

Example:

```env
APP_TIMEZONE=Europe/Belgrade

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=hotelsync_bridgeone
DB_USER=root
DB_PASS=
DB_CHARSET=utf8mb4

HOTELSYNC_BASE_URL=https://app.otasync.me
HOTELSYNC_TOKEN=775580f2b13be0215b5aee08a17c7aa892ece321
HOTELSYNC_USERNAME=your_username
HOTELSYNC_PASSWORD=your_password
HOTELSYNC_ID_PROPERTIES=your_property_id
HOTELSYNC_TIMEOUT=30

LOG_FILE=logs/app.log
INVOICE_PREFIX=HS-INV
INVOICE_MAX_RETRIES=5
INVOICE_NUMBER_PADDING=6
```

Notes:

- `HOTELSYNC_USERNAME`, `HOTELSYNC_PASSWORD` and property-specific access come from the OTAsync test account
- `HOTELSYNC_ID_PROPERTIES` should match the demo / test property ID visible in OTAsync
- `LOG_FILE` can be left empty to use the default `logs/app.log`

## Installation and setup

### 1. Clone the repository

```bash
git clone https://github.com/MilanStankovic1993/hotelsync-bridgeone.git
cd hotelsync-bridgeone
```

### 2. Create the database

```sql
CREATE DATABASE hotelsync_bridgeone CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### 3. Import the schema

```bash
mysql -u root -p hotelsync_bridgeone < sql/schema.sql
```

### 4. Create `.env`

Copy the example values above and fill in valid credentials.

### 5. Make sure PHP has required extensions enabled

- `mysqli`
- `curl`
- `json`

## CLI scripts

### Catalog sync

```bash
php scripts/sync_catalog.php
```

What it does:

- logs in
- validates auth with property info request
- fetches rooms
- fetches rate plans
- inserts / updates records locally
- logs created / updated / unchanged counts

### Reservation sync

```bash
php scripts/sync_reservations.php --from=2026-01-01 --to=2026-03-31
```

What it does:

- logs in
- validates auth
- fetches reservations for the date range
- inserts / updates reservations and linked entities
- logs inserted / updated / unchanged / failed counts

### Reservation update by external ID

```bash
php scripts/update_reservation.php --reservation_id=2696644
```

What it does:

- logs in
- validates auth
- loads the local reservation
- finds the remote reservation
- compares payload hashes
- updates only if changed
- logs unchanged / updated state

### Generate invoice queue item

```bash
php scripts/generate_invoice.php --reservation_id=1
```

What it does:

- loads a local reservation by local DB ID
- prevents invoice creation for cancelled reservations
- prevents duplicate invoice queue creation for the same reservation
- creates invoice payload
- generates a concurrency-safe invoice number
- inserts queue row with `pending` status

### Process invoice queue

Process one queue item:

```bash
php scripts/process_invoice_queue.php --invoice_queue_id=1
```

Process a batch of pending items:

```bash
php scripts/process_invoice_queue.php --limit=10
```

What it does:

- loads pending queue items
- attempts remote invoice creation
- on success: marks as `sent`
- on failure: increments retry counter and stores last error
- after 5 failed attempts: marks item as `failed`

## Webhook endpoint

Endpoint:

```text
POST /webhooks/otasync.php
```

Example update payload:

```json
{
  "event_type": "updated",
  "reservation_id": "2696644"
}
```

Example cancel payload:

```json
{
  "event_type": "reservation_cancelled",
  "reservation_id": "2696644"
}
```

What it does:

- validates request body
- validates JSON
- hashes payload
- stores webhook event
- skips duplicate payloads
- resolves reservation payload
- updates local reservation state
- marks webhook as processed

## Logging

The service writes a plain text log file to:

```text
logs/app.log
```

Logged information includes:

- timestamp
- event type
- message
- reservation ID or external ID when available

Examples of logged operations:

- catalog sync start/end
- reservation sync start/end
- invoice queue processing
- webhook handling
- HTTP errors from remote endpoints

## Audit log behavior

Important business operations are also stored in the `audit_logs` table, including:

- room created / updated
- rate plan created / updated
- reservation created / updated / cancelled
- invoice queued / failed / processed
- webhook processed / failed

This gives a structured history in the database in addition to the plain text log file.

## Final tested scenarios

The project was tested end-to-end against the OTAsync / HotelSync test environment.

### Successfully verified

- login works and runtime `pkey` is extracted from the login response
- property auth check succeeds
- room sync inserts rooms on first run and marks them unchanged on second run
- rate plan sync inserts rate plans on first run and marks them unchanged on second run
- reservation sync inserts reservations on first run and marks them unchanged on second run
- reservation rooms and rate plans are mapped into child tables
- `update_reservation.php` correctly skips unchanged reservations via payload hash comparison
- invoice queue item creation works
- duplicate invoice queue creation for the same reservation is blocked
- invoice numbering is generated as `HS-INV-YYYY-000001`
- invoice retry processor increments retry count and marks the item `failed` after 5 failed attempts
- update webhook processing works
- cancel webhook processing works
- webhook deduplication by payload hash works

## Important integration notes / known behavior

### 1. Reservation detail endpoint returned HTTP 405 in the test environment

During testing, the following endpoint returned HTTP 405:

```text
/api/new_reservations/data/reservation
```

Because of that, the project includes a robust fallback:

- first try detail endpoint
- if that fails or does not return a usable payload, fall back to reservation list search via:

```text
/api/reservation/data/reservations
```

This fallback was successfully used during webhook handling and update flows.

### 2. Remote invoice creation endpoint returned HTTP 500 in the test environment

During queue processing, the remote OTAsync invoice endpoint responded with HTTP 500 and a backend SQL error similar to:

```text
Error preparing statement: You have an error in your SQL syntax ... near 'AND id_invoices_services IN (1)'
```

This error came from the remote test environment, not from the local queue processor logic.

Because of this, the failure path was tested in practice:

- retry increments
- `last_error` is stored
- status remains `pending` until retry limit is reached
- after 5 failed attempts the queue item is marked `failed`

## Why some decisions were made

### Why payload hashes?

Payload hashes make the integration idempotent and efficient:

- repeated syncs do not produce duplicate updates
- repeated webhooks do not produce duplicate effects
- change detection is simple and reliable

### Why store raw payload JSON?

It makes debugging and audit easier:

- original source payload remains available
- useful for investigating mapping differences
- helps when the external API has inconsistent structures

### Why use a queue for invoices?

Invoice creation is treated as a separate asynchronous concern:

- reservation import stays simple
- invoice sending can be retried safely
- remote API failures do not break the rest of the sync logic

## Limitations and production improvements

This task solution intentionally focuses on a stable integration core. In a production system I would additionally add:

- stronger payload schema validation per endpoint
- structured configuration validation on startup
- better HTTP response classification (4xx vs 5xx vs transport)
- exponential backoff for invoice retries
- scheduled / cron-based queue processor execution
- stronger logging correlation IDs across request flows
- unit/integration tests for hash and mapping functions
- webhook signature verification if supported by the upstream system
- stricter locking / worker coordination for multi-process queue workers

## How to run a quick demo

Recommended order:

1. Import schema
2. Configure `.env`
3. Run catalog sync
4. Run reservation sync
5. Run reservation update for one known external reservation ID
6. Generate invoice for one active reservation
7. Process invoice queue
8. Send test webhook payloads

Example sequence:

```bash
php scripts/sync_catalog.php
php scripts/sync_reservations.php --from=2026-01-01 --to=2026-03-31
php scripts/update_reservation.php --reservation_id=2696644
php scripts/generate_invoice.php --reservation_id=1
php scripts/process_invoice_queue.php --invoice_queue_id=1
```

## Submission note

This project intentionally prioritizes:

- clean procedural structure
- predictable database model
- idempotent integration behavior
- explicit logging and auditing
- practical resilience against real API inconsistencies observed in testing

