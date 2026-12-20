# Queen's Palace Eatery & Event Hall
## Online-First, Offline-Resilient Architecture
### Development-Ready Implementation Prompt

**Objective:** Keep the existing online restaurant system as the normal production platform, while allowing cashier, kitchen and authorised admin devices to continue essential operations together over the restaurant's local Wi-Fi during temporary internet or cloud API outages. When connectivity returns, all eligible operations must synchronise safely with the cloud.

## 1. Confirmed project decisions

- Online-first operation remains the default.
- Existing cloud frontend, API and database remain in service.
- A dedicated local LAN server provides continuity during outages.
- Cashier, kitchen and authorised admin devices share local operational data.
- Synchronisation resumes automatically when cloud connectivity returns.
- This is not a permanent move to local hosting and not a scheduled morning/evening sync model.
- Preserve existing business workflows, permissions, payments, inventory rules and UI wherever possible.

**Existing stack:** React 19 + Vite on Vercel; PHP 8.3 MVC API on DirectAdmin; MySQL 8; Paystack; existing SSE and polling.

The supplied investigation also reports:
- The cloud API route `/api/v2/cms` returned an nginx 404 HTML page. Restore and verify API routing before validating other changes.
- DirectAdmin serves the PHP API and uploads; Vercel JS/CSS bundle traffic does not count toward DirectAdmin bandwidth.
- Duplicate SSE streams, menu refetches, redundant kitchen REST calls, frequent profile reconnects, decentralised polling and unoptimised uploaded images are significant identified traffic issues.
- Existing order items are already batch-loaded and route-level React lazy loading already exists. Do not reintroduce N+1 queries or duplicate existing work.

## 2. Target architecture

### Cloud environment
Keep the existing Vercel frontend, DirectAdmin PHP API and cloud MySQL production database. The cloud remains the primary source of truth during normal connected operation and continues handling public/remote access, Paystack verification and central reporting.

### Local LAN environment
Provision a dedicated local server inside the restaurant.

Recommended starting specification:
- Intel Core i5 / Ryzen 5 equivalent or better.
- 16GB RAM, 512GB SSD.
- Gigabit Ethernet, static LAN IP and UPS.
- Ubuntu Server LTS or another supported server OS.
- Local PHP API compatible with the existing PHP application.
- Local MySQL database for operational continuity.
- Durable synchronisation worker, outbox and inbound event ledger.
- Health monitoring and local backup.

Reuse existing PHP business logic. Do not create divergent pricing, inventory or order rules.

### Client devices
Cashier, kitchen and authorised admin devices must be able to reach the local API over restaurant Wi-Fi during an internet outage.

The frontend must also remain available offline. Evaluate and implement one of:
1. A PWA/service-worker cached application shell that can call the local API; or
2. A locally served copy of the built frontend.

Do not assume Vercel can be reached when the internet is down. Explicitly test that staff can open or resume the app over LAN.

Use actual cloud and local API health checks. `navigator.onLine` alone is insufficient.

Expose clear states:
- Online and synchronised.
- Online with pending sync.
- Cloud unavailable, local server available.
- Offline local operation.
- Local server unavailable.
- Synchronising.
- Sync failed / conflict requires review.

## 3. Phase 0: Restore production API first

The investigation reported that `https://api.queenspalaceeatery.com/api/v2/cms` returned an nginx 404 HTML page without expected CORS headers.

Before architecture work:
1. Verify DirectAdmin subdomain document root.
2. Confirm correct PHP `index.php` and `.htaccess` rewrite placement.
3. Confirm API requests reach the PHP front controller.
4. Verify PHP execution and database connectivity.
5. Verify CORS for `https://queenspalaceeatery.com` and `https://www.queenspalaceeatery.com`.
6. Verify preflight OPTIONS, authentication, public and protected endpoints.
7. Verify TLS and redirects.
8. Record a working production baseline.

Do not assume a browser CORS message means CORS is the root cause. Inspect the actual HTTP response and routing.

## 4. Local network and security foundation

