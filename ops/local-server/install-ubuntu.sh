#!/usr/bin/env bash
# Turnkey Provisioning Script for Queen's Palace Local LAN Continuity Server
# Target OS: Ubuntu Server 22.04 / 24.04 LTS (Behind Starlink Ethernet Adapter + Managed Router)
set -euo pipefail

echo "=== Queen's Palace Local LAN Server Installer ==="

if [[ $EUID -ne 0 ]]; then
  echo "Please run as root (sudo ./install-ubuntu.sh)"
  exit 1
fi

apt-get update
apt-get install -y ufw curl git ca-certificates docker.io docker-compose-v2 avahi-daemon apcupsd

# 1. Hostname & mDNS (`pos.queenspalace.local`)
hostnamectl set-hostname pos-queenspalace
systemctl enable --now avahi-daemon

# 2. Firewall Hardening (UFW): Allow HTTP/HTTPS on LAN only; NEVER expose MySQL (3306)
ufw default deny incoming
ufw default allow outgoing
ufw allow from 192.168.0.0/16 to any port 22 proto tcp comment 'LAN SSH Admin'
ufw allow from 192.168.0.0/16 to any port 80 proto tcp comment 'LAN HTTP'
ufw allow from 192.168.0.0/16 to any port 443 proto tcp comment 'LAN HTTPS'
ufw deny 3306 comment 'Block external MySQL access'
ufw --force enable

# 3. Enable Docker on boot
systemctl enable --now docker

echo ""
echo "=== Base OS & Firewall Configured ==="
echo "Next steps:"
echo "  1. Copy ops/local-server/.env.local.example -> ops/local-server/.env and set SYNC_SHARED_SECRET & DB passwords."
echo "  2. Run: docker compose -f ops/local-server/docker-compose.yml up -d"
echo "  3. Add cron job for daily backup: 0 3 * * * /var/www/queens-palace/ops/local-server/backup-local.sh"
