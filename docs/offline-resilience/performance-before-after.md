# Performance & Bandwidth Baseline vs. Post-Optimisation Tracking

## 1. Pre-Implementation Baseline (Observed from DirectAdmin Go54 — Nov 2026)

| Metric | Observed Baseline | Source / Notes |
|---|---|---|
| Monthly Hosting Bandwidth | **29.58 GB / 30 GB** (triggered account suspension) | DirectAdmin Bandwidth Breakdown screenshot |
| Two-Day Anomaly Spikes | **Day 4: 8.37 GB**, **Day 11: 5.55 GB** (13.92 GB total) | DirectAdmin daily breakdown (raw Apache access logs unavailable while suspended) |
| Steady Active-Day Baseline | **1.02 GB – 2.33 GB / day** | DirectAdmin Days 14–27 |
| Duplicate `/sse/orders` Streams | **2 per staff tab** + `onerror` REST fallback double-polling | Verified in codebase audit |
| Kitchen SSE Behaviour | **3 extra REST calls every 5–8s** (`orders` + 200-item `menu` + `categories`) | Verified in `KitchenScreen.tsx` |
| Cashier SSE Behaviour | **Full menu re-downloaded on every order SSE event** | Verified in `CashierTerminal.tsx` |
| Profile Stream Reconnects | **Every 5s** + separate 15s/60s `/auth/me` poll | Verified in `SSEController.php` & `AuthContext.tsx` |
| Public Catalog Rate Limiting | **Unlimited (exempted)** with zero `ETag` / `Cache-Control` | Verified in `RateLimiter.php` |

## 2. Implemented Optimisations & Target Post-Deploy Validation

| Area | Implemented Change | Post-Deploy Verification Method |
|---|---|---|
| SSE Deduplication & Heartbeats | Single `OrdersStreamProvider` + `Last-Event-ID` `sha1` ~50B heartbeat when idle; `/sse/notifications` → 30s, `/sse/profile` → 60s | Inspect DevTools Network & `/admin/system-health` `sse_realtime` bytes |
| Redundant REST Elimination | Removed `fetchMenu()` on order SSE in Cashier and removed 3× REST refetch on SSE in Kitchen | Confirm 0 `/menu` calls during idle POS/Kitchen sessions |
| Public Caching & `304` | `ETag` + `Cache-Control: public, max-age=60..120` on `/menu`, `/categories`, `/cms` + 30-day immutable `/uploads` | Verify `HTTP 304` (0B body) on repeat `GET /api/v2/cms` |
| Image Pipeline | GD resize (`<=1200px`) + WebP (`q=82`) + `400px` thumbnails + lazy-loaded below-fold images | Run `optimise_existing_uploads.php` & verify WebP uploads |
| Scraper & Shared-IP Rate Limiting | 120 req/min/IP on public catalog; 600 req/min **per user ID** for staff behind Starlink IP | Verify HTTP `429` + `Retry-After` under burst test |
| Monthly Bandwidth Target | **< 25–30 GB/month** steady operation (50%+ headroom on **60 GB** plan) | Track weekly in DirectAdmin + `/admin/system-health` |
