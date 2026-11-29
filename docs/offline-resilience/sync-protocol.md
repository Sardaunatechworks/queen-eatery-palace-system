# Application-Level Event Synchronisation Protocol

**Schema Version:** `1`  
**Transport:** HTTPS JSON over REST (`/api/v2/sync/*`), authenticated via mutual HMAC-SHA256 node credentials.

## 1. Event Envelope Specification

Every outbox record in `sync_outbox` and wire payload in `POST /api/v2/sync/push` conforms to:

```json
{
  "event_id": "01937b6a-8c42-7d30-9a11-4f82c1e90123",
  "entity_type": "order",
  "entity_uuid": "9f4d2c11-53b0-4a8e-8d19-2b71c0a44e10",
  "operation": "order.created",
  "origin_node_id": "qep-lan-01",
  "origin_device_id": "pos-terminal-1",
  "occurred_at": "2026-11-29T15:30:12Z",
  "schema_version": 1,
  "idempotency_key": "order.created:9f4d2c11-53b0-4a8e-8d19-2b71c0a44e10",
  "depends_on_event_id": null,
  "payload": { }
}
```

### Supported Operations (`v1`)
1. `order.created` — Atomic snapshot of order header, `order_items[]`, initial `stock_movements[]` (`movement_uuid`), and optional immediate cash `transaction` (`transaction_uuid`).
2. `order.status_updated` — Status transition (`from_status`, `to_status`, `actor_user_id`, `reason`, and `order_restore` movement UUIDs if cancelled/rejected). Depends on parent `order.created` if the order originated locally.
3. `payment.cash_recorded` — Cash settlement for dine-in/after-meal order (`order_uuid`, `transaction_uuid`, `transaction_reference`, `amount`, `amount_tendered`, `change_due`, `cashier_id`).
4. `payment.transfer_claimed` — Unverified transfer claim (`verification_state = 'pending_provider_verify'`), requiring post-reconnect confirmation.
5. `inventory.movement_recorded` — Standalone authorised stock movement (`wastage`, `damaged`, `stock_in`) with `movement_uuid`.
6. `audit.logged` — Append-only audit entry with `event_uuid`.

---

## 2. Authentication & Replay Protection

Every request from the Local Sync Worker to Cloud (`/api/v2/sync/push`, `/api/v2/sync/pull`, `/api/v2/sync/heartbeat`) carries:
- `X-QEP-Node-Id`: Registered local server identifier (e.g., `qep-lan-01`).
- `X-QEP-Timestamp`: Unix epoch seconds (rejected if drift > `±300s`).
- `X-QEP-Signature`: `hex(hmac_sha256(node_id + "\n" + timestamp + "\n" + method + "\n" + uri + "\n" + sha256(raw_body), SYNC_SHARED_SECRET))`.

---

## 3. Transactional Outbox & Inbound Idempotency Guarantees

### Local Write Path (`NODE_ROLE=local`)
1. `BEGIN` MySQL transaction.
2. Execute domain logic (`OrderService` / `GuestOrderService` / `InventoryService`) with `SELECT ... FOR UPDATE` row locks.
3. Insert corresponding event(s) into `sync_outbox` (`status = 'pending'`).
4. `COMMIT`. If any step throws, `ROLLBACK` — zero orphaned orders or missing outbox events.

### Cloud Ingestion Path (`POST /api/v2/sync/push`)
Processes events sequentially within a bounded batch (`<= 50` events), isolating each event in its own DB savepoint/transaction so **one poison or conflicting event never blocks unrelated events**:
1. Lookup `event_id` or `idempotency_key` in `sync_inbox_ledger`.
2. **If found:** Immediately return the stored acknowledgement (`status: 'already_acked'`, `cloud_entity_id`, `result_json`). Safe across lost HTTP responses, worker crashes, and timeouts.
3. **If new:** Validate schema, actor role/status, and business invariants (using the event's immutable order price snapshot rather than live menu prices).
4. Apply mutation, write `sync_inbox_ledger` row, and commit atomically.
5. If a business conflict occurs (e.g., divergent terminal order status or stock pushed below zero by concurrent online order), write a detailed record into `sync_conflicts`, return `status: 'conflict'` (or `'acked_with_conflict'` for honoured dine-in stock collisions), and surface in the Admin Resilience Console.

---

## 4. Downstream Reference & Queue Pull (`GET /api/v2/sync/pull`)

- Uses monotonic checkpoint cursors stored in `sync_checkpoints` (`catalog_cursor`, `staff_cursor`, `cloud_orders_cursor`).
- Pulls updated `categories`, `menu_items`, `inventory` baselines, `restaurant_tables`, `system_settings`, `roles`/`permissions`/staff `users`, and any Cloud online orders queued in **Pending Restaurant Confirmation** during a Starlink outage.
- Returns `has_more` + `next_cursor`; skips payload transfer when unchanged.

---

## 5. Outage Detection & Remote Order Queueing (Starlink Option 2)

1. Local Sync Worker sends `POST /api/v2/sync/heartbeat` every `30s` when online.
2. Cloud stores `last_seen_at` in `local_node_heartbeats`.
3. If `SYNC_ENFORCE_HEARTBEAT=true` and `NOW() - last_seen_at > 120s`, Cloud marks restaurant connectivity as `degraded_offline`:
   - Public online customer orders are still accepted and Paid via Paystack, but tagged `sync_state = 'pending_restaurant_confirmation'` and customer UI displays a clear notice that the restaurant is temporarily offline and the Cashier will confirm preparation sequence immediately upon reconnection.
   - Upon Starlink recovery, the Local Worker pulls these orders, alerts the Cashier, and reconciles stock safely.
