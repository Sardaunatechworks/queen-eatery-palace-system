# Security Model

## 1. Authentication & Offline Staff Sessions
- Uses Secure `HttpOnly` JWT cookies + double-submit CSRF (`X-CSRF-Token` / `X-Requested-With`). `CookieHelper` scopes cookies to `.queenspalaceeatery.com` on Cloud and host-only (`''`) on the Local LAN Server.
- Local server authenticates staff against synced bcrypt `password_hash` (`cost = 12`) and `status = 'active'` — plaintext passwords are never stored.
- Suspended or restricted staff accounts propagate via `/sync/pull` and immediately fail `AuthMiddleware::check()`.

## 2. Sync Transport Security
- Local Worker ↔ Cloud `/api/v2/sync/*` endpoints require mutual HMAC-SHA256 headers (`X-QEP-Node-Id`, `X-QEP-Timestamp`, `X-QEP-Signature`) over TLS, binding node ID, timestamp (`±300s` replay window), HTTP method, URI path, and SHA-256 body digest.

## 3. Network & RBAC Isolation
- MySQL binds to `127.0.0.1` only.
- Guest Wi-Fi subnet (`192.168.20.0/24`) is blocked at Caddy reverse-proxy level from all routes except `/q/*`, static assets, and `/api/v2/qr/*`.
- Resilience & Bandwidth telemetry endpoints (`/api/v2/admin/resilience/*`, `/api/v2/admin/bandwidth/*`, `/api/v2/admin/sync/*`) enforce `RoleMiddleware::requireRole(ROLE_SUPER_ADMIN, ROLE_ADMIN)` and redact all tokens, query strings, and PII.