- Assign a static LAN IP and local hostname to the server.
- Configure firewall rules for required LAN access only.
- Do not expose MySQL directly to client devices.
- Keep guest Wi-Fi isolated from staff and server management networks.
- Allow guest devices to access only intended QR ordering routes.
- Protect server administration with strong credentials.
- Configure service auto-start, health checks, disk monitoring and backup.
- Document UPS and power-loss recovery.
- Do not expose local admin/database services publicly.

## 5. Synchronisation protocol

Do not copy MySQL database files or blindly replicate whole tables. Implement application-level event synchronisation.

### Stable identifiers
Use UUIDs for synchronisable entities/events, including orders, payments/payment attempts, inventory movements, offline-created customers and audit events. Preserve existing numeric primary keys where the current application depends on them; add UUIDs/external IDs compatibly.

Each event should carry:
- `event_id` UUID.
- `entity_type` and `entity_uuid`.
- `operation`.
- `origin_node_id` and `origin_device_id`.
- `occurred_at` UTC timestamp.
- `schema_version`.
- `idempotency_key`.
- Validated minimal payload.
- Sync status, attempt count and last error.

Never trust client-submitted prices, totals, permissions or payment status without server-side validation.

### Transactional outbox
Every local business operation and its outbox event must be committed in the same local database transaction. For an offline order, atomically save the order, items, required inventory movement/reservation and outbox event. If any required step fails, roll back the complete operation.

### Inbound ledger and idempotency
Cloud must keep a durable processed-event ledger. Local must deduplicate inbound cloud events. Repeated event delivery must never create a second order, payment or inventory movement. Return the original acknowledgement/result when possible.

Retries must remain safe after browser refresh, API timeout, service restart or lost acknowledgement.

### Durable state
Track pending, processing, synced, retrying, conflict, failed and requires-review states. Persist sync cursors/checkpoints, acknowledgements and errors. Never silently discard failed events.

## 6. Data ownership and conflict rules

Create `docs/offline-resilience/data-ownership-matrix.md` before coding.

Initial policy to validate against the real schema:

| Data | Normal authority | Offline policy | Reconciliation |
|---|---|---|---|
| Menu/categories/prices/settings | Cloud | Last synchronised snapshot | Cloud updates flow to local; historical order snapshots remain immutable |
| Staff/permissions | Cloud | Last synchronised authorised snapshot | Revalidate on reconnect |
| New orders | Cloud when online | Local server creates offline orders | Upload by UUID/idempotency key |
| Kitchen status | Cloud when online | Local status events | Apply valid transitions |
| Inventory | Movement ledger | Local movements | Merge immutable movements, never overwrite quantity blindly |
| Customers | Cloud when online | Queue local creation | Match by stable IDs and explicit duplicate rules |
| Payments | Provider/cloud verification | Cash may be recorded locally; external payment remains unverified | Verify and reconcile |
| Audit | Cloud when online | Local append-only events | Append with origin metadata |

Never use last-write-wins for financial or inventory data. Use immutable events and compensating events for corrections.

Every order must retain snapshots of item names, quantities, unit prices, discounts, packaging fees, applicable charges, total, order type and table number. Do not recalculate historical orders using current menu prices.

## 7. Online-first client behaviour

Build one central connectivity manager and API-origin resolver.

- Use cloud API when healthy.
- Use local API for supported operations during cloud outage.
- Do not send the same transaction independently to both APIs.
- Use one stable idempotency key for each operation.
- Do not automatically retry non-idempotent POST/PATCH requests unless idempotency is implemented.
- Do not switch API origin mid-transaction without preserving its operation identity and outcome.
- Clearly show when an operation is saved locally but not cloud-confirmed.

Offline authentication must not become an access-control bypass. Use a previously authenticated device session or an explicitly designed offline staff authentication flow. Never store plaintext passwords. Enforce the last synchronised permission snapshot, define a maximum offline authorisation window, revalidate on reconnect and provide an authorised LAN emergency lockout.

## 8. Offline workflows

### Cashier
Must be able to use the cached menu, search items, create dine-in/takeaway orders, calculate using synchronised price snapshots, apply only authorised discounts, record cash, print receipts and view local order status. Assign every order a UUID and visible local reference.

