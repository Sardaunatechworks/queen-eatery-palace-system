# Daily Operations & Troubleshooting Runbook

## 1. What Staff Connectivity Badges Mean
- **Online & Synchronised (Green):** Normal Cloud operation over Starlink.
- **Internet Offline • Local LAN Operation (Amber):** Starlink/Cloud is down; Cashier and Kitchen are operating together over restaurant Wi-Fi on the Local Server (`QEPL-` order numbers). Cash orders and receipts work normally; Paystack online payments are paused.
- **Synchronising… (Blue):** Starlink returned; Local Worker is uploading offline orders to Cloud.
- **Sync Conflict • Admin Review Needed (Red):** One or more offline items collided with an online order (e.g., negative stock collision). Open **Admin → System & Bandwidth** to review and mark reconciled.

## 2. Checking Local Server & Sync Worker Health
```bash
docker ps                                          # Verify caddy, php-api, mysql, sync-worker are Up
docker logs --tail 50 qep_lan_sync_worker          # Inspect live sync worker logs
df -h                                              # Verify SSD free space (>20% free)
ls -lh /var/backups/queens-palace                  # Verify nightly gzipped SQL backups
```

## 3. Investigating Unusual Bandwidth Usage
1. Open **Admin → System & Bandwidth** (`/admin/system-health`) to inspect **Top 20 API Endpoints by Transferred Bytes** and **Traffic by Module**.
2. Compare **App-Measured PHP API Traffic** against **DirectAdmin Reported Usage**:
   - High App-Measured API bytes → check top endpoints table for unexpected polling/abuse.
   - Low App-Measured API bytes + High DirectAdmin Apache bytes → traffic is static `/uploads/` media or bot hits; inspect DirectAdmin Apache access logs (`awk` commands in `performance-before-after.md`).
