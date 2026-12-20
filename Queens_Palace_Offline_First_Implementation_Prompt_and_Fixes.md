# Queen's Palace: Offline-First Implementation Prompt & Fix Plan

**Project:** Queen's Palace Eatery & Event Hall\
**Target:** Existing single Windows 11 computer used by cashier and
administrator\
**Frontend:** Existing React 19 + Vite application\
**Backend:** Existing PHP 8.3 MVC API\
**Database:** Existing MySQL 8\
**Frontend hosting:** Vercel (or another active static host)\
**Previous backend hosting:** WhoGoHost, currently suspended\
**Local storage:** IndexedDB via Dexie.js\
**Application:** Installable Progressive Web App (PWA)

------------------------------------------------------------------------

## 1. Confirmed architectural decision

Modernise the existing application into a **local-first, offline-capable
PWA** for the single Windows 11 computer.

**Cloud synchronisation is mandatory.** It is not optional. The
application must continue operating locally during internet/API/hosting
outages and automatically resume synchronisation whenever the configured
cloud API becomes available.

The solution must: - Work locally without WhoGoHost, XAMPP, a local PHP
server, local MySQL, or a dedicated LAN server. - Persist business data
in IndexedDB. - Retain every unsynchronised change through reloads and
restarts. - Synchronise automatically when the cloud API is reachable. -
Prevent duplicate orders, payments and inventory movements. - Preserve
the existing product, workflows, permissions, branding and business
data. - Be implemented as a careful modernisation, not an unapproved
rewrite.

## 2. Confirmed environment and constraints

-   One Windows 11 Home computer is used for cashier and admin.
-   8GB RAM, SSD, Wi-Fi connection to the restaurant router.
-   Existing React/Vite frontend has been deployed separately on Vercel.
-   Existing PHP MVC API and MySQL database were hosted on WhoGoHost.
-   WhoGoHost service is currently suspended.
-   A previous investigation observed `/api/v2/cms` returning an nginx
    404 HTML response rather than the expected API response. Recheck
    this when cloud access is restored.
-   A verified backup of both the production database and PHP
    application has not yet been confirmed.

Do not assume the suspended hosting account or its data is accessible.
Do not create an empty replacement database and treat it as production
data.

## 3. Target architecture

  Layer                 Implementation
  --------------------- -------------------------------------------------
  UI                    Existing React + Vite
  Installability        PWA manifest + service worker
  Offline app shell     Service-worker precaching
  Local database        IndexedDB
  Database wrapper      Dexie.js
  Local data access     Repository/service layer
  Pending changes       Durable IndexedDB transactional outbox
  Sync                  Application-managed synchronisation coordinator
  Cloud API             Existing PHP MVC API, restored or migrated
  Cloud database        Existing MySQL database, recovered and restored
  Frontend deployment   Independent of WhoGoHost

The browser's IndexedDB is the operational local store on this one
computer. The cloud database remains the central synchronisation
destination when reachable.

**Browser limitation:** JavaScript is not guaranteed to run continuously
after the browser is completely closed. Do not promise continuous
background execution. Synchronise while the app is open, on startup, on
reconnection, on visibility/focus, after local writes and periodically
while active. Use Background Sync only as an enhancement where
supported. Correctness must never depend on it.

## 4. Phase 0: inspect, recover and protect

Before implementation:

1.  Inspect repository structure, branches, current commit and working
    tree.
2.  Identify frontend, backend, API routes, authentication,
    schema/migrations, deployment configuration and tests.
3.  Inventory every API call and classify read, create, update and
    delete operations.
4.  Identify state stores, API clients, hooks, repositories and existing
    local storage/PWA code.
5.  Document current authentication, permissions, business rules and
    data relationships.
6.  Identify the minimum data required for cashier/admin operations.
7.  Record baseline build, lint and test results.

### Backup/recovery gate

-   Contact WhoGoHost to establish suspension reason and request
    restoration or backup access.
-   Obtain a full MySQL backup, PHP source and uploaded assets.
-   Verify backup integrity and restore into a non-production
    environment.
-   Check record counts, relationships and key business records.
-   Preserve original copies and document the recovery point.
-   If a verified backup cannot be obtained, stop destructive migration
    work and report the blocker.

Do not overwrite production data or migrate from an unverified/empty
database.

## 5. Independent frontend and PWA

Deploy the React frontend independently of WhoGoHost using the existing
Vercel deployment or another active static host. Configure the API base
URL centrally using environment configuration.

Implement: - valid web app manifest, icons, theme and standalone
display; - service worker and precaching of the production application
shell and essential static assets; - versioned cache management and safe
app updates; - offline fallback route; - local availability of logos and
receipt assets; - clear handling of updates so an active cashier
operation is not interrupted.

