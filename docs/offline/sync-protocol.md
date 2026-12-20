# Cloud-Browser Synchronisation Protocol

## 1. Outbox Event Lifecycle
1. Offline writes in `localRepository.ts` write business records (`orders`, `menuItems`, `stockMovements`, `payments`) and append a `LocalOutboxEvent` to `qepDb.outbox` in **one atomic Dexie transaction**.
2. Each event has:
   - `eventId` (UUID v4)
   - `idempotencyKey` (e.g., `order.created:<token>`, `order.status_updated:<uuid>:<status>:<eventId>`)
   - `dependsOnEventId` (optional parent `eventId`, e.g., `order.status_updated` depends on `order.created`)
   - `status`: `pending` -> `in_flight` -> `synced` | `retrying` | `failed`

## 2. Dispatch & Retry Rules (`src/sync/syncEngine.ts`)
- **Single-flight Lock:** Only one `syncNow()` pass runs at a time.
- **Dependency Ordering:** Events whose `dependsOnEventId` is not yet `synced` are skipped until the parent event succeeds.
- **Batch Push:** Sends up to 25 ready events per request to `POST /api/v2/sync/browser-push`.
- **Backoff & Jitter:** Exponential backoff (`2s * 2^attempt` capped at `60s`, plus random jitter up to `1s`).
- **401 Handling:** Sync stops cleanly and waits for online re-authentication without discarding pending outbox events.

## 3. Server Ingestion (`POST /api/v2/sync/browser-push`)
- Requires authenticated staff session (`AuthMiddleware::verify()` + `RoleMiddleware::requireRole`).
- Calls `SyncService::ingestBatchOnCloud($events, $actorId)` which checks `sync_inbox_ledger` by `event_id` / `idempotency_key`:
  - `applied`: Newly persisted to MySQL.
  - `duplicate`: Already applied previously; browser marks local event `synced`.
  - `conflict`: Recorded in `conflicts` table for Admin reconciliation; browser marks local event `failed` and records in `qepDb.conflicts`.
