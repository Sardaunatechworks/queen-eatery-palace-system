# Queen's Palace Eatery — Local-First Offline Architecture

## 1. Deployment Target & Constraints
- **Target Workstation:** Single Windows 11 desktop/laptop running Chrome or Edge (installed as a PWA).
- **Cloud Stack:** React/Vite SPA on Vercel (`www.queenspalaceeatery.com`), PHP 8.3 MVC API + MySQL 8 on DirectAdmin (`api.queenspalaceeatery.com`).
- **No Local Server Assumption:** Runs entirely inside the browser via IndexedDB (Dexie.js) + Service Worker (`public/sw.js`). No XAMPP, local PHP, local MySQL, or dedicated LAN server is required.

## 2. Core Components
1. **Service Worker (`public/sw.js`):**
   - Caches static app shell (`/`, `/offline.html`, icons, hashed JS/CSS bundles) under `qep-app-shell-v3`.
   - **Never caches `/api/` responses** so private/authenticated staff data and balances are never leaked into shared cache storage.
   - Safe update flow via `PwaUpdateBanner.tsx` and explicit `SKIP_WAITING` message.
2. **IndexedDB Local Operational Store (`src/db/qepDatabase.ts`):**
   - Managed via Dexie.js (`QepLocalDatabase`).
   - Requests `navigator.storage.persist()` and reports `navigator.storage.estimate()` quota in Admin System Health.
3. **Atomic Local Repository (`src/repositories/localRepository.ts`):**
   - Wraps business writes + outbox event writes in a single Dexie read-write transaction (`db.transaction('rw', ...)`).
   - Uses integer minor units (`toKobo` / `fromKobo`) for all monetary math.
4. **Foreground Sync Engine (`src/sync/syncEngine.ts`):**
   - Single-flight lock, dependency-ordered outbox dispatch (`dependsOnEventId`), exponential backoff with jitter, and Cloud catalog refresh.
   - **Browser Background Sync:** Treated as a best-effort bonus; primary sync runs when the tab is open (startup, `online` event, periodic interval, and manual **Sync Now**).
5. **Cloud Ingestion Endpoint (`api/v2/controllers/SyncController.php` -> `POST /api/v2/sync/browser-push`):**
   - Authenticated via `AuthMiddleware::verify()` + `RoleMiddleware::requireRole(...)` (`super_admin`, `admin`, `cashier`, `kitchen`).
   - Delegates to `SyncService::ingestBatchOnCloud()` backed by `sync_inbox_ledger` idempotency keys.