Do not indiscriminately cache private/authenticated API responses. Do
not use cache-first for orders, payments, staff data or mutable business
records.

Once installed and cached, test that the PWA opens after internet
disconnection and browser restart without requiring the cloud API for
startup.

## 6. Local database with Dexie.js

Use Dexie.js unless inspection establishes a strong reason to use
another maintained IndexedDB library. Implement explicit versioned
schema migrations. Never silently delete local data during upgrades.

Derive the actual schema from the current application and business
workflows. Likely local entities include: - menu
categories/items/options and prices; - orders and order items; - order
status history; - payments and payment status; - inventory items and
immutable inventory movements; - customers, only where needed; -
tables/service areas, if used by current cashier workflows; - business
settings needed for pricing and receipts; - staff
identity/role/permission snapshot required for offline access; - sync
outbox, checkpoints, conflicts and failed operations; - local audit
events.

Do not invent or remove business entities without inspecting the
existing system.

Data requirements: - UUIDs for locally created entities and
operations. - Preserve existing cloud IDs for known records. -
Consistent timestamps and local timezone rendering. - Use integer minor
units for money where practical, or consistently follow the existing
validated money representation. Never use floating-point arithmetic for
financial totals. - Use IndexedDB transactions for related writes. -
Track sync status separately from business status. - Request persistent
browser storage where supported, but do not assume permission is
granted. - Provide local backup/export and recovery procedures. -
Monitor storage quota and warn about low space. - Never store plaintext
passwords, Paystack secrets or reusable raw credentials in
localStorage/sessionStorage. IndexedDB is not a secure vault.

## 7. Local-first application data layer

Do not scatter `navigator.onLine` checks or direct cloud fetch calls
across React components.

Introduce or adapt: - `db/` for Dexie schema/migrations; -
`repositories/` for local reads/writes; - `services/` for business
operations; - `sync/` for sync coordination; - `connectivity/` for API
reachability; - `api/` for cloud transport.

Required behaviour: 1. UI reads operational data from IndexedDB. 2. User
action writes locally first. 3. Business data and corresponding outbox
event commit atomically in one IndexedDB transaction. 4. UI confirms
success only after local commit succeeds. 5. Sync engine uploads pending
operations when API is reachable. 6. Server acknowledgement marks the
operation synced. 7. Failed uploads remain durable and retry safely. 8.
Cloud data updates local records using explicit merge rules.

`navigator.onLine` is not proof the cloud API is healthy. Implement a
lightweight API health check with timeout, backoff and clear state
distinction between internet connectivity and API availability.

## 8. Mandatory automatic cloud synchronisation

Sync triggers: - after successful local business writes; - application
startup; - network reconnection; - page visibility/focus; - periodic
checks while app is active; - retry schedule after failures.

Prevent overlapping sync loops. Use exponential backoff with jitter and
bounded request rates.

### Transactional outbox

Every local change that must reach the cloud creates an outbox event in
the same IndexedDB transaction as the business write. Each event should
include: - operation UUID/idempotency key; - entity type and entity
UUID; - operation type; - versioned payload or payload reference; -
local sequence; - timestamp; - retry count/next retry time; - status and
last error.

Do not delete an outbox event until the server has durably acknowledged
it.

### Idempotency and ordering

The PHP API must persist processed operation IDs and return the original
outcome for duplicate submissions. Add appropriate unique constraints.

Retries must never create duplicate orders, order items, payments or
inventory effects.

Enforce dependency ordering, for example order creation before status
updates and payment references. Prefer server-side atomic processing of
a complete order aggregate where appropriate.

Maintain durable checkpoints and resume from the last acknowledged
operation.

### Conflict rules

Never use blind last-write-wins for orders, payments, inventory or
financial totals.

Initial ownership rules: - offline-created orders retain UUIDs and
upload once; - externally verified payment status is
server-authoritative; - Paystack must never be marked successful offline
without server verification; - cash may be recorded locally with
explicit offline/unverified sync status; - bank transfers remain pending
until verified; - inventory syncs immutable movements, not absolute
stock overwrites; - menu/prices/settings use the latest verified cloud
version, subject to existing approval rules; - staff permissions use a
last-synchronised snapshot with a defined offline validity period.

Unresolvable conflicts must be visible and recoverable, never silently
discarded.

## 9. Offline authentication and security

Inspect current authentication before designing offline access.

-   Preserve existing server authentication online.
-   Provide a scoped offline unlock for previously authenticated,
    authorised staff.
-   Never store plaintext passwords or reusable raw credentials.
-   Enforce role permissions locally for offline usability, while
    documenting that client-side checks are not a security boundary
    against someone with full access to the Windows profile/browser
    storage.
