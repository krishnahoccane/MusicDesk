# Enterprise Connect — Webhooks

Webhooks deliver chain events to subscriber systems, signed and retried. Managed
under **Enterprise → Webhooks** (`enterprise.manage`).

## Model

- `enterprise_webhook_endpoints` — subscriber URL, encrypted signing secret,
  subscribed event types (empty = all), active flag.
- `enterprise_webhook_events` — immutable record: a globally-unique `event_id`
  (the receiver's **idempotency key**), a per-installation monotonic `sequence`
  (**ordering**), a schema `version`, the payload, and a `received` flag for events
  that arrived from elsewhere.
- `enterprise_webhook_deliveries` — one row per `(endpoint, event)`, **unique** on
  that pair, with `attempts` and `next_attempt_at`.

## Emitting & fan-out

`WebhookEmitter::emit(type, payload)` records a local event and creates one pending
delivery per active, subscribed endpoint. `ingest(event_id, …)` records an event
that arrived from a peer.

## Idempotency, ordering, loop prevention

- **Idempotency** — an `event_id` already seen is a no-op (both on emit and on
  receive); `(endpoint_id, event_id)` is unique so an event reaches an endpoint at
  most once.
- **Ordering** — deliveries go out ordered by the monotonic `sequence`.
- **Loop prevention** — an event that **arrived** from elsewhere is stored
  `received` and is **never re-emitted**; the inbound endpoint also drops any event
  whose `source_domain` is this installation.

## Delivery, HMAC & retries

`WebhookDispatcher::runDue()` (run by the core automatic-tasks loop, no cron):

- SSRF-checks the URL at send time (DNS-rebinding re-check);
- signs with `WebhookSigner` — HMAC-SHA256 over `timestamp\nbody`, plus event-id,
  delivery-id, type and source headers; a receiver rejects a stale or tampered
  payload;
- on failure, retries on the configured **backoff** schedule
  (`webhook_retry_backoff`), and marks the delivery **dead** at
  `webhook_max_attempts` — never retried forever.

## Inbound

`POST /enterprise/webhooks/receive` (behind `node.auth`) ingests a peer's event:
idempotent by `event_id`, loop-safe by `source_domain`.