### Kitchen
Must receive cashier-accepted orders over LAN, see quantities, preparation notes and table numbers, update New/Preparing/Ready statuses and send updates to cashier locally. Preserve kitchen chimes and alerts.

### Admin
May view local orders, stock movements, sync status, pending events and conflicts. High-risk configuration changes such as prices, permissions and global settings should normally be disabled offline unless specifically approved.

### QR guest ordering
May work over restaurant Wi-Fi if the local route/frontend, table-token mapping and local API are available. Preserve cashier acceptance rules and table numbers. Do not expose staff routes to guests.

### Remote ordering
Remote orders cannot reach the restaurant LAN during an internet outage. Either temporarily show public ordering unavailable or accept remote orders into a controlled cloud queue for delivery to local server after reconnection. Do not promise immediate kitchen processing while disconnected. Require cashier review where ordering sequence or stock may conflict.

## 9. Payments and financial safety

### Paystack
Paystack requires internet for initiation/verification. Offline:
- Never fabricate successful payment.
- Never treat a browser redirect/local state as proof of payment.
- Record an attempt as pending/unverified where appropriate.
- Verify server-side after reconnection using the original reference.
- Preserve unique references and idempotency.
- Reconcile webhook and verification results safely.

### Cash
Record locally with cashier identity, amount received, change, order UUID, timestamp, device and audit event. Mark as locally recorded/pending cloud sync until acknowledged.

### Bank transfer
Offline transfer claims remain pending verification. Do not automatically mark paid.

Provide reconciliation reports for cash orders, pending payment attempts, duplicate delivery attempts, inventory movements, failed sync events and conflicts.

## 10. Inventory consistency

Synchronise stock movements, not absolute quantities.

- Give every movement a unique event ID.
- Preserve item, movement type, quantity, actor, timestamp and source.
- Apply each movement once in cloud.
- Use transactions and row locking locally.
- Preserve existing negative-stock rules.
- Define how local sales and cloud-originated sales are reconciled while disconnected.
- If exact stock cannot be guaranteed, flag discrepancies for authorised review rather than silently overwriting stock.

## 11. Synchronisation worker

Run a durable background worker on the local server.

### When connected
- Synchronise continuously.
- Upload pending local events in bounded batches.
- Fetch authorised cloud changes since last checkpoint.
- Record acknowledgements.
- Update local sync states.
- Avoid downloading unchanged reference data repeatedly.

### During outage
- Keep local API/database available.
- Continue supported local operations.
- Persist outbox events.
- Pause cloud retries with exponential backoff.
- Never block cashier/kitchen operations waiting for cloud.

### On recovery
1. Verify cloud API health and authentication.
2. Resume sync.
3. Upload pending events in dependency-safe order.
4. Send event IDs and idempotency keys.
5. Receive durable acknowledgements.
6. Fetch cloud changes since last cursor.
7. Apply explicit conflict rules.
8. Refresh local projections.
9. Mark acknowledged events synced.
10. Surface unresolved conflicts to authorised admin.

A bad event must not block unrelated events indefinitely. Persist checkpoints and resume safely after worker restart.

## 12. Complete the original bandwidth optimisation work

Offline resilience does not replace the existing performance plan.

Implement the investigation's evidence-based fixes:

### SSE and redundant REST traffic
- One shared `OrdersStreamProvider` owns the appropriate `/sse/orders` subscription.
- Global notifier, cashier and kitchen consume the shared stream.
- Kitchen uses SSE payload instead of triggering three extra REST calls for orders/menu/categories.
- Cashier must not refetch the full menu on every order event.
- Refresh menu only on menu/stock update events or after relevant sale.
- Reduce excessive profile stream reconnects and remove duplicate profile polling where safe.
- Preserve instant permission updates, kitchen chimes, cashier alerts and notifications.

### Polling
- Shared polling manager.
- One timer per resource key.
- Reference-counted subscribers.
- Pause non-essential polling on hidden tabs.
- Immediate refresh when tab becomes visible.
- No overlapping requests.
- Cleanup on logout.
- Exponential backoff and connection awareness.

