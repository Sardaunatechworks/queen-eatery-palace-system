<?php
/**
 * Migration: Add Online-First / Offline-Resilient Sync & Outbox Schema
 *
 * Safely widens `orders.order_number` to VARCHAR(32) for `QEPL-YYYYMMDD-NNNN` local
 * references, adds UUID & origin metadata columns, and creates `sync_outbox`,
 * `sync_inbox_ledger`, `sync_checkpoints`, `sync_conflicts`, and `local_node_heartbeats`.
 */

declare(strict_types=1);

define('QEP_APP', true);
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/SyncService.php';

$pdo = \App\Config\Database::getConnection();

echo "=== Running Offline-Resilient Sync Schema Migration ===\n";

\App\Services\SyncService::ensureSyncSchema($pdo);

// Widen orders.order_number to VARCHAR(32) to accommodate QEPL-YYYYMMDD-NNNN safely
$pdo->exec("ALTER TABLE `orders` MODIFY COLUMN `order_number` VARCHAR(32) NOT NULL");

// Ensure unique indexes on UUIDs where missing
$uniqueIndexes = [
    ['orders', 'uk_orders_uuid', '`order_uuid`'],
    ['transactions', 'uk_transactions_uuid', '`transaction_uuid`'],
    ['stock_movements', 'uk_stock_movements_uuid', '`movement_uuid`'],
];

foreach ($uniqueIndexes as [$table, $idxName, $colSql]) {
    $stmt = $pdo->query("SHOW INDEX FROM `{$table}` WHERE Key_name = " . $pdo->quote($idxName));
    if (!$stmt || $stmt->rowCount() === 0) {
        $pdo->exec("ALTER TABLE `{$table}` ADD UNIQUE INDEX `{$idxName}` ({$colSql})");
        echo "  [ADDED] Unique index `{$idxName}` on `{$table}`.\n";
    } else {
        echo "  [OK] Unique index `{$idxName}` already exists on `{$table}`.\n";
    }
}

echo "=== Offline-Resilient Sync Schema Migration Complete ===\n";
