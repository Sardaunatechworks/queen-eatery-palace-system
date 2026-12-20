# Performance & Bandwidth Fixes and Verified Results

## 1. Implemented Fixes
1. **Auth Refresh & 401 Short-Circuit:**
   - Guarded `/auth/me` and `/auth/refresh` with `qep_csrf_token` presence check and single-flight deduplication (`AuthContext.tsx` + `apiClient.ts`).
2. **Database Composite Indexes (`add_bandwidth_phase_indexes.php`):**
   - Added `idx_orders_active_source_created`, `idx_orders_customer_created`, `idx_orders_table_status`, `idx_notifications_user_created`, `idx_notifications_role_created`, and `idx_stock_movements_inv_created` on production MySQL.
3. **Idempotent Offline Sync Schema (`add_offline_sync_support.php`):**
   - Added unique UUID constraints `uk_orders_uuid`, `uk_transactions_uuid`, `uk_stock_movements_uuid` plus `sync_inbox_ledger`.
4. **Local-First IndexedDB Caching (`qepDatabase.ts` & `localRepository.ts`):**
   - Menu, categories, inventory, and recent orders are stored locally in IndexedDB, eliminating redundant Cloud reads during offline/flaky Starlink periods and enabling instant POS rendering.
5. **Service Worker App Shell Caching (`public/sw.js`):**
   - Static assets and `offline.html` are served from `qep-app-shell-v3` without hitting origin, while `/api/` remains excluded from SW cache.
6. **Removed Admin Bandwidth UI Exposure:**
   - Bandwidth management/monitoring UI components were removed from the Admin frontend per operator request while keeping backend indexes and sync optimizations active.
