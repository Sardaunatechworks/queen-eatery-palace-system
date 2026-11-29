# Rollback & Emergency Recovery Procedure

## 1. Frontend Rollback (Vercel)
- In the Vercel Dashboard → **Deployments**, click **Instant Rollback** on the previous verified deployment.
- If a client cached `sw.js`, increment `CACHE_NAME` or deploy a pass-through `sw.js` that calls `self.registration.unregister()`.

## 2. Cloud API Rollback (DirectAdmin)
- All database changes (`add_bandwidth_phase_indexes.php` and `add_offline_sync_support.php`) are **strictly additive** (nullable UUID columns, widened `order_number VARCHAR(32)`, new `sync_*` and `request_metrics_daily` tables) — previous PHP releases remain schema-compatible without dropping columns.
- Restore the pre-deploy `api_backup_YYYYMMDD.zip` archive in DirectAdmin File Manager if an emergency code rollback is required.
- **Never** drop `orders`, `transactions`, `stock_movements`, or `sync_outbox` rows that contain unsynced financial or operational activity.

## 3. Local LAN Emergency Bypass
- If the Local LAN Server experiences hardware failure while Starlink internet is working, click the **Connectivity Pill → Clear Local LAN Server URL** (or open `https://www.queenspalaceeatery.com` directly) — all terminals operate directly against Cloud with zero interruption.
