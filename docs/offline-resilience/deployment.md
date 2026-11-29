# Staged Production Deployment Guide

## Stage A: Unsuspend DirectAdmin Hosting & Verify Routing
1. In Go54 / DirectAdmin, complete the plan upgrade to **60 GB** (or unsuspend the account for the current billing cycle) so `api.queenspalaceeatery.com` stops returning the suspension/404 page.
2. Take a full DirectAdmin backup (**MySQL Database Dump** + zip of existing `public_html/api/` and `/uploads`).

## Stage B: Deploy Cloud Bandwidth & Sync-Ready Release
1. Upload the updated `api/` directory (excluding overwriting production `api/uploads/` and `private/config.php`).
2. Add `SYNC_SHARED_SECRET=<64-char-random-hex>` to `api/.env` (or `private/config.php`).
3. Run the two idempotent migrations via SSH or temporary CLI runner:
   ```bash
   php api/v2/migrations/add_bandwidth_phase_indexes.php
   php api/v2/migrations/add_offline_sync_support.php
   ```
4. Commit and push the repository to GitHub (`main`) so Vercel deploys the updated React SPA + `sw.js` + `vercel.json` cache headers.
5. Verify:
   - `curl -i https://api.queenspalaceeatery.com/api/v2/health` returns `200 OK` JSON.
   - `https://www.queenspalaceeatery.com` loads CMS & Menu without CORS errors and returns `304 Not Modified` on repeat public catalog requests.
   - Open **Admin → System & Bandwidth** (`/admin/system-health`) and enter your current DirectAdmin bandwidth figure (`target = 30 GB`, `plan = 60 GB`).

## Stage C–F: Provision Restaurant Local LAN Server (When Hardware Arrives)
1. Connect mini-PC (`192.168.10.10`) behind Starlink Ethernet Adapter + managed router.
2. Run `sudo ./ops/local-server/install-ubuntu.sh` and configure `ops/local-server/.env` with matching `SYNC_SHARED_SECRET` and `JWT_SECRET`.
3. Start stack: `docker compose -f ops/local-server/docker-compose.yml up -d`.
4. Pair staff tablets via the top **Connectivity Pill → Local LAN Server URL** (`https://pos.queenspalace.lan`) or bookmark `https://pos.queenspalace.lan` directly, then execute the 3-Device LAN Acceptance Drill in `test-plan.md` during off-peak hours.
