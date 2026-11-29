<?php
/**
 * Migration: Add Bandwidth & Hot-Query Composite Indexes + Request Metrics Schema
 *
 * Idempotently adds composite indexes aligned with high-frequency queries:
 * - Active orders (kitchen/cashier SSE & dashboard)
 * - Customer order history
 * - Table dine-in order lookup
 * - Notifications feed by user_id and role_target
 * - Stock movements history
 * - Aggregated bandwidth monitoring tables (`request_metrics_daily`, `bandwidth_settings`)
 */

declare(strict_types=1);

define('QEP_APP', true);
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/RequestMetricsService.php';

$pdo = \App\Config\Database::getConnection();

function ensureIndex(PDO $pdo, string $table, string $indexName, string $columnsSql): void
{
    $tableCheck = $pdo->prepare("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t
    ");
    $tableCheck->execute(['t' => $table]);
    if ((int) $tableCheck->fetchColumn() === 0) {
        echo "  [SKIP] Table `{$table}` does not exist.\n";
        return;
    }

    $stmt = $pdo->query("SHOW INDEX FROM `{$table}` WHERE Key_name = " . $pdo->quote($indexName));
    if ($stmt && $stmt->rowCount() > 0) {
        echo "  [OK] Index `{$indexName}` on `{$table}` already exists.\n";
        return;
    }

    $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$columnsSql})");
    echo "  [ADDED] Index `{$indexName}` on `{$table}` ({$columnsSql}).\n";
}

echo "=== Running Bandwidth & Query Performance Index Migration ===\n";

ensureIndex($pdo, 'orders', 'idx_orders_active_source_created', '`order_status`, `source`, `created_at`');
ensureIndex($pdo, 'orders', 'idx_orders_customer_created', '`customer_id`, `created_at`');
ensureIndex($pdo, 'orders', 'idx_orders_table_status', '`table_id`, `order_status`');
ensureIndex($pdo, 'notifications', 'idx_notifications_user_created', '`user_id`, `created_at`');
ensureIndex($pdo, 'notifications', 'idx_notifications_role_created', '`role_target`, `created_at`');
ensureIndex($pdo, 'stock_movements', 'idx_stock_movements_inv_created', '`inventory_id`, `created_at`');

\App\Services\RequestMetricsService::ensureSchema($pdo);
echo "  [OK] Request metrics & bandwidth settings tables verified.\n";
echo "=== Migration Completed Successfully ===\n";
