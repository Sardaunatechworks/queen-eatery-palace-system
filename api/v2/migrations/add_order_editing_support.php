<?php
/**
 * Migration: Add Order Editing Support Columns and Permissions
 *
 * 1. Adds `is_edited`, `edited_by`, `edited_at`, `edit_reason`, `original_total` to `orders`.
 * 2. Adds `orders.edit` to `permissions` and grants to `super_admin` and `admin`.
 */

declare(strict_types=1);

define('QEP_APP', true);
require_once __DIR__ . '/../config/Database.php';

$pdo = \App\Config\Database::getConnection();

function columnExists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM INFORMATION_SCHEMA.COLUMNS 
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :col
    ");
    $stmt->execute(['table' => $table, 'col' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

echo "--- Starting Migration: Order Editing Support ---\n";

if (!columnExists($pdo, 'orders', 'customer_phone')) {
    $pdo->exec("ALTER TABLE orders ADD COLUMN customer_phone VARCHAR(50) NULL DEFAULT NULL AFTER customer_name");
    echo "Added customer_phone column to orders table.\n";
} else {
    echo "customer_phone column already exists.\n";
}

if (!columnExists($pdo, 'orders', 'is_edited')) {
    $pdo->exec("ALTER TABLE orders ADD COLUMN is_edited TINYINT(1) NOT NULL DEFAULT 0 AFTER order_status");
    echo "Added is_edited column to orders table.\n";
} else {
    echo "is_edited column already exists.\n";
}

if (!columnExists($pdo, 'orders', 'edited_by')) {
    $pdo->exec("ALTER TABLE orders ADD COLUMN edited_by INT UNSIGNED NULL DEFAULT NULL AFTER is_edited");
    echo "Added edited_by column to orders table.\n";
} else {
    echo "edited_by column already exists.\n";
}

if (!columnExists($pdo, 'orders', 'edited_at')) {
    $pdo->exec("ALTER TABLE orders ADD COLUMN edited_at DATETIME NULL DEFAULT NULL AFTER edited_by");
    echo "Added edited_at column to orders table.\n";
} else {
    echo "edited_at column already exists.\n";
}

if (!columnExists($pdo, 'orders', 'edit_reason')) {
    $pdo->exec("ALTER TABLE orders ADD COLUMN edit_reason VARCHAR(500) NULL DEFAULT NULL AFTER edited_at");
    echo "Added edit_reason column to orders table.\n";
} else {
    echo "edit_reason column already exists.\n";
}

if (!columnExists($pdo, 'orders', 'original_total')) {
    $pdo->exec("ALTER TABLE orders ADD COLUMN original_total DECIMAL(12, 2) NULL DEFAULT NULL AFTER edit_reason");
    echo "Added original_total column to orders table.\n";
} else {
    echo "original_total column already exists.\n";
}

// Ensure foreign key for edited_by if possible
try {
    $pdo->exec("ALTER TABLE orders ADD CONSTRAINT fk_orders_edited_by FOREIGN KEY (edited_by) REFERENCES users(id) ON DELETE SET NULL");
    echo "Added foreign key fk_orders_edited_by.\n";
} catch (\Throwable $e) {
    // Foreign key might already exist
    echo "Foreign key notice: " . $e->getMessage() . "\n";
}

// Insert permission orders.edit
try {
    $pdo->exec("
        INSERT INTO `permissions` (`name`, `group_name`, `display_name`, `description`)
        VALUES ('orders.edit', 'orders', 'Edit Orders', 'Allow editing of placed orders and line items')
        ON DUPLICATE KEY UPDATE `display_name` = VALUES(`display_name`), `description` = VALUES(`description`)
    ");
    echo "Added orders.edit permission.\n";

    $pdo->exec("
        INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
        SELECT r.id, p.id FROM roles r, permissions p 
        WHERE r.name IN ('super_admin', 'admin') AND p.name = 'orders.edit'
    ");
    echo "Assigned orders.edit permission to super_admin and admin.\n";
} catch (\Throwable $e) {
    echo "Permission insert notice: " . $e->getMessage() . "\n";
}

echo "Migration finished successfully.\n";
