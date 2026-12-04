<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 Order Repository
 *
 * Encapsulates all data access for orders, order items, tables, and order numbers.
 */

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Database;
use PDO;

class OrderRepository
{
    /**
     * Generate next sequential order number: QEP-YYYYMMDD-XXXX
     * Atomically increments the order_counter.
     */
    public static function getNextOrderNumber(): string
    {
        $db = Database::getConnection();
        $isLocal = class_exists(\App\Services\SyncService::class) && \App\Services\SyncService::isLocalNode();
        $prefix = $isLocal ? 'QEPL-' : 'QEP-';
        $datePrefix = $prefix . date('Ymd') . '-';

        // Increment counter atomically
        $stmt = $db->prepare('
            INSERT INTO order_counter (id, current_count)
            VALUES (1, 1)
            ON DUPLICATE KEY UPDATE current_count = current_count + 1
        ');
        $stmt->execute();

        $countStmt = $db->query('SELECT current_count FROM order_counter WHERE id = 1');
        $count = (int) $countStmt->fetchColumn();

        return $datePrefix . str_pad((string) $count, 4, '0', STR_PAD_LEFT);
    }

    private static bool $schemaChecked = false;

    /**
     * Ensure database schema includes order amendment columns and permissions.
     * Idempotent check that creates columns if not present.
     */
    public static function ensureOrderSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;

        $markerFile = sys_get_temp_dir() . '/qep_order_schema_v2_' . md5((string) getenv('DB_NAME')) . '.ok';
        if (PHP_SAPI !== 'cli' && @file_exists($markerFile)) {
            return;
        }

        try {
            $db = Database::getConnection();
            $colsStmt = $db->query("SHOW COLUMNS FROM orders");
            $existingCols = $colsStmt->fetchAll(PDO::FETCH_COLUMN);

            if (!in_array('customer_phone', $existingCols, true)) {
                try {
                    $db->exec("ALTER TABLE orders ADD COLUMN customer_phone VARCHAR(50) NULL DEFAULT NULL AFTER customer_name");
                } catch (\Throwable $e) {}
            }
            if (!in_array('is_edited', $existingCols, true)) {
                try {
                    $db->exec("ALTER TABLE orders ADD COLUMN is_edited TINYINT(1) NOT NULL DEFAULT 0 AFTER order_status");
                } catch (\Throwable $e) {}
            }
            if (!in_array('edited_by', $existingCols, true)) {
                try {
                    $db->exec("ALTER TABLE orders ADD COLUMN edited_by INT UNSIGNED NULL DEFAULT NULL AFTER is_edited");
                } catch (\Throwable $e) {}
            }
            if (!in_array('edited_at', $existingCols, true)) {
                try {
                    $db->exec("ALTER TABLE orders ADD COLUMN edited_at DATETIME NULL DEFAULT NULL AFTER edited_by");
                } catch (\Throwable $e) {}
            }
            if (!in_array('edit_reason', $existingCols, true)) {
                try {
                    $db->exec("ALTER TABLE orders ADD COLUMN edit_reason VARCHAR(500) NULL DEFAULT NULL AFTER edited_at");
                } catch (\Throwable $e) {}
            }
            if (!in_array('original_total', $existingCols, true)) {
                try {
                    $db->exec("ALTER TABLE orders ADD COLUMN original_total DECIMAL(12, 2) NULL DEFAULT NULL AFTER edit_reason");
                } catch (\Throwable $e) {}
            }

            try {
                $db->exec("
                    INSERT INTO `permissions` (`name`, `group_name`, `display_name`, `description`)
                    VALUES ('orders.edit', 'orders', 'Edit Orders', 'Allow editing of placed orders and line items')
                    ON DUPLICATE KEY UPDATE `display_name` = VALUES(`display_name`), `description` = VALUES(`description`)
                ");
                $db->exec("
                    INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
                    SELECT r.id, p.id FROM roles r, permissions p 
                    WHERE r.name IN ('super_admin', 'admin') AND p.name = 'orders.edit'
                ");
            } catch (\Throwable $pe) {}

            if (PHP_SAPI !== 'cli') {
                @file_put_contents($markerFile, (string) time());
            }
        } catch (\Throwable $e) {
            error_log("OrderRepository ensureOrderSchema: " . $e->getMessage());
        }
    }

    /**
     * Resilient SQL query execution with automatic schema repair and column fallback.
     */
    private static function executeWithSchemaCheck(PDO $db, string $sql, array $bindParams = []): \PDOStatement
    {
        self::ensureOrderSchema();
        try {
            $stmt = $db->prepare($sql);
            foreach ($bindParams as $key => $binding) {
                if (is_array($binding)) {
                    $stmt->bindValue($key, $binding[0], $binding[1]);
                } else {
                    $stmt->bindValue($key, $binding);
                }
            }
            $stmt->execute();
            return $stmt;
        } catch (\PDOException $e) {
            if (str_contains($e->getMessage(), 'edited_by')) {
                // Trigger schema auto-alteration immediately
                self::$schemaChecked = false;
                self::ensureOrderSchema();
                try {
                    $stmt = $db->prepare($sql);
                    foreach ($bindParams as $key => $binding) {
                        if (is_array($binding)) {
                            $stmt->bindValue($key, $binding[0], $binding[1]);
                        } else {
                            $stmt->bindValue($key, $binding);
                        }
                    }
                    $stmt->execute();
                    return $stmt;
                } catch (\PDOException $e2) {
                    // Resilient fallback: remove LEFT JOIN users ed and substitute NULL AS editor_name
                    $fallbackSql = preg_replace('/LEFT\s+JOIN\s+users\s+ed\s+ON\s+o\.edited_by\s*=\s*ed\.id/i', '', $sql);
                    $fallbackSql = str_replace('ed.full_name AS editor_name', 'NULL AS editor_name', $fallbackSql);
                    $stmt = $db->prepare($fallbackSql);
                    foreach ($bindParams as $key => $binding) {
                        if (is_array($binding)) {
                            $stmt->bindValue($key, $binding[0], $binding[1]);
                        } else {
                            $stmt->bindValue($key, $binding);
                        }
                    }
                    $stmt->execute();
                    return $stmt;
                }
            }
            throw $e;
        }
    }

    /**
     * List paginated orders with filters.
     */
    public static function list(int $page, int $perPage, array $filters = []): array
    {
        $db = Database::getConnection();

        $where = ['1=1'];
        $params = [];

        if (!empty($filters['search'])) {
            $where[] = '(o.order_number LIKE :search OR o.customer_name LIKE :search OR o.guest_name LIKE :search OR o.table_number LIKE :search OR u.full_name LIKE :search OR u.phone LIKE :search)';
            $params['search'] = '%' . $filters['search'] . '%';
        }

        if (!empty($filters['order_status'])) {
            $where[] = 'o.order_status = :order_status';
            $params['order_status'] = $filters['order_status'];
        }

        if (!empty($filters['payment_status'])) {
            $where[] = 'o.payment_status = :payment_status';
            $params['payment_status'] = $filters['payment_status'];
        }

        if (!empty($filters['order_type'])) {
            $where[] = 'o.order_type = :order_type';
            $params['order_type'] = $filters['order_type'];
        }

        if (!empty($filters['source'])) {
            $where[] = 'o.source = :source';
            $params['source'] = $filters['source'];
        }

        if (!empty($filters['table_id'])) {
            $where[] = 'o.table_id = :table_id';
            $params['table_id'] = (int) $filters['table_id'];
        }

        if (!empty($filters['customer_id'])) {
            $where[] = 'o.customer_id = :customer_id';
            $params['customer_id'] = (int) $filters['customer_id'];
        }

        if (!empty($filters['date_from'])) {
            $where[] = 'o.created_at >= :date_from';
            $params['date_from'] = $filters['date_from'] . ' 00:00:00';
        }

        if (!empty($filters['date_to'])) {
            $where[] = 'o.created_at <= :date_to';
            $params['date_to'] = $filters['date_to'] . ' 23:59:59';
        }

        $whereClause = implode(' AND ', $where);

        // Count total
        $countStmt = $db->prepare("
            SELECT COUNT(o.id)
            FROM orders o
            LEFT JOIN users u ON o.customer_id = u.id
            LEFT JOIN restaurant_tables rt ON o.table_id = rt.id
            WHERE {$whereClause}
        ");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        // Fetch page
        $offset = ($page - 1) * $perPage;
        $sql = "
            SELECT o.*,
                   u.full_name AS customer_user_name,
                   u.email AS customer_email,
                   u.phone AS customer_user_phone,
                   c.full_name AS cashier_name,
                   rt.name AS table_label,
                   rt.table_number AS rt_table_number,
                   ed.full_name AS editor_name
            FROM orders o
            LEFT JOIN users u ON o.customer_id = u.id
            LEFT JOIN users c ON o.cashier_id = c.id
            LEFT JOIN restaurant_tables rt ON o.table_id = rt.id
            LEFT JOIN users ed ON o.edited_by = ed.id
            WHERE {$whereClause}
            ORDER BY o.created_at DESC
            LIMIT :limit OFFSET :offset
        ";

        $binds = [];
        foreach ($params as $key => $val) {
            $binds[$key] = $val;
        }
        $binds[':limit'] = [$perPage, PDO::PARAM_INT];
        $binds[':offset'] = [$offset, PDO::PARAM_INT];

        $stmt = self::executeWithSchemaCheck($db, $sql, $binds);

        $records = $stmt->fetchAll();
        foreach ($records as &$rec) {
            self::castTypes($rec);
        }

        return [
            'data'  => $records,
            'total' => $total,
        ];
    }

    /**
     * Find active workflow orders for cashier monitor and management.
     * Includes submitted (new QR guest orders), pending, accepted, preparing, ready, and served.
     */
    /**
     * Find active workflow orders for real-time POS / Kitchen tracking.
     * Supports targeted `$view` ('kitchen' vs 'cashier') to trim unnecessary payload bytes.
     */
    public static function findActiveOrders(?string $view = null): array
    {
        $db = Database::getConnection();

        if ($view === 'kitchen') {
            $sql = '
                SELECT o.id, o.order_number, o.source, o.order_type,
                       o.table_id, o.table_number, o.guest_name,
                       o.order_status, o.payment_status, o.notes,
                       o.is_edited, o.edited_at, o.edit_reason,
                       o.created_at, o.updated_at,
                       rt.name AS table_label,
                       rt.table_number AS rt_table_number
                FROM orders o
                LEFT JOIN restaurant_tables rt ON o.table_id = rt.id
                WHERE o.order_status IN ("accepted", "preparing", "ready")
                  AND (
                      o.source = "qr_guest"
                      OR o.source = "cashier"
                      OR (o.source IN ("online_customer", "customer") AND o.payment_status = "paid")
                  )
                ORDER BY o.created_at ASC
            ';
        } else {
            $sql = '
                SELECT o.*,
                       u.full_name AS customer_user_name,
                       u.email AS customer_email,
                       u.phone AS customer_user_phone,
                       c.full_name AS cashier_name,
                       rt.name AS table_label,
                       rt.table_number AS rt_table_number,
                       ed.full_name AS editor_name
                FROM orders o
                LEFT JOIN users u ON o.customer_id = u.id
                LEFT JOIN users c ON o.cashier_id = c.id
                LEFT JOIN restaurant_tables rt ON o.table_id = rt.id
                LEFT JOIN users ed ON o.edited_by = ed.id
                WHERE o.order_status IN ("submitted", "pending", "accepted", "preparing", "ready", "served")
                  AND (
                      o.source = "qr_guest"
                      OR o.source = "cashier"
                      OR (o.source IN ("online_customer", "customer") AND o.payment_status = "paid")
                  )
                ORDER BY o.created_at ASC
            ';
        }

        $stmt = self::executeWithSchemaCheck($db, $sql);
        $records = $stmt->fetchAll();

        foreach ($records as &$rec) {
            self::castTypes($rec);
        }

        return $records;
    }

    /**
     * Find active kitchen tickets.
     * Crucial: Kitchen ONLY receives accepted and preparing orders.
     * Unaccepted "submitted" QR orders never appear here until cashier accepts them.
     */
    public static function findKitchenOrders(): array
    {
        $db = Database::getConnection();
        $sql = '
            SELECT o.*,
                   u.full_name AS customer_user_name,
                   u.email AS customer_email,
                   u.phone AS customer_user_phone,
                   c.full_name AS cashier_name,
                   rt.name AS table_label,
                   rt.table_number AS rt_table_number,
                   ed.full_name AS editor_name
            FROM orders o
            LEFT JOIN users u ON o.customer_id = u.id
            LEFT JOIN users c ON o.cashier_id = c.id
            LEFT JOIN restaurant_tables rt ON o.table_id = rt.id
            LEFT JOIN users ed ON o.edited_by = ed.id
            WHERE o.order_status IN ("accepted", "preparing")
            ORDER BY o.created_at ASC
        ';
        $stmt = self::executeWithSchemaCheck($db, $sql);
        $records = $stmt->fetchAll();

        foreach ($records as &$rec) {
            self::castTypes($rec);
        }

        return $records;
    }

    /**
     * Find order by ID.
     */
    public static function findById(int $id): ?array
    {
        $db = Database::getConnection();
        $sql = '
            SELECT o.*,
                   u.full_name AS customer_user_name,
                   u.email AS customer_email,
                   u.phone AS customer_user_phone,
                   c.full_name AS cashier_name,
                   rt.name AS table_label,
                   rt.table_number AS rt_table_number,
                   ed.full_name AS editor_name
            FROM orders o
            LEFT JOIN users u ON o.customer_id = u.id
            LEFT JOIN users c ON o.cashier_id = c.id
            LEFT JOIN restaurant_tables rt ON o.table_id = rt.id
            LEFT JOIN users ed ON o.edited_by = ed.id
            WHERE o.id = :id
            LIMIT 1
        ';
        $stmt = self::executeWithSchemaCheck($db, $sql, [':id' => $id]);
        $rec = $stmt->fetch();

        if (!$rec) {
            return null;
        }

        self::castTypes($rec);
        return $rec;
    }

    /**
     * Find order by order number.
     */
    public static function findByOrderNumber(string $orderNumber): ?array
    {
        $db = Database::getConnection();
        $sql = '
            SELECT o.*,
                   u.full_name AS customer_user_name,
                   u.email AS customer_email,
                   u.phone AS customer_user_phone,
                   c.full_name AS cashier_name,
                   rt.name AS table_label,
                   rt.table_number AS rt_table_number,
                   ed.full_name AS editor_name
            FROM orders o
            LEFT JOIN users u ON o.customer_id = u.id
            LEFT JOIN users c ON o.cashier_id = c.id
            LEFT JOIN restaurant_tables rt ON o.table_id = rt.id
            LEFT JOIN users ed ON o.edited_by = ed.id
            WHERE o.order_number = :num
            LIMIT 1
        ';
        $stmt = self::executeWithSchemaCheck($db, $sql, [':num' => trim($orderNumber)]);
        $rec = $stmt->fetch();

        if (!$rec) {
            return null;
        }

        self::castTypes($rec);
        return $rec;
    }

    /**
     * Find order by ID with row lock (FOR UPDATE).
     */
    public static function findWithLock(int $id): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            SELECT * FROM orders
            WHERE id = :id
            FOR UPDATE
        ');
        $stmt->execute(['id' => $id]);
        $rec = $stmt->fetch();

        if (!$rec) {
            return null;
        }

        self::castTypes($rec);
        return $rec;
    }

    /**
     * Find customer order history.
     */
    public static function findCustomerOrders(int $customerId, int $page, int $perPage): array
    {
        $db = Database::getConnection();

        $countStmt = $db->prepare('SELECT COUNT(id) FROM orders WHERE customer_id = :cid');
        $countStmt->execute(['cid' => $customerId]);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $perPage;
        $stmt = $db->prepare('
            SELECT o.*
            FROM orders o
            WHERE o.customer_id = :cid
            ORDER BY o.created_at DESC
            LIMIT :limit OFFSET :offset
        ');
        $stmt->bindValue(':cid', $customerId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $records = $stmt->fetchAll();
        foreach ($records as &$rec) {
            self::castTypes($rec);
        }

        return [
            'data'  => $records,
            'total' => $total,
        ];
    }

    /**
     * Create order header. Returns new order ID.
     */
    public static function create(array $data): int
    {
        $db = Database::getConnection();
        if (class_exists(\App\Services\SyncService::class)) {
            \App\Services\SyncService::ensureSyncSchema($db);
        }

        $stmt = $db->prepare('
            INSERT INTO orders (
                order_uuid, origin_node_id, sync_state,
                order_number, customer_id, cashier_id, customer_name, cashier_name, guest_name,
                guest_access_token, idempotency_token, source, table_id, table_number,
                order_type, subtotal, packaging_quantity, packaging_unit_price, packaging_fee,
                delivery_fee, discount_amount, total, payment_status, payment_method, payment_timing, order_status, delivery_address, notes
            ) VALUES (
                :order_uuid, :origin_node_id, :sync_state,
                :order_number, :customer_id, :cashier_id, :customer_name, :cashier_name, :guest_name,
                :guest_access_token, :idempotency_token, :source, :table_id, :table_number,
                :order_type, :subtotal, :packaging_quantity, :packaging_unit_price, :packaging_fee,
                :delivery_fee, :discount_amount, :total, :payment_status, :payment_method, :payment_timing, :order_status, :delivery_address, :notes
            )
        ');

        $stmt->execute([
            'order_uuid'           => $data['order_uuid'] ?? (class_exists(\App\Services\SyncService::class) ? \App\Services\SyncService::uuidV4() : null),
            'origin_node_id'       => $data['origin_node_id'] ?? (class_exists(\App\Services\SyncService::class) ? \App\Services\SyncService::getNodeId() : 'cloud'),
            'sync_state'           => $data['sync_state'] ?? 'synced',
            'order_number'         => $data['order_number'],
            'customer_id'          => $data['customer_id'] ?? null,
            'cashier_id'           => $data['cashier_id'] ?? null,
            'customer_name'        => $data['customer_name'] ?? null,
            'cashier_name'         => $data['cashier_name'] ?? null,
            'guest_name'           => $data['guest_name'] ?? null,
            'guest_access_token'   => $data['guest_access_token'] ?? null,
            'idempotency_token'    => $data['idempotency_token'] ?? null,
            'source'               => $data['source'] ?? 'customer',
            'table_id'             => $data['table_id'] ?? null,
            'table_number'         => $data['table_number'] ?? null,
            'order_type'           => $data['order_type'] ?? 'pickup',
            'subtotal'             => $data['subtotal'] ?? 0.00,
            'packaging_quantity'   => (int) ($data['packaging_quantity'] ?? 0),
            'packaging_unit_price' => (float) ($data['packaging_unit_price'] ?? 0.00),
            'packaging_fee'        => (float) ($data['packaging_fee'] ?? 0.00),
            'delivery_fee'         => (float) ($data['delivery_fee'] ?? 0.00),
            'discount_amount'      => (float) ($data['discount_amount'] ?? 0.00),
            'total'                => $data['total'] ?? 0.00,
            'payment_status'       => $data['payment_status'] ?? 'pending',
            'payment_method'       => $data['payment_method'] ?? null,
            'payment_timing'       => $data['payment_timing'] ?? 'after_meal',
            'order_status'         => $data['order_status'] ?? 'pending',
            'delivery_address'     => $data['delivery_address'] ?? null,
            'notes'                => $data['notes'] ?? null,
        ]);

        return (int) $db->lastInsertId();
    }

    /**
     * Insert order items in batch.
     */
    public static function createOrderItems(int $orderId, array $items): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            INSERT INTO order_items (order_id, menu_item_id, item_name, quantity, unit_price, subtotal, notes)
            VALUES (:oid, :mid, :name, :qty, :price, :subtotal, :notes)
        ');

        foreach ($items as $item) {
            $stmt->execute([
                'oid'      => $orderId,
                'mid'      => $item['menu_item_id'] ?? null,
                'name'     => $item['item_name'],
                'qty'      => (int) $item['quantity'],
                'price'    => (float) $item['unit_price'],
                'subtotal' => (float) ($item['subtotal'] ?? ($item['quantity'] * $item['unit_price'])),
                'notes'    => $item['notes'] ?? null,
            ]);
        }
    }

    /**
     * Batch load order items for an array of order IDs in a single query.
     */
    public static function getOrderItemsBatch(array $orderIds): array
    {
        if (empty($orderIds)) {
            return [];
        }

        $db = Database::getConnection();
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $params = array_map('intval', $orderIds);

        $stmt = $db->prepare("
            SELECT oi.*, m.image_path AS item_image
            FROM order_items oi
            LEFT JOIN menu_items m ON oi.menu_item_id = m.id
            WHERE oi.order_id IN ({$placeholders})
            ORDER BY oi.id ASC
        ");
        $stmt->execute($params);
        $allItems = $stmt->fetchAll();

        $grouped = [];
        foreach ($orderIds as $id) {
            $grouped[$id] = [];
        }

        foreach ($allItems as $item) {
            $orderId = (int) $item['order_id'];
            $item['id']           = (int) $item['id'];
            $item['order_id']     = (int) $item['order_id'];
            $item['menu_item_id'] = $item['menu_item_id'] !== null ? (int) $item['menu_item_id'] : null;
            $item['quantity']     = (int) $item['quantity'];
            $item['unit_price']   = (float) $item['unit_price'];
            $item['subtotal']     = (float) $item['subtotal'];
            $item['special_instructions'] = $item['notes'] ?? null;

            $grouped[$orderId][] = $item;
        }

        return $grouped;
    }

    /**
     * Replace all order items for an order atomically.
     */
    public static function replaceOrderItems(int $orderId, array $items): void
    {
        $db = Database::getConnection();
        $delStmt = $db->prepare('DELETE FROM order_items WHERE order_id = :order_id');
        $delStmt->execute(['order_id' => $orderId]);

        self::createOrderItems($orderId, $items);
    }

    /**
     * Update order details when an order is amended by an administrator.
     */
    public static function updateAmendedOrder(int $id, array $data): void
    {
        $db = Database::getConnection();
        self::ensureOrderSchema();

        $colsStmt = $db->query("SHOW COLUMNS FROM orders");
        $existingCols = $colsStmt->fetchAll(PDO::FETCH_COLUMN);

        $hasPhone = in_array('customer_phone', $existingCols, true);
        if (!$hasPhone) {
            try {
                $db->exec("ALTER TABLE orders ADD COLUMN customer_phone VARCHAR(50) NULL DEFAULT NULL AFTER customer_name");
                $hasPhone = true;
            } catch (\Throwable $e) {
                $hasPhone = false;
            }
        }

        $phoneClause = $hasPhone ? "customer_phone = :customer_phone," : "";

        $sql = "
            UPDATE orders
            SET customer_name = :customer_name,
                {$phoneClause}
                order_type = :order_type,
                subtotal = :subtotal,
                packaging_quantity = :packaging_quantity,
                packaging_unit_price = :packaging_unit_price,
                packaging_fee = :packaging_fee,
                delivery_fee = :delivery_fee,
                discount_amount = :discount_amount,
                total = :total,
                delivery_address = :delivery_address,
                notes = :notes,
                is_edited = 1,
                edited_by = :edited_by,
                edited_at = NOW(),
                edit_reason = :edit_reason,
                original_total = COALESCE(original_total, :prev_total),
                updated_at = NOW()
            WHERE id = :id
        ";

        $params = [
            'customer_name'        => $data['customer_name'] ?? null,
            'order_type'           => $data['order_type'] ?? 'pickup',
            'subtotal'             => $data['subtotal'],
            'packaging_quantity'   => $data['packaging_quantity'] ?? 0,
            'packaging_unit_price' => $data['packaging_unit_price'] ?? 0.00,
            'packaging_fee'        => $data['packaging_fee'] ?? 0.00,
            'delivery_fee'         => $data['delivery_fee'] ?? 0.00,
            'discount_amount'      => $data['discount_amount'] ?? 0.00,
            'total'                => $data['total'],
            'delivery_address'     => $data['delivery_address'] ?? null,
            'notes'                => $data['notes'] ?? null,
            'edited_by'            => $data['edited_by'] ?? null,
            'edit_reason'          => $data['edit_reason'] ?? null,
            'prev_total'           => $data['prev_total'] ?? $data['total'],
            'id'                   => $id,
        ];

        if ($hasPhone) {
            $params['customer_phone'] = $data['customer_phone'] ?? null;
        }

        try {
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
        } catch (\PDOException $e) {
            // Self-healing fallback if any column is still missing
            if (str_contains($e->getMessage(), 'Unknown column') || str_contains($e->getMessage(), 'customer_phone') || str_contains($e->getMessage(), 'is_edited')) {
                self::$schemaChecked = false;
                self::ensureOrderSchema();

                // Safe fallback: strip customer_phone entirely from query
                $safeSql = preg_replace('/customer_phone\s*=\s*:customer_phone\s*,?/i', '', $sql);
                unset($params['customer_phone']);

                $stmt = $db->prepare($safeSql);
                $stmt->execute($params);
            } else {
                throw $e;
            }
        }
    }

    /**
     * Update order workflow status.
     */
    public static function updateStatus(int $id, string $status): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            UPDATE orders
            SET order_status = :status, updated_at = NOW()
            WHERE id = :id
        ');
        $stmt->execute([
            'status' => $status,
            'id'     => $id,
        ]);
    }

    /**
     * Cashier accepts an incoming QR or pending order.
     */
    public static function acceptOrder(int $orderId, int $cashierId): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            UPDATE orders
            SET order_status = "accepted",
                accepted_by = :cid,
                accepted_at = NOW(),
                updated_at = NOW()
            WHERE id = :id
        ');
        $stmt->execute([
            'cid' => $cashierId,
            'id'  => $orderId,
        ]);
    }

    /**
     * Cashier rejects an incoming order.
     */
    public static function rejectOrder(int $orderId, int $cashierId, string $reason): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            UPDATE orders
            SET order_status = "rejected",
                rejected_at = NOW(),
                rejection_reason = :reason,
                updated_at = NOW()
            WHERE id = :id
        ');
        $stmt->execute([
            'reason' => $reason,
            'id'     => $orderId,
        ]);
    }

    /**
     * Mark an order as served at table / counter.
     */
    public static function markServed(int $orderId): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('
            UPDATE orders
            SET order_status = "served",
                served_at = NOW(),
                updated_at = NOW()
            WHERE id = :id
        ');
        $stmt->execute(['id' => $orderId]);
    }

    /**
     * Update order payment status and optional payment method.
     */
    public static function updatePaymentStatus(int $id, string $paymentStatus, ?string $paymentMethod = null): void
    {
        $db = Database::getConnection();

        if ($paymentMethod !== null) {
            $stmt = $db->prepare('
                UPDATE orders
                SET payment_status = :pstatus, payment_method = :pmethod, updated_at = NOW()
                WHERE id = :id
            ');
            $stmt->execute([
                'pstatus' => $paymentStatus,
                'pmethod' => $paymentMethod,
                'id'      => $id,
            ]);
        } else {
            $stmt = $db->prepare('
                UPDATE orders
                SET payment_status = :pstatus, updated_at = NOW()
                WHERE id = :id
            ');
            $stmt->execute([
                'pstatus' => $paymentStatus,
                'id'      => $id,
            ]);
        }
    }

    /**
     * Delete order.
     */
    public static function delete(int $id): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('DELETE FROM orders WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    /**
     * Single aggregated query for lightweight cashier operational counters.
     */
    public static function getDashboardSummary(): array
    {
        $db = Database::getConnection();
        $today = date('Y-m-d 00:00:00');

        $stmt = $db->query("
            SELECT
                COUNT(CASE WHEN o.order_status = 'submitted' AND o.source IN ('online_customer', 'customer') AND o.payment_status = 'paid' THEN 1 END) AS new_online,
                COUNT(CASE WHEN o.order_status = 'submitted' AND o.source = 'qr_guest' THEN 1 END) AS new_qr,
                COUNT(CASE WHEN o.order_status = 'submitted' AND (o.source = 'qr_guest' OR (o.source IN ('online_customer', 'customer') AND o.payment_status = 'paid')) THEN 1 END) AS new_total,
                COUNT(CASE WHEN o.order_status = 'accepted' THEN 1 END) AS accepted,
                COUNT(CASE WHEN o.order_status = 'preparing' THEN 1 END) AS preparing,
                COUNT(CASE WHEN o.order_status = 'ready' THEN 1 END) AS ready,
                COUNT(CASE WHEN o.order_status = 'served' THEN 1 END) AS served,
                COUNT(CASE WHEN o.order_status = 'completed' AND o.created_at >= '{$today}' THEN 1 END) AS completed_today
            FROM orders o
        ");
        $counts = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];

        return [
            'new_online'      => (int) ($counts['new_online'] ?? 0),
            'new_qr'          => (int) ($counts['new_qr'] ?? 0),
            'new_total'       => (int) ($counts['new_total'] ?? 0),
            'accepted'        => (int) ($counts['accepted'] ?? 0),
            'preparing'       => (int) ($counts['preparing'] ?? 0),
            'ready'           => (int) ($counts['ready'] ?? 0),
            'served'          => (int) ($counts['served'] ?? 0),
            'completed_today' => (int) ($counts['completed_today'] ?? 0),
        ];
    }

    /**
     * Type-cast integer and float fields.
     */
    private static function castTypes(array &$rec): void
    {
        $rec['id'] = (int) $rec['id'];
        if (isset($rec['customer_id'])) {
            $rec['customer_id'] = $rec['customer_id'] !== null ? (int) $rec['customer_id'] : null;
        }
        if (isset($rec['cashier_id'])) {
            $rec['cashier_id'] = $rec['cashier_id'] !== null ? (int) $rec['cashier_id'] : null;
        }
        if (isset($rec['table_id'])) {
            $rec['table_id'] = $rec['table_id'] !== null ? (int) $rec['table_id'] : null;
        }
        $rec['subtotal'] = (float) $rec['subtotal'];
        $rec['packaging_quantity'] = isset($rec['packaging_quantity']) ? (int) $rec['packaging_quantity'] : 0;
        $rec['packaging_unit_price'] = isset($rec['packaging_unit_price']) ? (float) $rec['packaging_unit_price'] : 0.00;
        $rec['packaging_fee'] = isset($rec['packaging_fee']) ? (float) $rec['packaging_fee'] : 0.00;
        $rec['delivery_fee'] = isset($rec['delivery_fee']) ? (float) $rec['delivery_fee'] : 0.00;
        $rec['discount_amount'] = isset($rec['discount_amount']) ? (float) $rec['discount_amount'] : 0.00;
        $rec['total'] = (float) $rec['total'];

        // Backward compatibility and convenience mappings
        $rec['orderId'] = $rec['order_number'];
        $rec['total_amount'] = $rec['total'];
        $rec['status'] = $rec['order_status'];
        $rec['deliveryType'] = $rec['order_type'];
        $rec['paymentStatus'] = $rec['payment_status'];
        $rec['customerName'] = $rec['guest_name'] ?? $rec['customer_name'] ?? $rec['customer_user_name'] ?? 'Counter Customer';
        $rec['customerPhone'] = $rec['customer_phone'] ?? $rec['customer_user_phone'] ?? $rec['phone'] ?? null;
        $rec['customerEmail'] = $rec['customer_email'] ?? null;
        $rec['table_number'] = $rec['table_number'] ?? $rec['rt_table_number'] ?? null;
        $rec['tableNumber'] = $rec['table_number'];
        $rec['guestName'] = $rec['guest_name'] ?? null;
        $rec['paymentTiming'] = $rec['payment_timing'] ?? 'after_meal';
        $rec['is_edited'] = !empty($rec['is_edited']);
        $rec['isEdited'] = $rec['is_edited'];
        $rec['edited_by'] = isset($rec['edited_by']) && $rec['edited_by'] !== null ? (int) $rec['edited_by'] : null;
        $rec['editedBy'] = $rec['edited_by'];
        $rec['edited_at'] = $rec['edited_at'] ?? null;
        $rec['editedAt'] = $rec['edited_at'];
        $rec['edit_reason'] = $rec['edit_reason'] ?? null;
        $rec['editReason'] = $rec['edit_reason'];
        $rec['original_total'] = isset($rec['original_total']) && $rec['original_total'] !== null ? (float) $rec['original_total'] : null;
        $rec['originalTotal'] = $rec['original_total'];
        $rec['editor_name'] = $rec['editor_name'] ?? null;
        $rec['editorName'] = $rec['editor_name'];
    }
}