### Lean API responses
- Replace unnecessary `SELECT *` with explicit fields.
- Provide distinct kitchen/cashier order views.
- Exclude served/irrelevant orders from kitchen active list.
- Keep receipt and financial fields in cashier view.
- Dashboard endpoints return aggregates.
- Paginate large lists.
- Preserve fields needed by receipts, Paystack, inventory and reports.

### Caching/compression
- Brief public caching and ETags for menu/categories/CMS.
- `private, no-store` for authenticated/sensitive data.
- Long-lived immutable caching for uniquely named uploads.
- Verify GZIP is active.
- Never compress SSE.
- Version Vercel assets safely.

### Images
- Resize new uploads and generate WebP/thumbnails when host supports GD/WebP.
- Graceful fallback when unsupported.
- Use thumbnails in grids and lazy-load non-critical images.
- Provide dry-run conversion for existing uploads.
- Preserve originals until backup and visual verification; retention decision must be explicit.

### Database
- Use EXPLAIN on active orders, notifications, customer orders, low-stock, dashboard and sync queries.
- Add indexes only when query plans and workload justify them.
- Keep existing batch loading of order items.
- Do not duplicate existing React lazy loading.

### Rate limiting
- Account for staff sharing one public IP.
- Use endpoint-specific and authenticated-user limits where appropriate.
- Protect public endpoints without throttling legitimate restaurant staff.
- Do not apply aggressive global limits.

## 13. Monitoring and admin controls

Add an authorised admin monitoring view showing:

**Connectivity**
- Cloud API status.
- Local server status.
- Internet status.
- Current operating mode.
- Last successful sync.
- Local server health.

**Synchronisation**
- Pending upload/download count.
- Synced count.
- Failed event count.
- Conflict count.
- Current progress.
- Retry controls.
- Event-level status and safe error messages.

**Bandwidth**
- Actual DirectAdmin usage (manual entry if no supported integration).
- Application-measured API response bytes.
- Daily/monthly trends.
- Top endpoints by request count/response size.
- Thresholds such as 50%, 70%, 85%, 95%.
- Clearly distinguish actual hosting usage from application estimates.

Restrict this interface to authorised roles. Never expose secrets, tokens or sensitive personal data in logs.

## 14. Testing

Do not accept the implementation based only on unit tests.

### Connectivity scenarios
1. Normal online operation.
2. WAN/internet disconnected while LAN remains active.
3. Cloud API unavailable while internet works.
4. Local server restart while online.
5. Local server restart during outage.
6. Browser refresh while offline.
7. Device closes/reopens with pending events.
8. Internet returns during a transaction.
9. Repeated disconnect/reconnect cycles.

### Multi-device acceptance scenario
With cashier, kitchen and admin on the same LAN:
1. Start online and synchronised.
2. Disconnect internet.
3. Create dine-in order at cashier.
4. Confirm kitchen receives it locally.
5. Update kitchen status.
6. Confirm cashier sees the update.
7. Record cash payment and print receipt.
8. Create another order.
9. Restore internet.
10. Confirm every event synchronises exactly once.
11. Confirm local/cloud records reconcile.

### Critical payment/inventory tests
- Offline cash payment and later sync.
- Interrupted Paystack attempt.
- Webhook arrives while local operations are pending.
- Duplicate event delivery.
- Cloud acknowledgement lost after commit.
- Inventory movement retry.
- Concurrent low-stock sales.
- Cloud stock update during outage.
- Conflicting order status.
- Menu price changes during outage.

### Regression
Verify admin, cashier, kitchen, customer ordering, QR ordering, table number, Paystack, receipt print/reprint, packaging fees, inventory, permissions, notifications, reports and event hall inquiries.

Before each deployment batch:
- `npm run lint`
- `npm run build`
- `php -l` on every changed PHP file
- Existing API test suite
- Sync protocol and idempotency tests
- LAN integration tests
- Security tests

Do not claim offline resilience until the multi-device outage/recovery test passes.

## 15. Deployment phases

