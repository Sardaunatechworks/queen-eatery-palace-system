#!/usr/bin/env bash
# Daily Automated Local MySQL + Outbox Backup Script (retain 14 days)
set -euo pipefail

BACKUP_DIR="/var/backups/queens-palace"
TIMESTAMP="$(date -u +%Y%m%d_%H%M%SZ)"
DB_NAME="${LOCAL_DB_NAME:-qep_local}"
DB_USER="${LOCAL_DB_USER:-qep_local_user}"

mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_DIR}"

mysqldump --single-transaction --routines --triggers -h 127.0.0.1 -u "${DB_USER}" -p"${LOCAL_DB_PASSWORD}" "${DB_NAME}" \
  | gzip -9 > "${BACKUP_DIR}/qep_local_${TIMESTAMP}.sql.gz"

# Prune backups older than 14 days
find "${BACKUP_DIR}" -name "qep_local_*.sql.gz" -type f -mtime +14 -delete

echo "[backup-local] Saved ${BACKUP_DIR}/qep_local_${TIMESTAMP}.sql.gz"
