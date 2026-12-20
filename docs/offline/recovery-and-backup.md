# Recovery, Local Backup & Storage Quota Management

## 1. Persistent Storage & Quota Monitoring
- On login, `requestPersistentStorage()` calls `navigator.storage.persist()` so Windows/Chrome treats IndexedDB as persistent rather than best-effort eviction.
- **Admin -> System Health & Sync** displays live `getStorageQuotaStatus()` usage (`usageBytes`, `quotaBytes`, `percentUsed`, `persisted`).

## 2. Local JSON Backup & Restore
- **Export (`exportLocalBackup`):** Downloads a JSON snapshot (`qep-local-backup-YYYY-MM-DD.json`) containing `categories`, `menuItems`, `inventoryItems`, `stockMovements`, `orders`, `payments`, `outbox`, `conflicts`, and `settings`. Auth snapshots (`staffSessions`) and secrets are **excluded**.
- **Restore (`importLocalBackup`):** Validates schema version (`schemaVersion === 1`) and imports records atomically into IndexedDB via `bulkPut`, preserving any unsynced outbox events for subsequent Cloud sync.

## 3. Operational Recovery Scenarios
- **Accidental Browser Close Offline:** Reopen Chrome/Edge -> PWA loads from Service Worker -> `orders` and `outbox` remain intact in IndexedDB -> `syncEngine` resumes when internet returns.
- **Failed Outbox Events:** Admin opens **System Health & Sync**, inspects pending/failed counts, and clicks **Sync Now** once Cloud connectivity is restored.
- **WhoGoHost / DirectAdmin Server Recovery:** Maintain off-server MySQL dumps and `api.queenspalaceeatery.com` backups before deploying schema or PHP updates.
