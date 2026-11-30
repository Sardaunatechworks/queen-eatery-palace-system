<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 Offline-Resilient Synchronisation Service
 *
 * Implements:
 * - UUID v4 generation & node identity (`NODE_ROLE=cloud|local`, `ORIGIN_NODE_ID`)
 * - Transactional Outbox (`sync_outbox`) committed atomically with local mutations
 * - Durable Inbound Event Ledger (`sync_inbox_ledger`) for exact-once Cloud ingestion
 * - Conflict Ledger (`sync_conflicts`) — never uses last-write-wins on money or stock
 * - Local Node Heartbeat tracking & Starlink-outage Remote Order Queue detection
 * - Mutual HMAC-SHA256 authentication for Local Worker <-> Cloud API communication
 */

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\InventoryRepository;
use PDO;

class SyncService
{
    private static bool $schemaEnsured = false;

    public static function isLocalNode(): bool
    {
        return strtolower((string) (getenv('NODE_ROLE') ?: 'cloud')) === 'local';
    }

    public static function getNodeRole(): string
    {
        return self::isLocalNode() ? 'local' : 'cloud';
    }

    public static function getNodeId(): string
    {
        $configured = getenv('ORIGIN_NODE_ID');
        if ($configured !== false && trim($configured) !== '') {
            return trim($configured);
        }
        return self::isLocalNode() ? 'qep-lan-01' : 'qep-cloud-primary';
    }

    /**
     * Generate an RFC 4122 UUID v4.
     */
    public static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Extract client-supplied idempotency key from header or request payload.
     */
    public static function extractIdempotencyKey(array $input = []): ?string
    {
        $headerKey = $_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? null;
        $raw = $headerKey ?: ($input['idempotency_key'] ?? $input['idempotency_token'] ?? null);
        if (!is_string($raw)) {
            return null;
        }
        $clean = preg_replace('/[^a-zA-Z0-9\-_:.]/', '', trim($raw));
        return ($clean !== null && $clean !== '') ? substr($clean, 0, 120) : null;
    }

    public static function extractDeviceId(array $input = []): string
    {
        $raw = $_SERVER['HTTP_X_DEVICE_ID'] ?? ($input['device_id'] ?? 'browser-pos');
        $clean = preg_replace('/[^a-zA-Z0-9\-_:.]/', '', trim((string) $raw));
        return ($clean !== null && $clean !== '') ? substr($clean, 0, 80) : 'browser-pos';
    }

    /**
     * Verify HMAC-SHA256 node authentication headers for `/sync/*` endpoints.
     */
    public static function verifyNodeSignature(string $method, string $uri, string $rawBody): array
    {
        $secret = (string) (getenv('SYNC_SHARED_SECRET') ?: '');
        if (strlen($secret) < 16) {
            return ['valid' => false, 'message' => 'Sync shared secret is not configured on this server'];
        }

        $nodeId = trim((string) ($_SERVER['HTTP_X_QEP_NODE_ID'] ?? ''));
        $timestamp = (int) ($_SERVER['HTTP_X_QEP_TIMESTAMP'] ?? 0);
        $signature = trim((string) ($_SERVER['HTTP_X_QEP_SIGNATURE'] ?? ''));

        if ($nodeId === '' || $timestamp <= 0 || $signature === '') {
            return ['valid' => false, 'message' => 'Missing node authentication headers'];
        }

        if (abs(time() - $timestamp) > 300) {
            return ['valid' => false, 'message' => 'Sync request timestamp outside 5-minute replay window'];
        }

        $canonical = self::buildSignaturePayload($nodeId, $timestamp, $method, $uri, $rawBody);
        $expected = hash_hmac('sha256', $canonical, $secret);

        if (!hash_equals($expected, $signature)) {
            return ['valid' => false, 'message' => 'Invalid node HMAC signature'];
        }

        return ['valid' => true, 'node_id' => $nodeId];
    }

