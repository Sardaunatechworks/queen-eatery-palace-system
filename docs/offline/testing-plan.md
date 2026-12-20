# Offline Resilience Testing Plan

## 1. Automated Test Suite (`src/tests/offlineResilience.test.ts`)
Executed via `npx tsx src/tests/offlineResilience.test.ts` using `fake-indexeddb/auto`:
1. Integer kobo money math (`toKobo` / `fromKobo`, zero float drift).
2. Catalog snapshot persistence (`saveCatalogSnapshot`).
3. Paystack rejection when offline.
4. Atomic rollback on insufficient stock (zero partial orders or outbox events).
5. Atomic order creation + stock deduction + payment + `order.created` outbox write.
6. Duplicate `idempotency_token` protection (no double stock deduction).
7. Dependency ordering (`order.status_updated` sets `dependsOnEventId` to parent `order.created`).
8. Inventory movement atomic write (`recordLocalInventoryMovementAtomic`).
9. Database close & reopen persistence.
10. Backup export & restore (`exportLocalBackup` / `importLocalBackup`).
11. Offline authentication 72-hour window, salted PIN verification, expiry, and `clearOfflineStaffSessions()`.
12. `SyncEngine` pending count verification.

## 2. Backend & Build Verification
- `php -l` on modified PHP controllers, routes, and middleware.
- `php api/v2/tests/test_sync_and_metrics.php` for backend sync/metrics unit checks.
- `npm run lint` (TypeScript typecheck) and `npm run build` (Vite production bundle).

## 3. Manual Windows 11 PWA Verification Checklist
- Install PWA in Chrome/Edge on Windows 11.
- Log in online as Cashier, wait for catalog sync, then toggle Chrome DevTools **Offline**.
- Place a Cash takeaway order -> verify receipt prints and stock decrements locally.
- Reload browser offline -> verify order and pending outbox count persist.
- Restore online -> verify `syncEngine` pushes `QEPL-*` order to Cloud MySQL and clears outbox.
