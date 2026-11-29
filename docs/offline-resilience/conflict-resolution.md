# Conflict Resolution & Reconciliation Policy

## 1. Guiding Rule
Financial transactions, orders, and stock movements **never** use timestamp last-write-wins. Conflicts are persisted explicitly in `sync_conflicts` and surfaced in **Admin → System & Bandwidth → Offline Sync & Reconciliation**.

## 2. Conflict Classes & Automated Handling

| Conflict Type | Cause | System Behaviour | Admin Action |
|---|---|---|---|
| `negative_stock_collision` | Offline dine-in sale and concurrent Cloud online sale both sold remaining units of an item | Offline order is **honoured** (food was already prepared/served); movement is recorded in `stock_movements`; `quantity_available` is clamped to `0` (`out_of_stock`); conflict row is created | Verify physical kitchen count, restock if needed, and click **Mark Reconciled**. |
| `divergent_terminal_order_status` | Order reached a terminal state (`completed`/`cancelled`/`rejected`) on Cloud while a conflicting transition arrived from Local | Cloud preserves terminal state without silent overwrite and logs both snapshots in `sync_conflicts` | Inspect local vs. cloud snapshots and confirm final financial/stock state. |
| `pending_restaurant_confirmation` | Customer paid online via Paystack while restaurant Starlink link was down | Order is saved as `paid` on Cloud with `sync_state = 'pending_restaurant_confirmation'` | Upon reconnect, Cashier reviews item availability and accepts to Kitchen (or initiates refund if sold out). |
| Menu Price Updated During Outage | Admin updated Cloud `menu_items.price` while Local POS created orders at prior synced price | Historical offline orders retain their exact `order_items.unit_price` snapshot captured at sale time; new local catalog updates apply to subsequent orders | None required (by design). |