-   Define an offline permission validity period.
-   Revalidate accounts and permissions when online.
-   Respect suspended/revoked accounts when cloud is reachable.
-   Provide logout, session lock and Windows account protection.
-   Do not allow cashier access to admin-only functions.

## 10. Preserve current cashier/admin workflows

Inspect the actual app and preserve existing UI, pricing rules,
permissions and workflows. At minimum, verify:

**Cashier** - open POS and load cached menu/prices; - create/edit order
and quantities; - calculate totals using existing rules; - save order
locally; - print receipt; - record payment status accurately.

**Admin** - access permitted offline admin functions; - view local
orders/reports; - use last-synchronised menu, inventory and settings; -
record permitted inventory movements; - see pending, synced, failed and
conflicted operations.

Do not introduce unsupported administrative changes merely because the
app is offline.

## 11. Payments and receipts

-   Never mark Paystack successful without server-side verification.
-   Offline Paystack attempts remain pending/unverified.
-   Cash may be recorded locally with a unique offline reference.
-   Bank transfers remain pending until verified.
-   Reconcile by unique reference and idempotency key.
-   Prevent duplicate payment records and financial effects.
-   Print receipts without cloud access; cache required logos/assets.
-   Clearly show pending/unverified payment status.
-   Avoid duplicate printing caused by sync retries.

## 12. Fixes from the previous performance investigation

Recheck each item against the current branch before changing it.

### API routing/CORS

-   Recheck the reported `/api/v2/cms` nginx 404.
-   Verify document root, PHP front controller, rewrite rules, route
    handling and CORS.
-   Ensure health endpoint returns valid JSON and correct status.
-   Do not treat an HTML hosting error as a valid API response.

### SSE and polling

Previous investigation reported: - cashier SSE handler called
`fetchMenu()` on order changes; - cashier fallback polling fetched
orders and menu every 8 seconds; - kitchen SSE ignored payload and
refetched orders, menu and categories; - two order SSE streams per staff
tab; - profile SSE reconnects too frequently alongside duplicate
`/auth/me` polling; - polling was decentralised.

After verifying current code: - share one order stream where SSE is
still needed online; - consume event payloads rather than refetching
entire datasets; - do not reload menu for every order event; - remove
duplicate streams and redundant profile polling; - centralise polling
with visibility awareness and no overlapping requests; - stop
unnecessary cloud polling while offline; - cloud SSE failure must never
block local operations.

### API payloads and database queries

Previous investigation reported `SELECT o.*` in `findActiveOrders()`
with joins, inclusion of served orders and unnecessary customer contact
fields, some `SELECT *`, missing pagination and candidate indexes.

Fix after measurement: - select only required fields; - paginate large
lists; - minimise sensitive fields; - use `EXPLAIN` on actual slow
queries; - add indexes only when query patterns justify them; - preserve
existing batch loading of order items. The prior investigation found
these were already batch-loaded in active/customer order lists; do not
incorrectly reintroduce N+1 queries.

### Caching and compression

-   Add suitable ETag/Last-Modified/cache policies for public reference
    data.
-   Use `private, no-store` for sensitive authenticated responses unless
    a carefully designed private cache is justified.
-   Enable and verify text compression.
-   Use immutable caching for versioned static assets.
-   Ensure service-worker caching does not weaken API security or
    transaction correctness.

### Images

-   Generate correctly sized thumbnails and WebP where supported.
-   Preserve originals until conversion is backed up and verified.
-   Lazy-load below-the-fold images.
-   Cache receipt/logo assets locally.

### Rate limiting

Previous investigation reported file-based per-IP limiting, potentially
affecting staff sharing a public IP. - Review current implementation. -
Use endpoint/user-aware limits where appropriate. - Keep stricter limits
for authentication and sensitive operations. - Return meaningful 429 and
`Retry-After`. - Ensure legitimate sync retries are not blocked.

### Monitoring

-   Show local data health, cloud API availability, last successful sync
    and pending count.
-   Track successful, failed and conflicted operations.
-   Keep logs bounded and free of secrets.
-   Distinguish local operational availability from cloud sync health.

## 13. Cloud recovery or migration

Local operation can continue without WhoGoHost after the PWA is
installed/cached and local data is available. However, **cloud
synchronisation cannot resume until an active cloud API and database
destination exist**.

Therefore: 1. recover WhoGoHost access or obtain verified backups; 2.
restore the PHP API and MySQL database, or migrate them to an active
compatible host; 3. configure the cloud API URL centrally; 4. verify
HTTPS, CORS, authentication, health endpoint and database; 5. verify
idempotent sync endpoints; 6. only then enable queued production sync.

