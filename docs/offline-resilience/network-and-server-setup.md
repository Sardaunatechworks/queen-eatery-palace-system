# Local Network, Starlink Integration & Server Setup

## 1. Starlink + Restaurant LAN Requirements
Standard Starlink Wi-Fi routers use DHCP NAT without VLAN isolation. When installing the local continuity server:
1. Connect a **Starlink Ethernet Adapter** from the Starlink router to the WAN port of a managed gigabit router/access-point controller (e.g., MikroTik hEX + UniFi/TP-Link Omada AP).
2. Configure two wireless SSIDs / VLANs:
   - **Staff & POS LAN (`192.168.10.0/24`):** Cashier POS, Kitchen Display, Admin laptops, Receipt Printers, and the Local Server at static IP **`192.168.10.10`** (`pos.queenspalace.lan`).
   - **Guest Wi-Fi (`192.168.20.0/24`):** Client isolation enabled; firewall permits `TCP 80/443` to `192.168.10.10` **only**, where `ops/local-server/Caddyfile` restricts Guest subnet traffic strictly to `/q/*` and `/api/v2/qr/*`.

## 2. Recommended Server Hardware & UPS
- Mini-PC / Entry Server: Intel Core i5 / Ryzen 5, 16 GB RAM, 512 GB NVMe SSD, Gigabit Ethernet.
- **UPS:** 1000VA+ line-interactive UPS connected via USB (`apcupsd`) for graceful MySQL shutdown during extended power cuts (`innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`).

## 3. Turnkey Provisioning Steps
```bash
sudo ./ops/local-server/install-ubuntu.sh
cp ops/local-server/.env.local.example ops/local-server/.env
# Populate LOCAL_DB_PASSWORD, JWT_SECRET, and SYNC_SHARED_SECRET (matching Cloud api/.env)
docker compose -f ops/local-server/docker-compose.yml up -d
```
- MySQL listens strictly on `127.0.0.1:3306` (never exposed to LAN clients).
- Daily backups run via `ops/local-server/backup-local.sh` (`/var/backups/queens-palace`, 14-day retention).
