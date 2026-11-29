# Offline Operational Workflows

## 1. Cashier POS
- **Order Creation:** Searches cached/local menu, calculates authoritative totals via `PricingService`, assigns UUID + visible local reference **`QEPL-YYYYMMDD-NNNN`**, deducts local stock under row lock, and commits `order.created` to `sync_outbox`.
- **Payments:** Records Cash immediately (`paid`, `local_recorded` until Cloud ACK). Paystack is disabled while offline; bank transfer claims remain `pending` until verified online.
- **Receipts:** Thermal receipts print locally with the `QEPL-` reference and itemised snapshot.

## 2. Kitchen Display (KDS)
- Receives accepted orders over LAN via the shared `/sse/orders?view=kitchen` stream (preserving audio chimes, preparation notes, and QR table numbers).
- Updates `preparing`, `ready`, and `served` locally; status transitions propagate immediately to Cashier over LAN and queue in `sync_outbox` (`depends_on_event_id` linked to parent order).

## 3. Administrator
- Views live local orders, stock movements, connectivity health, outbox counts, and conflicts.
- Catalog price changes, staff permission edits, and global settings should only be performed on Cloud when online (Cloud is authoritative for reference data).

## 4. Guest QR Ordering & Remote Online Ordering
- **In-Restaurant Guest Wi-Fi:** Guests on VLAN 20 access `/q/:tableToken` and `/api/v2/qr/*` on the local server; Cashier acceptance rules and table numbers are preserved, while all staff/admin routes return HTTP 403.
- **Remote Online Customers (Option 2):** When Cloud detects missed local-node heartbeats (>150s), paid online orders are accepted into the **Pending Restaurant Confirmation** queue so sales are not lost during brief Starlink drops, without promising immediate kitchen preparation until Cashier confirmation.