Never point the sync engine at an empty or unverified database.

## 14. Testing plan

Automate tests for Dexie schema/migrations, atomic local writes, outbox
creation, idempotency, retries, ordering, conflicts, persistence,
offline auth expiry, permissions and sync checkpoint recovery.

Manual tests on the actual Windows 11 computer:

**A. Normal online** 1. Open PWA and sign in. 2. Create a representative
order. 3. Verify local commit and cloud acknowledgement. 4. Verify
exactly one cloud order exists.

**B. Internet outage** 1. Ensure app shell and required data are cached.
2. Disconnect Wi-Fi. 3. Reload/reopen installed PWA. 4. Use approved
offline authentication. 5. Create orders and permitted records. 6. Print
a receipt. 7. Verify records remain locally and are queued.

**C. API outage with internet still available** 1. Simulate API failure
in a test environment. 2. Confirm API health detection identifies
failure. 3. Continue local operations. 4. Verify records queue safely.

**D. Recovery** 1. Restore API. 2. Confirm automatic sync starts. 3.
Interrupt sync and restore connection. 4. Verify checkpoint-based
resume. 5. Verify no duplicate orders, payments or inventory movements.

**E. Restart** 1. Create pending offline transactions. 2. Close browser
and restart computer. 3. Reopen PWA. 4. Verify pending records remain
and sync resumes when cloud is reachable.

**F. Data protection** - test storage quota and persistence; - test
local export/backup and restore; - test Dexie schema upgrade with
pending outbox entries; - test interrupted writes; - ensure backups do
not expose credentials/secrets.

## 15. Acceptance criteria

-   [ ] PWA installs on Windows 11.
-   [ ] Cached application shell opens without internet.
-   [ ] Cashier/admin permitted workflows operate offline.
-   [ ] Required reference data is available locally.
-   [ ] Local writes commit before UI reports success.
-   [ ] Outbox events are committed atomically with business data.
-   [ ] Pending operations survive reloads and restarts.
-   [ ] Cloud sync starts automatically whenever API is reachable.
-   [ ] Sync resumes after outages without manual action.
-   [ ] Idempotency prevents duplicate transactions.
-   [ ] Conflicts are explicit and recoverable.
-   [ ] Paystack is never falsely verified offline.
-   [ ] Receipts print without cloud access.
-   [ ] Local backup/export and restore are tested.
-   [ ] Local/cloud/sync status is visible.
-   [ ] Daily cashier/admin operations do not depend on WhoGoHost.
-   [ ] Restored/migrated cloud receives queued changes correctly.

## 16. Required deliverables

Create and maintain: - `docs/offline/architecture.md` -
`docs/offline/data-model.md` - `docs/offline/sync-protocol.md` -
`docs/offline/offline-authentication.md` -
`docs/offline/recovery-and-backup.md` - `docs/offline/testing-plan.md` -
`docs/offline/deployment-windows.md` - `docs/offline/rollback-plan.md` -
`docs/performance/baseline.md` -
`docs/performance/fixes-and-results.md` -
`docs/performance/deployment-notes.md`

Also provide code changes, migrations/API changes where required,
automated tests, deployment configuration, changelog, test evidence and
unresolved risks.

## 17. Execution rules and order

Work in small, reviewable phases. For each phase: 1. inspect the
existing implementation; 2. explain current behaviour and the issue; 3.
propose the smallest safe change; 4. implement; 5. run tests, lint and
production build; 6. review diff for regressions and secrets; 7. update
documentation; 8. report completed work, evidence, risks and next phase.

Recommended order: 1. repository and production audit; 2. backup/data
recovery verification; 3. independent frontend/PWA shell; 4. Dexie
schema and local repository layer; 5. local-first cashier/admin
workflows; 6. durable outbox and sync engine; 7. PHP API idempotency and
sync endpoints; 8. cloud recovery or migration; 9.
outage/recovery/restart/duplicate-prevention tests; 10. staged Windows
deployment with backup and rollback.

Do not invent API endpoints, columns or business rules. Do not remove
existing features without approval. Do not expose secrets. Do not
automatically retry transactional requests without idempotency. Do not
claim Background Sync runs continuously with the browser closed. Do not
mark the project complete based only on a frontend build. If backup, API
contract, hosting access or a required business rule is missing, stop
the affected task and report the blocker.

**Final instruction:** Build a dependable single-computer browser-based
offline-first application. The cashier and administrator must continue
operating locally when internet or hosting is unavailable. Every
eligible local change must be retained and automatically synchronised to
the configured cloud backend as soon as it becomes available. Protect
data integrity above convenience and prove recovery through end-to-end
tests before production rollout.