**Stage A: Production recovery and baseline**
- Fix API routing.
- Verify TLS/CORS/API health.
- Review raw access logs for unexplained traffic spikes.
- Capture bandwidth and performance baseline.

**Stage B: Cloud bandwidth improvements**
- Shared SSE.
- Remove redundant REST calls.
- Central polling.
- Lean responses.
- Caching/compression.
- Image optimisation.
- Query/index improvements.
- Rate-limit corrections.

**Stage C: Local server foundation**
- Provision and secure server.
- Deploy local API/database.
- Establish LAN routing and health checks.
- Ensure local frontend availability.
- Configure backups.

**Stage D: Sync foundation**
- UUID/event schema.
- Transactional outbox and inbox.
- Cloud sync APIs.
- Local worker.
- Checkpoints/retries.
- Test with non-production data.

**Stage E: Offline workflows**
- Cashier orders.
- Kitchen updates.
- Cash recording.
- Local receipts.
- LAN QR ordering.
- Admin sync monitor.

**Stage F: Pilot and rollout**
- Test outage/recovery.
- Pilot during a low-risk period.
- Reconcile local/cloud records.
- Train staff.
- Expand only after acceptance criteria pass.

Back up database and files before migrations/deployment. Keep previous releases and tested rollback instructions. Never delete production records or uploads during optimisation.

## 16. Required documentation and deliverables

Create `docs/offline-resilience/` containing:
1. `architecture.md`
2. `network-and-server-setup.md`
3. `data-ownership-matrix.md`
4. `sync-protocol.md`
5. `conflict-resolution.md`
6. `offline-workflows.md`
7. `payment-safety.md`
8. `security-model.md`
9. `test-plan.md`
10. `deployment.md`
11. `rollback.md`
12. `operations-runbook.md`
13. `performance-before-after.md`
14. `risks-and-limitations.md`

Deliver code, migrations, local server setup, sync worker, API changes, frontend connectivity manager, offline status UI, admin sync monitor, tests and staff instructions.

## 17. Acceptance criteria

The work is complete only when:
- Cloud remains the normal production platform.
- Staff devices can reach local server over LAN without internet.
- Frontend can open/resume during outage.
- Cashier can create supported offline orders.
- Kitchen receives and updates orders locally.
- Cashier receives kitchen updates locally.
- Local receipts print.
- Cash is recorded with pending-sync state.
- Paystack is never falsely marked successful offline.
- LAN QR ordering works where configured.
- Events survive browser refresh and local server restart.
- Reconnection triggers safe automatic sync.
- Repeated delivery never duplicates orders, payments or stock movements.
- Conflicts are visible and recoverable.
- Local/cloud records reconcile.
- Existing business rules and permissions remain intact.
- Bandwidth improvements are measured.
- Production API is healthy.
- Rollback/recovery procedures are tested.

## 18. Engineering rules

1. Do not rebuild the application.
2. Do not replace React, PHP or MySQL.
3. Do not permanently move production to local hosting.
4. Do not expose MySQL directly to browsers.
5. Do not use blind database replication as the sync mechanism.
6. Do not use last-write-wins for financial/inventory records.
7. Do not retry non-idempotent operations without idempotency.
8. Do not claim external payment success without server verification.
9. Do not silently discard failed events.
10. Do not expose staff/admin routes to guest Wi-Fi.
11. Do not weaken existing security controls.
12. Do not deploy the new sync protocol without staged tests.
13. Do not fabricate performance or bandwidth measurements.
14. Do not delete historical records or uploads.
15. Keep changes auditable and reversible.

## Final engineering instruction

Begin with a read-only review of the repository, the supplied investigation report and the current production deployment. Produce an implementation design and identify schema, API, frontend and infrastructure changes before modifying production code.

Prioritise the API routing blocker and evidence-based bandwidth fixes. Then build the local LAN resilience foundation and synchronisation protocol in independently testable stages.

**The cloud remains the normal production platform. The local server provides continuity, not a competing source of truth. Data integrity, financial correctness, inventory accuracy and operational continuity take priority over implementation speed.**
