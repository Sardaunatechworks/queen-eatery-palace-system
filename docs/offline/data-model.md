# Local IndexedDB Data Model (`qepDatabase.ts`)

Database Name: `qep_local_v1` (Dexie Schema Version `1`).

| Table | Primary Key | Indexes | Purpose |
|---|---|---|---|
| `categories` | `id` | `sort_order, status` | Cached menu categories from Cloud |
| `menuItems` | `id` | `category_id, status, approval_status, name` | Cached menu items, kobo prices, and local stock counts |
| `inventoryItems` | `id` | `menu_item_id` | Local inventory thresholds & quantities |
| `stockMovements` | `movementUuid` | `menuItemId, createdAt, syncStatus` | Immutable local stock deduction & adjustment ledger |
| `tables` | `id` | `status` | Restaurant table definitions |
| `settings` | `key` | `key` | Packaging unit price (`takeaway_pack_price`) & app settings |
| `orders` | `uuid` | `cloudId, orderNumber, orderStatus, paymentStatus, syncStatus, createdAt` | Local & cached Cloud orders (`QEPL-YYYYMMDD-NNNN` offline) |
| `payments` | `paymentUuid` | `orderUuid, method, status, syncStatus` | Local payment records (Cash `paid`, Transfer `pending`; Paystack blocked offline) |
| `outbox` | `++seq` | `&eventId, &idempotencyKey, entityUuid, status, dependsOnEventId, createdAt` | Ordered, idempotent sync queue written atomically with business state |
| `conflicts` | `conflictUuid` | `entityUuid, status, createdAt` | Sync conflicts surfaced for Admin review |
| `staffSessions` | `userId` | `email, expiresAt` | Bounded 72-hour offline staff unlock snapshots (salted SHA-256 PIN hash only; zero plaintext passwords) |
| `auditEvents` | `eventUuid` | `entityType, entityId, createdAt, syncStatus` | Local operational audit trail |
| `syncCheckpoints` | `key` | `key` | Last successful catalog/sync timestamps |
