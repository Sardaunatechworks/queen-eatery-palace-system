# Data Ownership & Reconciliation Matrix

**Project:** Queen's Palace Eatery & Event Hall  
**Architecture:** Online-First Cloud + Local LAN Continuity Server (Starlink WAN)

## Core Invariants

1. **No Last-Write-Wins on Money or Stock:** Financial transactions, orders, and inventory never use timestamp-based last-write-wins. All offline mutations are recorded as immutable events with UUIDs and reconciled via explicit state transitions or compensating ledger entries.
2. **Immutable Order Price Snapshots:** Every order (`orders` + `order_items`) stores exact snapshots at creation time (`item_name`, `quantity`, `unit_price`, `subtotal`, `packaging_quantity`, `packaging_unit_price`, `packaging_fee`, `delivery_fee`, `discount_amount`, `total`, `order_type`, `table_id`, `table_number`). Historical orders are **never** recalculated against updated menu prices.
3. **Numeric Primary Key Preservation:** Existing `INT UNSIGNED` primary keys remain intact for compatibility. Reference tables (`roles`, `permissions`, `categories`, `menu_items`, `restaurant_tables`, staff `users`) are **Cloud-authoritative** and replicate exact numeric IDs downstream (`Cloud → Local`). Operational entities created offline carry `CHAR(36)` UUIDs (`order_uuid`, `item_uuid`, `transaction_uuid`, `movement_uuid`, `user_uuid`, `event_uuid`) and distinct local order numbers (`QEPL-YYYYMMDD-NNNN`).

---

## Entity-by-Entity Ownership Matrix

| Entity / Table | Normal Authority | Offline Policy (`NODE_ROLE=local`) | Sync Direction | Reconciliation & Conflict Rule |
|---|---|---|---|---|
| `categories`, `menu_items`, `system_settings` | **Cloud** | Read-only last synced snapshot; admin price/catalog edits disabled offline | `Cloud → Local` (checkpoint cursor) | Cloud overwrites local catalog metadata; in-flight/historical `order_items` keep their captured `unit_price` snapshot. |
| `roles`, `permissions`, `role_permissions`, `user_permissions`, staff `users` | **Cloud** | Read-only last synced snapshot (bcrypt `password_hash` + `status` enforced locally within max 72h offline auth window) | `Cloud → Local` | Revalidated immediately on reconnect; suspended/restricted staff are locked out locally upon sync or via Admin LAN Emergency Lockout. |
| `restaurant_tables` | **Cloud** | Read-only table-token mapping (`public_token`, `table_number`); `current_state` updated locally | `Cloud → Local` (config), `Local ↔ Cloud` (occupancy) | Table configuration owned by Cloud; occupancy derived from active orders. |
| `orders` & `order_items` (Cashier / LAN QR) | **Cloud** when online | Created locally inside atomic DB transaction with `order_uuid`, `idempotency_token`, and `QEPL-YYYYMMDD-NNNN` reference | `Local → Cloud` via `sync_outbox` | Upserted once on Cloud via `sync_inbox_ledger` (`event_id` / `idempotency_key`). Duplicate delivery returns original ACK (`cloud_entity_id`). |
| `orders` (Remote Online Customer during Starlink outage) | **Cloud** | Accepted on Cloud into **Pending Restaurant Confirmation** queue (`requires_cashier_Sync_confirm = 1`) when local node heartbeat is stale; no promise of immediate kitchen prep | `Cloud → Local` on reconnect | Pulled to Local LAN / Cashier queue on reconnect; Cashier reviews stock & sequence before accepting to Kitchen. |
| Order Workflow Status (`order_status`) | **Cloud** when online | Kitchen/Cashier emit `order.status_updated` events locally (`submitted → accepted → preparing → ready → served → completed`) | `Local ↔ Cloud` | Monotonic forward state machine (`cancelled`/`rejected` terminal). If Cloud and Local diverge (e.g., cancelled on one side while progressed on the other), record in `sync_conflicts` for Admin review without silent overwrite. |
| `inventory` & `menu_items.quantity_available` | **Derived from `stock_movements` ledger** | Local sales deduct locally using `SELECT ... FOR UPDATE` row locks (`InventoryService::deductStock`) | `Local → Cloud` (movements), `Cloud → Local` (restocks/adjustments) | Cloud replays each `movement_uuid` **exact-once**. If concurrent offline local + online cloud sales push net stock `< 0`, Cloud records the true ledger movement, clamps sellable `quantity_available` to `0` (`out_of_stock`), and logs a `negative_stock_collision` in `sync_conflicts` for physical count reconciliation. |
| `transactions` (Cash) | **Cloud** when online | Recorded locally (`payment_method='cash'`, `verification_state='local_recorded'`) with cashier ID, tendered/change, device, and `transaction_uuid` | `Local → Cloud` | Inserted once on Cloud by `transaction_uuid` / `transaction_reference`, transitioning `verification_state` to `verified` upon Cloud commit. |
| `transactions` (Paystack & Bank Transfer) | **Paystack / Cloud** | Paystack checkout disabled offline (never fabricated). Interrupted attempts & transfer claims stay `pending` / `pending_provider_verify` | `Cloud ↔ Local` | Verified exclusively server-side against Paystack API / signed webhook on Cloud using original `transaction_reference`. |
| `users` (`role = customer`) | **Cloud** when online | Queued locally with `user_uuid` if created at POS | `Local → Cloud` | Matched on Cloud by `user_uuid`, else normalised `email` / `phone`; collisions flagged for merge review rather than overwritten. |
| `audit_logs` | **Append-only** | Appended locally with `event_uuid` and `origin_node_id` | `Local → Cloud` | Append-only union deduplicated by `event_uuid`. |