    public static function buildSignaturePayload(
        string $nodeId,
        int $timestamp,
        string $method,
        string $uri,
        string $rawBody
    ): string {
        $cleanPath = (string) strtok($uri, '?');
        return implode("\n", [
            $nodeId,
            (string) $timestamp,
            strtoupper($method),
            $cleanPath,
            hash('sha256', $rawBody),
        ]);
    }

    /**
     * Record an event into `sync_outbox` inside the caller's active PDO transaction.
     * ONLY enqueues when running on `NODE_ROLE=local` (unless `$force` is true).
     */
    public static function enqueueOutboxEvent(
        PDO $db,
        string $entityType,
        string $entityUuid,
        string $operation,
        array $payload,
        ?string $idempotencyKey = null,
        ?string $dependsOnEventId = null,
        bool $force = false
    ): ?string {
        if (!self::isLocalNode() && !$force) {
            return null;
        }

        self::ensureSyncSchema($db);

        $eventId = self::uuidV4();
        $idem = $idempotencyKey ?: "{$operation}:{$entityUuid}:{$eventId}";

        $stmt = $db->prepare('
            INSERT INTO sync_outbox
                (event_id, entity_type, entity_uuid, operation, origin_node_id, origin_device_id,
                 occurred_at, schema_version, idempotency_key, depends_on_event_id, payload_json, status)
            VALUES
                (:eid, :etype, :euuid, :op, :node, :dev,
                 UTC_TIMESTAMP(), 1, :idem, :dep, :payload, "pending")
        ');

        $stmt->execute([
            'eid'     => $eventId,
            'etype'   => $entityType,
            'euuid'   => $entityUuid,
            'op'      => $operation,
            'node'    => self::getNodeId(),
            'dev'     => self::extractDeviceId(),
            'idem'    => substr($idem, 0, 128),
            'dep'     => $dependsOnEventId,
            'payload' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        return $eventId;
    }

    /**
     * Check whether the restaurant's local server has missed heartbeats (Starlink outage).
     * Only triggers if a local node has previously registered a heartbeat AND
     * `SYNC_ENFORCE_HEARTBEAT` is enabled (or heartbeat row has `enforce_outage_queue = 1`).
     */
    public static function isRestaurantLinkOffline(PDO $db): bool
    {
        if (self::isLocalNode()) {
            return false;
        }

        try {
            self::ensureSyncSchema($db);
            $stmt = $db->query('
                SELECT last_seen_at, enforce_outage_queue
                FROM local_node_heartbeats
                ORDER BY last_seen_at DESC
                LIMIT 1
            ');
            $row = $stmt ? $stmt->fetch() : false;
            if (!$row) {
                return false; // No local server deployed yet — normal cloud-only mode
            }

            $enforceEnv = strtolower((string) (getenv('SYNC_ENFORCE_HEARTBEAT') ?: 'auto'));
            if ($enforceEnv === 'false' || ((int) ($row['enforce_outage_queue'] ?? 1) === 0)) {
                return false;
            }

            $lastSeenTs = strtotime((string) $row['last_seen_at'] . ' UTC');
            return $lastSeenTs !== false && (time() - $lastSeenTs) > 150;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Process a batch of inbound events from the Local LAN Server on Cloud (`POST /sync/push`).
     * Enforces exact-once processing via `sync_inbox_ledger` and isolates per-event transactions.
     */
    public static function ingestBatchOnCloud(PDO $db, string $originNodeId, array $events): array
    {
        self::ensureSyncSchema($db);
        $results = [];

        foreach ($events as $ev) {
            if (!is_array($ev)) {
                continue;
            }

            $eventId = trim((string) ($ev['event_id'] ?? ''));
            $idemKey = trim((string) ($ev['idempotency_key'] ?? ''));
            $operation = trim((string) ($ev['operation'] ?? ''));
            $entityType = trim((string) ($ev['entity_type'] ?? 'unknown'));
            $entityUuid = trim((string) ($ev['entity_uuid'] ?? ''));
            $payload = is_array($ev['payload'] ?? null) ? $ev['payload'] : [];

            if ($eventId === '' || $idemKey === '' || $operation === '' || $entityUuid === '') {
                $results[] = [
                    'event_id' => $eventId ?: 'invalid',
                    'status'   => 'rejected',
                    'error'    => 'Malformed event envelope',
                ];
                continue;
            }

            // 1. Exact-once idempotency lookup in sync_inbox_ledger
            $existingStmt = $db->prepare('
                SELECT event_id, cloud_entity_id, result_json
                FROM sync_inbox_ledger
                WHERE event_id = :eid OR idempotency_key = :idem
                LIMIT 1
            ');
            $existingStmt->execute(['eid' => $eventId, 'idem' => $idemKey]);
            $existing = $existingStmt->fetch();

            if ($existing) {
                $storedResult = json_decode((string) ($existing['result_json'] ?? '{}'), true) ?: [];
                $results[] = array_merge($storedResult, [
                    'event_id'        => $eventId,
                    'status'          => 'already_acked',
                    'cloud_entity_id' => $existing['cloud_entity_id'],
                ]);
                continue;
            }

            // 2. Apply event inside an isolated transaction so one bad event never blocks others
            $db->beginTransaction();
            try {
                $outcome = match ($operation) {
                    'order.created'               => self::applyOrderCreatedOnCloud($db, $originNodeId, $entityUuid, $payload, $eventId),
                    'order.status_updated'        => self::applyOrderStatusUpdatedOnCloud($db, $originNodeId, $entityUuid, $payload, $eventId),
                    'payment.cash_recorded'       => self::applyCashPaymentOnCloud($db, $originNodeId, $entityUuid, $payload, $eventId),
                    'inventory.movement_recorded' => self::applyStockMovementOnCloud($db, $originNodeId, $entityUuid, $payload, $eventId),
                    default                       => [
                        'status'          => 'acked',
                        'cloud_entity_id' => null,
                        'note'            => "No-op or informational operation '{$operation}' recorded",
                    ],
                };

                $ledgerStmt = $db->prepare('
                    INSERT INTO sync_inbox_ledger
                        (event_id, idempotency_key, origin_node_id, entity_type, entity_uuid, cloud_entity_id, result_json, processed_at)
                    VALUES
                        (:eid, :idem, :node, :etype, :euuid, :cid, :res, UTC_TIMESTAMP())
                ');
                $ledgerStmt->execute([
                    'eid'   => $eventId,
                    'idem'  => $idemKey,
                    'node'  => $originNodeId,
                    'etype' => $entityType,
                    'euuid' => $entityUuid,
                    'cid'   => $outcome['cloud_entity_id'] ?? null,
                    'res'   => (string) json_encode($outcome, JSON_UNESCAPED_UNICODE),
                ]);

                $db->commit();

                $results[] = array_merge($outcome, ['event_id' => $eventId]);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log("[SyncService] Failed ingesting event {$eventId} ({$operation}): " . $e->getMessage());
                $results[] = [
                    'event_id' => $eventId,
                    'status'   => 'error',
                    'error'    => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Ingest an offline-created order preserving its exact historical price/packaging/discount snapshot
     * and replaying its stock deduction once with negative-stock collision detection.
     */
    private static function applyOrderCreatedOnCloud(
        PDO $db,
        string $originNodeId,
        string $orderUuid,
        array $payload,
        string $eventId
    ): array {
        // Check if order_uuid or order_number already exists
        $chk = $db->prepare('SELECT id FROM orders WHERE order_uuid = :uuid OR order_number = :onum LIMIT 1');
        $chk->execute([
            'uuid' => $orderUuid,
            'onum' => (string) ($payload['order_number'] ?? ''),
        ]);
        $existingOrder = $chk->fetch();
        if ($existingOrder) {
            return [
                'status'          => 'acked',
                'cloud_entity_id' => (int) $existingOrder['id'],
            ];
        }

        $stmt = $db->prepare('
            INSERT INTO orders
                (order_uuid, origin_node_id, sync_state, order_number, customer_id, cashier_id,
                 customer_name, customer_phone, source, table_id, table_number, guest_name,
                 guest_access_token, idempotency_token, order_type, subtotal,
                 packaging_quantity, packaging_unit_price, packaging_fee, delivery_fee,
                 discount_amount, total, payment_status, payment_method, order_status,
                 delivery_address, notes, created_at)
            VALUES
                (:uuid, :node, "synced", :onum, :cid, :cashier,
                 :cname, :cphone, :source, :tid, :tnum, :gname,
                 :gtoken, :idem, :otype, :sub,
                 :pkg_qty, :pkg_unit, :pkg_fee, :dfee,
                 :disc, :total, :pstatus, :pmethod, :ostatus,
                 :addr, :notes, :created_at)
        ');

        $stmt->execute([
            'uuid'       => $orderUuid,
            'node'       => $originNodeId,
            'onum'       => (string) ($payload['order_number'] ?? ('QEPL-' . date('Ymd') . '-' . substr($orderUuid, 0, 6))),
            'cid'        => !empty($payload['customer_id']) ? (int) $payload['customer_id'] : null,
            'cashier'    => !empty($payload['cashier_id']) ? (int) $payload['cashier_id'] : null,
            'cname'      => $payload['customer_name'] ?? 'Counter Customer',
            'cphone'     => $payload['customer_phone'] ?? '',
            'source'     => $payload['source'] ?? 'cashier',
            'tid'        => !empty($payload['table_id']) ? (int) $payload['table_id'] : null,
            'tnum'       => $payload['table_number'] ?? null,
            'gname'      => $payload['guest_name'] ?? null,
            'gtoken'     => $payload['guest_access_token'] ?? null,
            'idem'       => $payload['idempotency_token'] ?? "sync:{$orderUuid}",
            'otype'      => $payload['order_type'] ?? 'pickup',
            'sub'        => (float) ($payload['subtotal'] ?? 0),
            'pkg_qty'    => (int) ($payload['packaging_quantity'] ?? 0),
            'pkg_unit'   => (float) ($payload['packaging_unit_price'] ?? 0),
            'pkg_fee'    => (float) ($payload['packaging_fee'] ?? 0),
            'dfee'       => (float) ($payload['delivery_fee'] ?? 0),
            'disc'       => (float) ($payload['discount_amount'] ?? 0),
            'total'      => (float) ($payload['total'] ?? 0),
            'pstatus'    => ($payload['payment_method'] ?? '') === 'paystack' ? 'pending' : ($payload['payment_status'] ?? 'pending'),
            'pmethod'    => $payload['payment_method'] ?? 'cash',
            'ostatus'    => $payload['order_status'] ?? 'accepted',
            'addr'       => $payload['delivery_address'] ?? null,
            'notes'      => $payload['notes'] ?? null,
            'created_at' => $payload['created_at'] ?? gmdate('Y-m-d H:i:s'),
        ]);

        $cloudOrderId = (int) $db->lastInsertId();

        // Insert immutable order items snapshot & replay stock deductions
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $itemStmt = $db->prepare('
            INSERT INTO order_items (order_id, menu_item_id, item_name, quantity, unit_price, subtotal, notes)
            VALUES (:oid, :mid, :name, :qty, :uprice, :sub, :notes)
        ');

        $hadStockConflict = false;
        foreach ($items as $item) {
            $menuItemId = !empty($item['menu_item_id']) ? (int) $item['menu_item_id'] : null;
            $qty = (int) ($item['quantity'] ?? 1);
            $uprice = (float) ($item['unit_price'] ?? 0);
            $sub = (float) ($item['subtotal'] ?? round($qty * $uprice, 2));

            $itemStmt->execute([
                'oid'    => $cloudOrderId,
                'mid'    => $menuItemId,
                'name'   => (string) ($item['item_name'] ?? 'Item'),
                'qty'    => $qty,
                'uprice' => $uprice,
                'sub'    => $sub,
                'notes'  => $item['notes'] ?? null,
            ]);

            if ($menuItemId !== null && $qty > 0) {
                $movUuid = $item['movement_uuid'] ?? sha1("{$orderUuid}:item:{$menuItemId}:{$qty}");
                $conflict = self::replayItemStockDeduction(
                    $db,
                    $menuItemId,
                    $qty,
                    (string) ($payload['order_number'] ?? "ORDER_{$cloudOrderId}"),
                    (int) ($payload['cashier_id'] ?? 1),
                    substr($movUuid, 0, 36),
                    $originNodeId,
                    $eventId,
                    $orderUuid
                );
                if ($conflict) {
                    $hadStockConflict = true;
                }
            }
        }

        // Insert immediate cash transaction if present in order snapshot
        if (!empty($payload['transaction']) && is_array($payload['transaction'])) {
            $tx = $payload['transaction'];
            $txMethod = (string) ($tx['payment_method'] ?? 'cash');
            // Never trust unverified external payment claims offline
            $isTrustedCash = ($txMethod === 'cash');
            $txStatus = $isTrustedCash ? 'success' : 'pending';
            $verState = $isTrustedCash ? 'verified' : 'pending_provider_verify';

            $txStmt = $db->prepare('
                INSERT IGNORE INTO transactions
                    (transaction_uuid, origin_node_id, verification_state, order_id,
                     transaction_reference, amount, payment_method, payment_status, provider, verified_at, created_at)
                VALUES
                    (:tuuid, :node, :vstate, :oid, :ref, :amt, :method, :status, :prov, :vat, :cat)
            ');
            $txStmt->execute([
                'tuuid'  => $tx['transaction_uuid'] ?? self::uuidV4(),
                'node'   => $originNodeId,
                'vstate' => $verState,
                'oid'    => $cloudOrderId,
                'ref'    => $tx['transaction_reference'] ?? ('CASH_LAN_' . substr($orderUuid, 0, 12)),
                'amt'    => (float) ($tx['amount'] ?? $payload['total'] ?? 0),
                'method' => $txMethod,
                'status' => $txStatus,
                'prov'   => 'lan_cashier',
                'vat'    => $isTrustedCash ? gmdate('Y-m-d H:i:s') : null,
                'cat'    => $tx['created_at'] ?? gmdate('Y-m-d H:i:s'),
            ]);
        }

        return [
            'status'          => $hadStockConflict ? 'acked_with_conflict' : 'acked',
            'cloud_entity_id' => $cloudOrderId,
        ];
    }

    /**
     * Replay a single item deduction on Cloud atomically.
     * If concurrent online + offline sales pushed stock < 0, records the movement,
     * clamps sellable stock to 0, and creates a conflict entry for Admin review.
     */
    private static function replayItemStockDeduction(
        PDO $db,
        int $menuItemId,
        int $qty,
        string $orderRef,
        int $actorId,
        string $movementUuid,
        string $originNodeId,
        string $eventId,
        string $orderUuid
    ): bool {
        // Deduplicate movement by movement_uuid
        $mChk = $db->prepare('SELECT id FROM stock_movements WHERE movement_uuid = :muuid LIMIT 1');
        $mChk->execute(['muuid' => $movementUuid]);
        if ($mChk->fetch()) {
            return false;
        }

        $miStmt = $db->prepare('SELECT id, name, track_inventory, quantity_available FROM menu_items WHERE id = :id FOR UPDATE');
        $miStmt->execute(['id' => $menuItemId]);
        $mi = $miStmt->fetch();
        if (!$mi || !(bool) ($mi['track_inventory'] ?? true)) {
            return false;
        }

        $inv = InventoryRepository::findByMenuItemIdForUpdate($menuItemId);
        $cloudBefore = $inv ? (float) $inv['quantity'] : (float) $mi['quantity_available'];
        $projected = $cloudBefore - $qty;
        $clamped = max(0, (int) round($projected));

        $db->prepare('
            UPDATE menu_items
            SET quantity_available = :q,
                status = IF(:q2 <= 0, "out_of_stock", status)
            WHERE id = :id
        ')->execute(['q' => $clamped, 'q2' => $clamped, 'id' => $menuItemId]);

        if ($inv) {
            $db->prepare('UPDATE inventory SET quantity = :q, last_updated_by = :u WHERE id = :id')
               ->execute(['q' => $clamped, 'u' => $actorId > 0 ? $actorId : null, 'id' => $inv['id']]);

            $db->prepare('
                INSERT INTO stock_movements
                    (movement_uuid, origin_node_id, inventory_id, movement_type, quantity, reference_id, notes, created_by)
                VALUES
                    (:muuid, :node, :inv_id, "deduction", :qty, :ref, :notes, :uid)
            ')->execute([
                'muuid'  => $movementUuid,
                'node'   => $originNodeId,
                'inv_id' => $inv['id'],
                'qty'    => $qty,
                'ref'    => "SYNC_{$orderRef}",
                'notes'  => "Synced offline order {$orderRef}",
                'uid'    => $actorId > 0 ? $actorId : null,
            ]);
        }

        if ($projected < 0) {
            self::recordConflict(
                $db,
                $eventId,
                'inventory',
                $orderUuid,
                'negative_stock_collision',
                ['menu_item_id' => $menuItemId, 'item_name' => $mi['name'], 'offline_deducted' => $qty],
                ['cloud_available_before' => $cloudBefore, 'shortfall' => abs($projected), 'clamped_to' => 0]
            );
            return true;
        }

        return false;
    }

    private static function applyOrderStatusUpdatedOnCloud(
        PDO $db,
        string $originNodeId,
        string $orderUuid,
        array $payload,
        string $eventId
    ): array {
        $stmt = $db->prepare('SELECT id, order_status, payment_status FROM orders WHERE order_uuid = :uuid OR order_number = :onum FOR UPDATE');
        $stmt->execute([
            'uuid' => $orderUuid,
            'onum' => (string) ($payload['order_number'] ?? ''),
        ]);
        $order = $stmt->fetch();

        if (!$order) {
            throw new \RuntimeException("Parent order {$orderUuid} not yet present on Cloud");
        }

        $currentStatus = (string) $order['order_status'];
        $targetStatus = (string) ($payload['to_status'] ?? $payload['order_status'] ?? '');

        $terminalStatuses = ['completed', 'cancelled', 'rejected'];
        if (in_array($currentStatus, $terminalStatuses, true) && $currentStatus !== $targetStatus) {
            self::recordConflict(
                $db,
                $eventId,
                'order',
                $orderUuid,
                'divergent_terminal_order_status',
                ['requested_status' => $targetStatus, 'origin_node' => $originNodeId],
                ['cloud_status' => $currentStatus, 'order_id' => (int) $order['id']]
            );
            return [
                'status'          => 'conflict',
                'cloud_entity_id' => (int) $order['id'],
            ];
        }

        $db->prepare('UPDATE orders SET order_status = :st WHERE id = :id')
           ->execute(['st' => $targetStatus, 'id' => $order['id']]);

        return [
            'status'          => 'acked',
            'cloud_entity_id' => (int) $order['id'],
        ];
    }

    private static function applyCashPaymentOnCloud(
        PDO $db,
        string $originNodeId,
        string $txUuid,
        array $payload,
        string $eventId
    ): array {
        $orderUuid = (string) ($payload['order_uuid'] ?? '');
        $stmt = $db->prepare('SELECT id, total, payment_status FROM orders WHERE order_uuid = :uuid OR order_number = :onum FOR UPDATE');
        $stmt->execute([
            'uuid' => $orderUuid,
            'onum' => (string) ($payload['order_number'] ?? ''),
        ]);
        $order = $stmt->fetch();

        if (!$order) {
            throw new \RuntimeException("Order {$orderUuid} not found for cash settlement");
        }

        $db->prepare('
            INSERT IGNORE INTO transactions
                (transaction_uuid, origin_node_id, verification_state, order_id,
                 transaction_reference, amount, payment_method, payment_status, provider, verified_at, created_at)
            VALUES
                (:tuuid, :node, "verified", :oid, :ref, :amt, "cash", "success", "lan_cashier", UTC_TIMESTAMP(), :cat)
        ')->execute([
            'tuuid' => $txUuid,
            'node'  => $originNodeId,
            'oid'   => $order['id'],
            'ref'   => $payload['transaction_reference'] ?? ('CASH_LAN_' . substr($txUuid, 0, 12)),
            'amt'   => (float) ($payload['amount'] ?? $order['total']),
            'cat'   => $payload['occurred_at'] ?? gmdate('Y-m-d H:i:s'),
        ]);

        $db->prepare('UPDATE orders SET payment_status = "paid", payment_method = "cash" WHERE id = :id')
           ->execute(['id' => $order['id']]);

        return [
            'status'          => 'acked',
            'cloud_entity_id' => (int) $order['id'],
        ];
    }

    private static function applyStockMovementOnCloud(
        PDO $db,
        string $originNodeId,
        string $movementUuid,
        array $payload,
        string $eventId
    ): array {
        $menuItemId = (int) ($payload['menu_item_id'] ?? 0);
        $qty = (int) ($payload['quantity'] ?? 0);
        $type = (string) ($payload['movement_type'] ?? 'deduction');

        if ($menuItemId <= 0 || $qty <= 0) {
            return ['status' => 'rejected', 'error' => 'Invalid stock movement payload'];
        }

        if ($type === 'deduction' || $type === 'wastage' || $type === 'damaged') {
            $conflict = self::replayItemStockDeduction(
                $db,
                $menuItemId,
                $qty,
                (string) ($payload['reference_id'] ?? 'LAN_ADJUST'),
                (int) ($payload['created_by'] ?? 1),
                $movementUuid,
                $originNodeId,
                $eventId,
                $movementUuid
            );
            return ['status' => $conflict ? 'acked_with_conflict' : 'acked', 'cloud_entity_id' => $menuItemId];
        }

        return ['status' => 'acked', 'cloud_entity_id' => $menuItemId];
    }

    public static function recordConflict(
        PDO $db,
        string $eventId,
        string $entityType,
        string $entityUuid,
        string $conflictType,
        array $localSnapshot,
        array $cloudSnapshot
    ): void {
        $stmt = $db->prepare('
            INSERT INTO sync_conflicts
                (event_id, entity_type, entity_uuid, conflict_type, local_snapshot_json, cloud_snapshot_json, resolution_status)
            VALUES
                (:eid, :etype, :euuid, :ctype, :local_s, :cloud_s, "open")
        ');
        $stmt->execute([
            'eid'     => $eventId,
            'etype'   => $entityType,
            'euuid'   => $entityUuid,
            'ctype'   => $conflictType,
            'local_s' => (string) json_encode($localSnapshot, JSON_UNESCAPED_UNICODE),
            'cloud_s' => (string) json_encode($cloudSnapshot, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Idempotently create synchronisation tables & additive UUID columns.
     */
    public static function ensureSyncSchema(PDO $db): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        $markerFile = sys_get_temp_dir() . '/qep_sync_schema_v2_' . md5((string) getenv('DB_NAME')) . '.ok';
        if (PHP_SAPI !== 'cli' && @file_exists($markerFile)) {
            return;
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS `sync_outbox` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `event_id` CHAR(36) NOT NULL,
                `entity_type` VARCHAR(40) NOT NULL,
                `entity_uuid` CHAR(36) NOT NULL,
                `operation` VARCHAR(60) NOT NULL,
                `origin_node_id` VARCHAR(50) NOT NULL,
                `origin_device_id` VARCHAR(80) DEFAULT NULL,
                `occurred_at` DATETIME NOT NULL,
                `schema_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                `idempotency_key` VARCHAR(128) NOT NULL,
                `depends_on_event_id` CHAR(36) DEFAULT NULL,
                `payload_json` LONGTEXT NOT NULL,
                `status` ENUM('pending','processing','synced','retrying','conflict','failed','requires_review') NOT NULL DEFAULT 'pending',
                `attempt_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `next_retry_at` DATETIME DEFAULT NULL,
                `last_error` TEXT DEFAULT NULL,
                `acked_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_outbox_event_id` (`event_id`),
                UNIQUE KEY `uk_outbox_idem` (`idempotency_key`),
                INDEX `idx_outbox_status_retry` (`status`, `next_retry_at`, `id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `sync_inbox_ledger` (
                `event_id` CHAR(36) NOT NULL,
                `idempotency_key` VARCHAR(128) NOT NULL,
                `origin_node_id` VARCHAR(50) NOT NULL,
                `entity_type` VARCHAR(40) NOT NULL,
                `entity_uuid` CHAR(36) NOT NULL,
                `cloud_entity_id` BIGINT UNSIGNED DEFAULT NULL,
                `result_json` TEXT DEFAULT NULL,
                `processed_at` DATETIME NOT NULL,
                PRIMARY KEY (`event_id`),
                UNIQUE KEY `uk_inbox_idem` (`idempotency_key`),
                INDEX `idx_inbox_entity` (`entity_type`, `entity_uuid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `sync_checkpoints` (
                `stream_name` VARCHAR(64) NOT NULL,
                `cursor_value` VARCHAR(128) NOT NULL DEFAULT '1970-01-01 00:00:00',
                `last_synced_at` DATETIME DEFAULT NULL,
                `last_status` VARCHAR(30) NOT NULL DEFAULT 'idle',
                `last_error` TEXT DEFAULT NULL,
                PRIMARY KEY (`stream_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `sync_conflicts` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `event_id` CHAR(36) NOT NULL,
                `entity_type` VARCHAR(40) NOT NULL,
                `entity_uuid` CHAR(36) NOT NULL,
                `conflict_type` VARCHAR(80) NOT NULL,
                `local_snapshot_json` LONGTEXT DEFAULT NULL,
                `cloud_snapshot_json` LONGTEXT DEFAULT NULL,
                `resolution_status` ENUM('open','resolved_accept_local','resolved_accept_cloud','compensated') NOT NULL DEFAULT 'open',
                `resolved_by` INT UNSIGNED DEFAULT NULL,
                `resolved_at` DATETIME DEFAULT NULL,
                `notes` TEXT DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                INDEX `idx_conflicts_status` (`resolution_status`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `local_node_heartbeats` (
                `node_id` VARCHAR(50) NOT NULL,
                `lan_ip` VARCHAR(64) DEFAULT NULL,
                `app_version` VARCHAR(32) DEFAULT NULL,
                `pending_outbox_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `enforce_outage_queue` TINYINT(1) NOT NULL DEFAULT 1,
                `last_seen_at` DATETIME NOT NULL,
                PRIMARY KEY (`node_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        self::addColumnIfMissing($db, 'orders', 'order_uuid', 'CHAR(36) DEFAULT NULL');
        self::addColumnIfMissing($db, 'orders', 'origin_node_id', "VARCHAR(50) NOT NULL DEFAULT 'cloud'");
        self::addColumnIfMissing($db, 'orders', 'sync_state', "VARCHAR(40) NOT NULL DEFAULT 'synced'");
        self::addColumnIfMissing($db, 'transactions', 'transaction_uuid', 'CHAR(36) DEFAULT NULL');
        self::addColumnIfMissing($db, 'transactions', 'origin_node_id', "VARCHAR(50) NOT NULL DEFAULT 'cloud'");
        self::addColumnIfMissing($db, 'transactions', 'verification_state', "VARCHAR(40) NOT NULL DEFAULT 'verified'");
        self::addColumnIfMissing($db, 'stock_movements', 'movement_uuid', 'CHAR(36) DEFAULT NULL');
        self::addColumnIfMissing($db, 'stock_movements', 'origin_node_id', "VARCHAR(50) NOT NULL DEFAULT 'cloud'");

        if (PHP_SAPI !== 'cli') {
            @file_put_contents($markerFile, (string) time());
        }
    }

    private static function addColumnIfMissing(PDO $db, string $table, string $column, string $definition): void
    {
        $chk = $db->prepare("
            SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c
        ");
        $chk->execute(['t' => $table, 'c' => $column]);
        if ((int) $chk->fetchColumn() === 0) {
            @$db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    }
}
