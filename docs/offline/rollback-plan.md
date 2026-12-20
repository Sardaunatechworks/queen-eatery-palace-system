# Rollback Plan (Offline-First & Sync Release)

## 1. Pre-Deployment Backup Gate
- Before deploying backend changes to `api.queenspalaceeatery.com`, verify a fresh off-server backup of the MySQL database and `public_html` directory exists on DirectAdmin / WhoGoHost.
- Before clearing or upgrading the Windows 11 browser, run **Export Local Backup** in **Admin -> System Health & Sync**.

## 2. Frontend Rollback (Vercel)
1. In the Vercel dashboard for `queenspalaceeatery.com`, select the previous known-good deployment and click **Promote to Production** (takes ~15–30 seconds).
2. `public/sw.js` will detect the reverted build on next navigation and display the update banner; clicking **Reload** activates the previous bundle.
3. Unsynced orders in IndexedDB remain preserved in `qep_local_v1.outbox` and can still be exported via JSON if needed.

## 3. Backend Rollback (DirectAdmin `api.queenspalaceeatery.com`)
1. Restore the previous `api.queenspalaceeatery.com` archive from backup or `git revert` the sync commit and re-upload `api/v2`.
2. Database migrations (`add_bandwidth_phase_indexes.php`, `add_offline_sync_support.php`) are additive (`CREATE INDEX` / `UNIQUE INDEX` / `CREATE TABLE IF NOT EXISTS`) and remain backward-compatible with previous PHP releases.
