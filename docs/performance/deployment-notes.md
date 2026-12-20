# Performance & Offline Deployment Notes

## 1. Frontend (Vercel)
- Push `main` branch to GitHub; Vercel builds via `npm run build` (`vite build`) and deploys `dist/`.
- Verify `public/sw.js` and `public/offline.html` are served at root (`/sw.js`, `/offline.html`).

## 2. Backend (DirectAdmin `api.queenspalaceeatery.com`)
- Build deployment archive using `php create_linux_zip.php` -> uploads `api.queenspalaceeatery.com.zip`.
- Extract into `~/domains/api.queenspalaceeatery.com/public_html` on DirectAdmin.
- Confirm both idempotent migrations have been applied:
  - `php v2/migrations/add_bandwidth_phase_indexes.php`
  - `php v2/migrations/add_offline_sync_support.php`
- Confirm `/api/v2/sync/browser-push` is reachable for authenticated staff roles (`super_admin`, `admin`, `cashier`, `kitchen`) and exempted in `RateLimiter.php`.

## 3. WhoGoHost / DirectAdmin Operational Note
- Confirm an off-server MySQL + `public_html` backup is completed before extracting new PHP builds.
