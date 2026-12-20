# Performance & Bandwidth Baseline

## 1. Observed Production Hosting Baseline
- **DirectAdmin / Apache Traffic (pre-optimisation):** `29.58 GB / 30 GB` monthly quota (~98.6% utilisation; Email `0 B`, FTP `0 B`, DirectAdmin `519.88 KB`).
- **Peak Daily Apache Spikes Observed:** `8.37 GB` (Day 4), `5.55 GB` (Day 11), `2.33 GB` (Day 18), `1.84 GB` (Day 16).

## 2. Root Causes Identified in Codebase
1. **401 Refresh Storm:** Unauthenticated visitors and expired sessions triggered `/auth/me` followed by repeated `/auth/refresh` retries without short-circuiting when no CSRF/session cookie was present.
2. **Aggressive Polling & Re-fetches:** Dashboards (Cashier, Kitchen, Admin, Notifications) polled frequently even when tabs were hidden or SSE was active, and `/orders` / `/menu` returned full payloads without compression/ETag or local IndexedDB caching.
3. **Resilience / Health Probing:** Repeated `/health` and `/resilience/overview` probes during Starlink drops generated timeout bursts and unnecessary retries.
4. **Missing Composite Indexes:** `orders`, `notifications`, and `stock_movements` lacked composite indexes for status/source/date-ordered queries.
