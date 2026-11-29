# Multi-Device Outage, Sync & Regression Test Plan

## 1. Automated Pre-Deploy Checks
```bash
find api/v2 -name "*.php" -exec php -l {} +
php api/v2/tests/test_sync_and_metrics.php
npm run lint
npm run build
```

## 2. Connectivity & Fault-Injection Scenarios
1. **Normal Online:** Verify `ConnectivityStatusPill` displays *Online & Synchronised* (`CLOUD`), SSE heartbeats emit ~50B when idle, and `GET /api/v2/cms` returns `ETag` + `304 Not Modified` on repeat fetch.
2. **Starlink WAN Disconnected (LAN Active):** Unplug Starlink Ethernet from managed router; verify Cashier, Kitchen, and Admin switch to `LOCAL` within one health probe cycle (`<= 25s` or immediate on failed fetch).
3. **Browser Refresh While Offline:** Reload POS tab while WAN is unplugged; verify `public/sw.js` (or `https://pos.queenspalace.lan`) renders the SPA shell cleanly.
4. **Local Server Restart During Outage:** Restart `qep_lan_mysql` & `qep_lan_php`; verify `sync_outbox` retains all pending events (`innodb_flush_log_at_trx_commit=1`).
5. **Lost ACK / Duplicate Push:** Re-send an already-processed `sync_outbox` batch to `POST /api/v2/sync/push`; verify `sync_inbox_ledger` returns `already_acked` with zero duplicate orders, transactions, or stock deductions.

## 3. Mandatory 3-Device LAN Acceptance Drill (Cashier + Kitchen + Admin)
1. Start all 3 devices online and synchronised.
2. Disconnect Starlink WAN.
3. Cashier creates a dine-in order (`QEPL-YYYYMMDD-0001`).
4. Confirm Kitchen receives the order over LAN and plays the kitchen chime.
5. Kitchen marks order `preparing` → `ready`; confirm Cashier sees status updates locally.
6. Cashier records Cash payment and prints thermal receipt.
7. Cashier creates a second takeaway order (`QEPL-YYYYMMDD-0002`).
8. Reconnect Starlink WAN; confirm `sync_worker.php` pushes all events exact-once and Cloud + Local totals & stock reconcile cleanly.
