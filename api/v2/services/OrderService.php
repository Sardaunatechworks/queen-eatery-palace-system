<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 Order Service
 *
 * Orchestrates order placement with pessimistic stock locking,
 * transactional inventory deduction, payment verification, and order workflow.
 */

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Repositories\OrderRepository;
use App\Repositories\TransactionRepository;
use App\Repositories\InventoryRepository;
use App\Repositories\MenuRepository;
use App\Helpers\Sanitizer;

class OrderService
{
    private PaystackService $paystackService;

    public function __construct(?PaystackService $paystackService = null)
    {
        $this->paystackService = $paystackService ?? new PaystackService();
    }

    /**
     * Create an order with transactional row-locking on inventory.
     *
     * @param array $input Order payload containing items, order_type, payment_method, etc.
     * @param array $authUser Authenticated user placing the order.
     * @return array
     */
    public function createOrder(array $input, array $authUser): array
    {
        $db = Database::getConnection();
        SyncService::ensureSyncSchema($db);

        // 0. Client Idempotency Check (prevents duplicate orders across network retries)
        $idemKey = SyncService::extractIdempotencyKey($input);
        if ($idemKey !== null) {
            $idemStmt = $db->prepare('SELECT * FROM orders WHERE idempotency_token = :idem LIMIT 1');
            $idemStmt->execute(['idem' => $idemKey]);
            $existingOrder = $idemStmt->fetch();
            if ($existingOrder) {
                return [
                    'success' => true,
                    'message' => 'Order already recorded (idempotent replay)',
                    'data'    => [
                        'id'                   => (int) $existingOrder['id'],
                        'order_id'             => (string) $existingOrder['id'],
                        'order_uuid'           => $existingOrder['order_uuid'] ?? null,
                        'order_number'         => $existingOrder['order_number'],
                        'orderNumber'          => $existingOrder['order_number'],
                        'subtotal'             => (float) $existingOrder['subtotal'],
                        'packaging_quantity'   => (int) ($existingOrder['packaging_quantity'] ?? 0),
                        'packaging_unit_price' => (float) ($existingOrder['packaging_unit_price'] ?? 0),
                        'packaging_fee'        => (float) ($existingOrder['packaging_fee'] ?? 0),
                        'total'                => (float) $existingOrder['total'],
                        'total_amount'         => (float) $existingOrder['total'],
                        'order_status'         => $existingOrder['order_status'],
                        'status'               => $existingOrder['order_status'],
                        'payment_status'       => $existingOrder['payment_status'],
                        'payment_method'       => $existingOrder['payment_method'],
                        'sync_state'           => $existingOrder['sync_state'] ?? 'synced',
                    ],
                ];
            }
        }

        // Offline Financial Safety Guard: never allow Paystack initiation on disconnected Local node
        $requestedMethod = strtolower((string) ($input['payment_method'] ?? 'cash'));
        if (SyncService::isLocalNode() && $requestedMethod === 'paystack') {
            return [
                'success' => false,
                'message' => 'Online Paystack checkout requires internet connectivity. Please record Cash or wait for connection recovery.',
            ];
        }

        $db->beginTransaction();

        try {
            $itemsInput = $input['items'] ?? [];
            if (empty($itemsInput) || !is_array($itemsInput)) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order must contain at least one item'];
            }

            $totalAmount = 0.00;
            $itemsToProcess = [];

            // 1. Pessimistic row locking: Lock menu items & inventory
            foreach ($itemsInput as $itemInput) {
                $menuItemId = (int) ($itemInput['menu_item_id'] ?? $itemInput['id'] ?? 0);
                $qtyOrdered = (int) ($itemInput['quantity'] ?? 0);

                if ($menuItemId <= 0 || $qtyOrdered <= 0) {
                    $db->rollBack();
                    return ['success' => false, 'message' => 'Invalid order item or quantity'];
                }

                $menuItem = MenuRepository::findByIdForUpdate($menuItemId);
                if (!$menuItem) {
                    $db->rollBack();
                    return ['success' => false, 'message' => "Menu item not found: ID {$menuItemId}"];
                }

                if ($menuItem['status'] === 'disabled') {
                    $db->rollBack();
                    return ['success' => false, 'message' => "Item '{$menuItem['name']}' is currently unavailable"];
                }

                if ($menuItem['approval_status'] !== 'approved') {
                    $db->rollBack();
                    return ['success' => false, 'message' => "Item '{$menuItem['name']}' has not been approved"];
                }

                // If item tracks inventory, enforce stock limit
                if ((bool) ($menuItem['track_inventory'] ?? true)) {
                    $availableStock = (float) $menuItem['quantity_available'];
                    if ($availableStock < $qtyOrdered) {
                        $db->rollBack();
                        return [
                            'success' => false,
                            'message' => "Insufficient stock for '{$menuItem['name']}'. Available: {$availableStock}, requested: {$qtyOrdered}",
                        ];
                    }
                }

                $itemPrice = (float) $menuItem['price'];
                $itemSubtotal = round($itemPrice * $qtyOrdered, 2);
                $totalAmount += $itemSubtotal;

                $itemsToProcess[] = [
                    'menu_item_id'       => $menuItemId,
                    'item_name'          => $menuItem['name'],
                    'quantity'           => $qtyOrdered,
                    'unit_price'         => $itemPrice,
                    'subtotal'           => $itemSubtotal,
                    'requires_packaging' => (bool) ($menuItem['requires_packaging'] ?? true),
                    'notes'              => isset($itemInput['notes']) ? Sanitizer::clean($itemInput['notes']) : null,
                ];
            }

            // 2. Generate sequential order number
            $orderNumber = OrderRepository::getNextOrderNumber();

            // 3. Determine order origin and initial statuses
            $isCashier = in_array(
                $authUser['role_name'] ?? '',
                [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_CASHIER],
                true
            );

            $source = $isCashier && !empty($input['source']) ? $input['source'] : ($isCashier ? 'cashier' : 'online_customer');
            $customerId = null;
            $cashierId = null;

            if ($source === 'cashier') {
                $cashierId = (int) $authUser['id'];
                $customerId = !empty($input['customer_id']) ? (int) $input['customer_id'] : null;
            } else {
                $customerId = (int) $authUser['id'];
            }

            $paymentMethod = $input['payment_method'] ?? 'cash';
            $isCashierOrder = ($source === 'cashier');
            $isLocalOffline = SyncService::isLocalNode();

            // Offline safety: bank transfers & POS claims offline remain 'pending' until verified; only cash is settled locally
            if ($isLocalOffline) {
                $isImmediatePayment = ($paymentMethod === 'cash');
            } else {
                $isImmediatePayment = $isCashierOrder || in_array($paymentMethod, ['cash', 'pos', 'transfer', 'bank_transfer'], true);
            }

            $orderStatus = ($isCashierOrder || $isImmediatePayment) ? 'accepted' : 'pending';
            $paymentStatus = $isImmediatePayment ? 'paid' : 'pending';

            // Option 2 Starlink Outage Policy: queue remote online customer orders for Cashier confirmation when restaurant link is down
            $restaurantOfflineQueue = !$isLocalOffline
                && in_array($source, ['online_customer', 'customer'], true)
                && SyncService::isRestaurantLinkOffline($db);

            $syncState = $isLocalOffline
                ? 'pending_sync'
                : ($restaurantOfflineQueue ? 'pending_restaurant_confirmation' : 'synced');
            $orderUuid = SyncService::uuidV4();

            // Authoritative Pricing Calculation via PricingService
            $explicitPackaging = isset($input['packaging_quantity']) ? (int) $input['packaging_quantity'] : null;
            $deliveryFee = isset($input['delivery_fee']) ? (float) $input['delivery_fee'] : 0.00;
            $discountAmount = isset($input['discount_amount']) ? (float) $input['discount_amount'] : 0.00;

            $pricing = PricingService::calculateOrderTotals(
                $itemsToProcess,
                $source,
                $explicitPackaging,
                $deliveryFee,
                $discountAmount
            );

            // 4. Insert Order Header with immutable packaging snapshot + UUID
            $orderId = OrderRepository::create([
                'order_uuid'           => $orderUuid,
                'origin_node_id'       => SyncService::getNodeId(),
                'sync_state'           => $syncState,
                'idempotency_token'    => $idemKey,
                'order_number'         => $orderNumber,
                'customer_id'          => $customerId,
                'cashier_id'           => $cashierId,
                'customer_name'        => Sanitizer::clean($input['customer_name'] ?? $authUser['name'] ?? 'Counter Customer'),
                'customer_phone'       => Sanitizer::clean($input['customer_phone'] ?? $authUser['phone'] ?? ''),
                'source'               => $source,
                'order_type'           => $input['order_type'] ?? 'pickup',
                'subtotal'             => $pricing['subtotal'],
                'packaging_quantity'   => $pricing['packaging_quantity'],
                'packaging_unit_price' => $pricing['packaging_unit_price'],
                'packaging_fee'        => $pricing['packaging_fee'],
                'delivery_fee'         => $pricing['delivery_fee'],
                'discount_amount'      => $pricing['discount_amount'],
                'total'                => $pricing['grand_total'],
                'payment_status'       => $paymentStatus,
                'payment_method'       => $paymentMethod,
                'order_status'         => $orderStatus,
                'delivery_address'     => isset($input['delivery_address']) ? Sanitizer::clean($input['delivery_address']) : null,
                'notes'                => isset($input['notes']) ? Sanitizer::clean($input['notes']) : null,
            ]);

            // 5. Insert Order Items
            OrderRepository::createOrderItems($orderId, $itemsToProcess);

            // 6. Deduct inventory & record stock movements via InventoryService
            $deductResult = InventoryService::deductStock($itemsToProcess, "ORDER_{$orderNumber}", (int) $authUser['id']);
            $lowStockTriggered = $deductResult['low_stock_triggered'] ?? [];

            // 7. If paid immediately (Cash at counter, or online immediate), insert transaction
            $txSnapshot = null;
            if ($isImmediatePayment) {
                $refPrefix = strtoupper($paymentMethod);
                $payRef = $refPrefix . '_' . bin2hex(random_bytes(6));
                $txUuid = SyncService::uuidV4();
                TransactionRepository::create(
                    $orderId,
                    $payRef,
                    $pricing['grand_total'],
                    $paymentMethod,
                    'success',
                    $isCashierOrder ? 'cashier' : 'counter',
                    date('Y-m-d H:i:s')
                );
                $txSnapshot = [
                    'transaction_uuid'      => $txUuid,
                    'transaction_reference' => $payRef,
                    'amount'                => $pricing['grand_total'],
                    'payment_method'        => $paymentMethod,
                    'created_at'            => gmdate('Y-m-d H:i:s'),
                ];
            }

            // 7b. Transactional Outbox (committed atomically with order, items & stock movements on Local node)
            if ($isLocalOffline) {
                SyncService::enqueueOutboxEvent(
                    $db,
                    'order',
                    $orderUuid,
                    'order.created',
                    [
                        'order_uuid'           => $orderUuid,
                        'order_number'         => $orderNumber,
                        'customer_id'          => $customerId,
                        'cashier_id'           => $cashierId,
                        'customer_name'        => Sanitizer::clean($input['customer_name'] ?? $authUser['name'] ?? 'Counter Customer'),
                        'customer_phone'       => Sanitizer::clean($input['customer_phone'] ?? $authUser['phone'] ?? ''),
                        'source'               => $source,
                        'order_type'           => $input['order_type'] ?? 'pickup',
                        'subtotal'             => $pricing['subtotal'],
                        'packaging_quantity'   => $pricing['packaging_quantity'],
                        'packaging_unit_price' => $pricing['packaging_unit_price'],
                        'packaging_fee'        => $pricing['packaging_fee'],
                        'delivery_fee'         => $pricing['delivery_fee'],
                        'discount_amount'      => $pricing['discount_amount'],
                        'total'                => $pricing['grand_total'],
                        'payment_status'       => $paymentStatus,
                        'payment_method'       => $paymentMethod,
                        'order_status'         => $orderStatus,
                        'delivery_address'     => isset($input['delivery_address']) ? Sanitizer::clean($input['delivery_address']) : null,
                        'notes'                => isset($input['notes']) ? Sanitizer::clean($input['notes']) : null,
                        'idempotency_token'    => $idemKey,
                        'created_at'           => gmdate('Y-m-d H:i:s'),
                        'items'                => $itemsToProcess,
                        'transaction'          => $txSnapshot,
                    ],
                    $idemKey ? "order.created:{$idemKey}" : "order.created:{$orderUuid}"
                );
            }

            $db->commit();

            // 8. Notifications & Audit Logs (post-commit)
            try {
                // Counter orders created directly by cashier notify the kitchen, NOT the cashier!
                // Online customer orders notify the cashier once paid and verified.
                if ($isCashierOrder) {
                    NotificationService::toRole(
                        ROLE_KITCHEN,
                        'New Counter Order',
                        "Order {$orderNumber} placed at counter. Total: ₦" . number_format($pricing['grand_total'], 2),
                        NOTIFY_ORDER
                    );
                } else if (!in_array($source, ['online_customer', 'customer'], true) || $paymentStatus === 'paid') {
                    NotificationService::orderReceived($orderNumber, $pricing['grand_total']);
                }

                foreach ($lowStockTriggered as $ls) {
                    NotificationService::lowStockAlert($ls['name'], $ls['qty'], $ls['threshold']);
                }

                AuditService::orderCreated($orderId, $orderNumber);
            } catch (\Throwable $ne) {
                error_log("Post-order notification/audit error: " . $ne->getMessage());
            }

            return [
                'success' => true,
                'message' => 'Order placed successfully',
                'data'    => [
                    'id'                                 => $orderId,
                    'order_id'                           => (string) $orderId,
                    'order_uuid'                         => $orderUuid,
                    'order_number'                       => $orderNumber,
                    'orderNumber'                        => $orderNumber,
                    'subtotal'                           => $pricing['subtotal'],
                    'packaging_quantity'                 => $pricing['packaging_quantity'],
                    'packaging_unit_price'               => $pricing['packaging_unit_price'],
                    'packaging_fee'                      => $pricing['packaging_fee'],
                    'total'                              => $pricing['grand_total'],
                    'total_amount'                       => $pricing['grand_total'],
                    'order_status'                       => $orderStatus,
                    'status'                             => $orderStatus,
                    'payment_status'                     => $paymentStatus,
                    'payment_method'                     => $paymentMethod,
                    'sync_state'                         => $syncState,
                    'queued_for_restaurant_confirmation' => $restaurantOfflineQueue,
                ],
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Update order workflow status with inventory restoration upon cancellation.
     */
    public function updateOrderStatus(int $orderId, string $newStatus, array $authUser): array
    {
        $validStatuses = ['submitted', 'pending', 'accepted', 'preparing', 'ready', 'served', 'completed', 'cancelled', 'rejected'];
        if (!in_array($newStatus, $validStatuses, true)) {
            return ['success' => false, 'message' => "Invalid order status '{$newStatus}'"];
        }

        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $order = OrderRepository::findWithLock($orderId);
            if (!$order) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order not found', 'code' => 404];
            }

            $oldStatus = $order['order_status'];

            if ($oldStatus === 'completed' || $oldStatus === 'cancelled' || $oldStatus === 'rejected') {
                $db->rollBack();
                return [
                    'success' => false,
                    'message' => "Cannot change status of a {$oldStatus} order",
                    'code'    => 400,
                ];
            }

            // Enforce state consistency: cannot complete order without payment
            if ($newStatus === 'completed' && ($order['payment_status'] ?? '') !== 'paid') {
                $db->rollBack();
                return [
                    'success' => false,
                    'message' => 'Cannot complete an order with pending payment. Payment must be recorded first.',
                    'code'    => 400,
                ];
            }

            // Update status
            OrderRepository::updateStatus($orderId, $newStatus);

            // If cancelled or rejected, restore stock
            if ($newStatus === 'cancelled' || $newStatus === 'rejected') {
                $itemsBatch = OrderRepository::getOrderItemsBatch([$orderId]);
                $orderItems = $itemsBatch[$orderId] ?? [];

                foreach ($orderItems as $item) {
                    $mId = (int) $item['menu_item_id'];
                    $qty = (int) $item['quantity'];

                    if ($mId > 0 && $qty > 0) {
                        // Restore menu_items
                        $db->prepare('
                            UPDATE menu_items
                            SET quantity_available = quantity_available + :qty,
                                status = "available"
                            WHERE id = :id AND status != "disabled"
                        ')->execute(['qty' => $qty, 'id' => $mId]);

                        // Restore inventory table
                        $inv = InventoryRepository::findByMenuItemIdForUpdate($mId);
                        if ($inv) {
                            $newInvQty = $inv['quantity'] + $qty;
                            InventoryRepository::updateQuantity($inv['id'], $newInvQty, (int) $authUser['id']);

                            // Log stock movement
                            InventoryRepository::createStockMovement(
                                $inv['id'],
                                'add',
                                $qty,
                                "RESTORE_{$order['order_number']}",
                                (int) $authUser['id']
                            );
                        }
                    }
                }
            }

            if (SyncService::isLocalNode() && !empty($order['order_uuid'])) {
                $parentEventStmt = $db->prepare("
                    SELECT event_id FROM sync_outbox
                    WHERE entity_uuid = :uuid AND operation = 'order.created' AND status != 'synced'
                    LIMIT 1
                ");
                $parentEventStmt->execute(['uuid' => $order['order_uuid']]);
                $depEventId = $parentEventStmt->fetchColumn() ?: null;

                SyncService::enqueueOutboxEvent(
                    $db,
                    'order',
                    (string) $order['order_uuid'],
                    'order.status_updated',
                    [
                        'order_uuid'   => $order['order_uuid'],
                        'order_number' => $order['order_number'],
                        'from_status'  => $oldStatus,
                        'to_status'    => $newStatus,
                        'actor_id'     => (int) $authUser['id'],
                    ],
                    null,
                    $depEventId ? (string) $depEventId : null
                );
            }

            $db->commit();

            try {
                // When order is marked preparing, notify cashier and admin
                if ($newStatus === 'preparing') {
                    $tableInfo = !empty($order['table_number']) ? " ({$order['table_number']})" : "";
                    NotificationService::toRole(
                        ROLE_CASHIER,
                        'Kitchen Started Preparing Order',
                        "Kitchen staff has started preparing Order #{$order['order_number']}{$tableInfo}.",
                        NOTIFY_ORDER
                    );
                    NotificationService::toRole(
                        ROLE_ADMIN,
                        'Kitchen Started Preparing Order',
                        "Kitchen staff has started preparing Order #{$order['order_number']}{$tableInfo}.",
                        NOTIFY_ORDER
                    );
                }

                // When order is marked ready, notify cashier for pickup/delivery handover
                if ($newStatus === 'ready') {
                    $tableInfo = !empty($order['table_number']) ? " ({$order['table_number']})" : "";
                    NotificationService::toRole(
                        ROLE_CASHIER,
                        'Order Ready for Handover',
                        "Order #{$order['order_number']}{$tableInfo} is ready for pickup / fulfillment.",
                        NOTIFY_ORDER
                    );
                    NotificationService::toRole(
                        ROLE_ADMIN,
                        'Order Ready for Handover',
                        "Order #{$order['order_number']}{$tableInfo} is ready for pickup / fulfillment.",
                        NOTIFY_ORDER
                    );
                    if (!empty($order['table_number'])) {
                        NotificationService::tableOrderReady($order['table_number'], $order['order_number']);
                    }
                }

                // Notify customer if associated
                if (!empty($order['customer_id'])) {
                    $statusUpper = strtoupper($newStatus);
                    NotificationService::toUser(
                        (int) $order['customer_id'],
                        'Order Status Updated',
                        "Your order {$order['order_number']} is now {$statusUpper}.",
                        NOTIFY_ORDER
                    );
                }

                AuditService::orderStatusChanged($orderId, $oldStatus, $newStatus);
            } catch (\Throwable $ne) {
                error_log("Post-order status notification error: " . $ne->getMessage());
            }

            return [
                'success' => true,
                'message' => "Order marked as {$newStatus}",
                'data'    => [
                    'order_id'     => $orderId,
                    'order_number' => $order['order_number'],
                    'old_status'   => $oldStatus,
                    'new_status'   => $newStatus,
                ],
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Cashier accepts an incoming order (submitted / pending -> accepted).
     * Only after acceptance does the order move to the Kitchen screen.
     */
    public function acceptOrder(int $orderId, array $authUser): array
    {
        $cashierId = (int) $authUser['id'];
        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $order = OrderRepository::findWithLock($orderId);
            if (!$order) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order not found', 'code' => 404];
            }

            if (!in_array($order['order_status'], ['submitted', 'pending'], true)) {
                $db->rollBack();
                return [
                    'success' => false,
                    'message' => "Order is already {$order['order_status']}",
                    'code'    => 400,
                ];
            }

            OrderRepository::acceptOrder($orderId, $cashierId);
            $db->commit();

            try {
                // Notify Kitchen of newly accepted order with table details if present
                $tableInfo = !empty($order['table_number']) ? " (Table {$order['table_number']})" : "";
                NotificationService::toRole(
                    ROLE_KITCHEN,
                    'New Order Accepted - Prepare Now',
                    "Order #{$order['order_number']}{$tableInfo} has been accepted by cashier and is ready for kitchen preparation.",
                    NOTIFY_ORDER
                );

                // Notify Customer that order has been confirmed
                if (!empty($order['customer_id'])) {
                    NotificationService::toUser(
                        (int) $order['customer_id'],
                        'Order Confirmed',
                        "Your order #{$order['order_number']} has been confirmed by the restaurant and sent to the kitchen.",
                        NOTIFY_ORDER
                    );
                }

                AuditService::log('order.accept', 'order', (string)$orderId, "Accepted order {$order['order_number']}");
            } catch (\Throwable $e) {
                error_log("Post-order accept notification error: " . $e->getMessage());
            }

            return [
                'success' => true,
                'message' => "Order {$order['order_number']} accepted and sent to Kitchen",
                'data'    => [
                    'order_id'     => $orderId,
                    'order_number' => $order['order_number'],
                    'status'       => 'accepted',
                ],
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Cashier rejects an incoming order (submitted / pending -> rejected) with inventory restoration.
     */
    public function rejectOrder(int $orderId, string $reason, array $authUser): array
    {
        $cashierId = (int) $authUser['id'];
        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $order = OrderRepository::findWithLock($orderId);
            if (!$order) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order not found', 'code' => 404];
            }

            if (!in_array($order['order_status'], ['submitted', 'pending'], true)) {
                $db->rollBack();
                return [
                    'success' => false,
                    'message' => "Cannot reject order in status '{$order['order_status']}'",
                    'code'    => 400,
                ];
            }

            OrderRepository::rejectOrder($orderId, $cashierId, $reason);

            // Restore reserved inventory via InventoryService
            $itemsBatch = OrderRepository::getOrderItemsBatch([$orderId]);
            $orderItems = $itemsBatch[$orderId] ?? [];
            InventoryService::restoreStock($orderItems, "REJECT_{$order['order_number']}", $cashierId);

            $db->commit();

            try {
                AuditService::create($cashierId, 'order.reject', 'orders', $orderId, "Rejected order {$order['order_number']}: {$reason}");
            } catch (\Throwable $e) {}

            return [
                'success' => true,
                'message' => "Order {$order['order_number']} has been rejected and inventory restored",
                'data'    => [
                    'order_id'     => $orderId,
                    'order_number' => $order['order_number'],
                    'status'       => 'rejected',
                ],
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Mark order as served to the table or customer.
     */
    public function markServed(int $orderId, array $authUser): array
    {
        $staffId = (int) $authUser['id'];
        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $order = OrderRepository::findWithLock($orderId);
            if (!$order) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order not found', 'code' => 404];
            }

            OrderRepository::markServed($orderId);

            // If already paid, order is completed
            if ($order['payment_status'] === 'paid') {
                OrderRepository::updateStatus($orderId, 'completed');
            }

            $db->commit();

            try {
                AuditService::create($staffId, 'order.served', 'orders', $orderId, "Marked order {$order['order_number']} as served");
            } catch (\Throwable $e) {}

            return [
                'success' => true,
                'message' => "Order {$order['order_number']} marked as served",
                'data'    => [
                    'order_id'     => $orderId,
                    'order_number' => $order['order_number'],
                    'status'       => $order['payment_status'] === 'paid' ? 'completed' : 'served',
                ],
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Record payment for an order (e.g. Pay After Meal via cash, pos, transfer).
     */
    public function recordPayment(int $orderId, string $method, float $amount, array $authUser): array
    {
        if (SyncService::isLocalNode() && strtolower($method) === 'paystack') {
            return [
                'success' => false,
                'message' => 'Paystack verification requires internet connectivity. Please record Cash or wait until online.',
                'code'    => 400,
            ];
        }

        $cashierId = (int) $authUser['id'];
        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $order = OrderRepository::findWithLock($orderId);
            if (!$order) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order not found', 'code' => 404];
            }

            $isOfflineTransferClaim = SyncService::isLocalNode() && strtolower($method) !== 'cash';
            $recordedStatus = $isOfflineTransferClaim ? 'pending' : 'paid';
            $txPaymentStatus = $isOfflineTransferClaim ? 'pending' : 'success';
            $finalAmount = $amount > 0 ? $amount : (float) $order['total'];

            // Create transaction record
            $ref = strtoupper($method) . '_' . bin2hex(random_bytes(6));
            $txUuid = SyncService::uuidV4();
            TransactionRepository::create(
                $orderId,
                $ref,
                $finalAmount,
                $method,
                $txPaymentStatus,
                'cashier',
                $isOfflineTransferClaim ? null : date('Y-m-d H:i:s')
            );

            // Update order payment status
            OrderRepository::updatePaymentStatus($orderId, $recordedStatus, $method);

            // If order was already served and genuinely paid, complete it
            if ($order['order_status'] === 'served' && $recordedStatus === 'paid') {
                OrderRepository::updateStatus($orderId, 'completed');
            }

            if (SyncService::isLocalNode() && !empty($order['order_uuid'])) {
                $parentEventStmt = $db->prepare("
                    SELECT event_id FROM sync_outbox
                    WHERE entity_uuid = :uuid AND operation = 'order.created' AND status != 'synced'
                    LIMIT 1
                ");
                $parentEventStmt->execute(['uuid' => $order['order_uuid']]);
                $depEventId = $parentEventStmt->fetchColumn() ?: null;

                SyncService::enqueueOutboxEvent(
                    $db,
                    'transaction',
                    $txUuid,
                    $recordedStatus === 'paid' ? 'payment.cash_recorded' : 'payment.transfer_claimed',
                    [
                        'order_uuid'            => $order['order_uuid'],
                        'order_number'          => $order['order_number'],
                        'transaction_uuid'      => $txUuid,
                        'transaction_reference' => $ref,
                        'amount'                => $finalAmount,
                        'payment_method'        => $method,
                        'cashier_id'            => $cashierId,
                        'occurred_at'           => gmdate('Y-m-d H:i:s'),
                    ],
                    "payment:{$ref}",
                    $depEventId ? (string) $depEventId : null
                );
            }

            $db->commit();

            try {
                AuditService::create($cashierId, 'order.payment', 'orders', $orderId, "Recorded payment for {$order['order_number']} via {$method} ({$recordedStatus})");
            } catch (\Throwable $e) {}

            return [
                'success' => true,
                'message' => $isOfflineTransferClaim
                    ? "Transfer claim recorded as PENDING verification for order {$order['order_number']}"
                    : "Payment recorded successfully for order {$order['order_number']}",
                'data'    => [
                    'order_id'       => $orderId,
                    'payment_status' => $recordedStatus,
                    'payment_method' => $method,
                    'order_status'   => ($order['order_status'] === 'served' && $recordedStatus === 'paid') ? 'completed' : $order['order_status'],
                ],
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Verify Paystack payment transaction and finalize order.
     */
    public function verifyPayment(string $reference, int $orderId, array $authUser): array
    {
        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $order = OrderRepository::findWithLock($orderId);
            if (!$order) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Associated order not found', 'code' => 404];
            }

            // If already paid, return success idempotently
            if ($order['payment_status'] === 'paid') {
                $db->commit();
                return [
                    'success' => true,
                    'message' => 'Payment already verified',
                    'data'    => [
                        'order_id'       => (string) $orderId,
                        'payment_status' => 'paid',
                        'order_status'   => $order['order_status'],
                    ],
                ];
            }

            // Verify with Paystack API
            $payResult = $this->paystackService->verifyTransaction($reference);
            if (!$payResult['success']) {
                $db->rollBack();
                return [
                    'success' => false,
                    'message' => $payResult['message'],
                    'code'    => 400,
                ];
            }

            // Recalculate expected order grand total independently
            $expectedAmount = PricingService::recalculateExistingOrderExpectedTotal($order);
            $actualAmount = (float) $payResult['amount'];

            if (abs($expectedAmount - $actualAmount) > 0.05) {
                $db->rollBack();
                return [
                    'success' => false,
                    'message' => "Payment amount mismatch. Expected: ₦{$expectedAmount}, Received: ₦{$actualAmount}",
                    'code'    => 400,
                ];
            }

            // Insert or update transaction record (idempotent)
            $existingTx = TransactionRepository::findByReference($reference);
            if ($existingTx) {
                TransactionRepository::updateStatus($reference, 'success', date('Y-m-d H:i:s'));
            } else {
                TransactionRepository::create(
                    $orderId,
                    $reference,
                    $actualAmount,
                    'paystack',
                    'success',
                    'paystack',
                    date('Y-m-d H:i:s')
                );
            }

            // Update order payment status and transition order to 'submitted'
            OrderRepository::updatePaymentStatus($orderId, 'paid', 'paystack');

            // CRITICAL: A verified paid online order enters the cashier's active queue in 'submitted' status!
            // It MUST NOT advance to 'accepted' until reviewed and accepted by the cashier.
            OrderRepository::updateStatus($orderId, 'submitted');

            $db->commit();

            try {
                // Online customer order is now paid and verified: create in-app notification targeted at Cashier (Requirement 10)
                $custDisplayName = $order['customer_name'] ?? 'Customer';
                NotificationService::toRole(
                    ROLE_CASHIER,
                    'New Paid Online Order',
                    "Online order #{$order['order_number']} by {$custDisplayName} has been paid (₦" . number_format($actualAmount, 2) . ") and verified. Ready for cashier review.",
                    NOTIFY_ORDER
                );
                NotificationService::paymentReceived($order['order_number'], $actualAmount, 'paystack');
                AuditService::paymentVerified($orderId, $reference, $actualAmount);
            } catch (\Throwable $ne) {
                error_log("Post-payment notification error: " . $ne->getMessage());
            }

            return [
                'success' => true,
                'message' => 'Payment verified and order submitted to cashier for review',
                'data'    => [
                    'order_id'       => (string) $orderId,
                    'order_number'   => $order['order_number'],
                    'payment_status' => 'paid',
                    'order_status'   => 'submitted',
                    'total'          => $actualAmount,
                ],
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Get single order by ID with permission enforcement.
     */
    public function getOrder(int $orderId, ?array $authUser): ?array
    {
        $order = OrderRepository::findById($orderId);
        if (!$order) {
            return null;
        }

        // Customer can only view their own order
        if ($authUser && ($authUser['role_name'] ?? '') === ROLE_CUSTOMER) {
            if ((int) $order['customer_id'] !== (int) $authUser['id']) {
                return null;
            }
        }

        $itemsBatch = OrderRepository::getOrderItemsBatch([$orderId]);
        $order['items'] = $itemsBatch[$orderId] ?? [];
        $order['transactions'] = TransactionRepository::findByOrderId($orderId);

        return $order;
    }

    /**
     * List paginated orders for staff.
     */
    public function listOrders(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(MAX_PAGE_SIZE, max(1, (int) ($params['per_page'] ?? $params['limit'] ?? 50)));

        $result = OrderRepository::list($page, $perPage, $params);

        if (!empty($result['data'])) {
            $orderIds = array_column($result['data'], 'id');
            $itemsBatch = OrderRepository::getOrderItemsBatch($orderIds);

            foreach ($result['data'] as &$order) {
                $order['items'] = $itemsBatch[$order['id']] ?? [];
            }
        }

        return $result;
    }

    /**
     * List active workflow orders (kitchen & cashier screen).
     */
    public function listActiveOrders(?string $view = null): array
    {
        $orders = OrderRepository::findActiveOrders($view);

        if (!empty($orders)) {
            $orderIds = array_column($orders, 'id');
            $itemsBatch = OrderRepository::getOrderItemsBatch($orderIds);

            foreach ($orders as &$order) {
                $order['items'] = $itemsBatch[$order['id']] ?? [];
            }
        }

        return $orders;
    }

    /**
     * List customer's own order history.
     */
    public function listCustomerOrders(int $customerId, array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(MAX_PAGE_SIZE, max(1, (int) ($params['per_page'] ?? $params['limit'] ?? 30)));

        $result = OrderRepository::findCustomerOrders($customerId, $page, $perPage);

        if (!empty($result['data'])) {
            $orderIds = array_column($result['data'], 'id');
            $itemsBatch = OrderRepository::getOrderItemsBatch($orderIds);

            foreach ($result['data'] as &$order) {
                $order['items'] = $itemsBatch[$order['id']] ?? [];
            }
        }

        return $result;
    }

    /**
     * Delete an order.
     */
    public function deleteOrder(int $orderId, array $authUser): array
    {
        $order = OrderRepository::findById($orderId);
        if (!$order) {
            return ['success' => false, 'message' => 'Order not found', 'code' => 404];
        }

        OrderRepository::delete($orderId);
        AuditService::log('order.deleted', 'order', (string) $orderId, "Deleted order {$order['order_number']}");

        return ['success' => true, 'message' => 'Order deleted successfully'];
    }

    /**
     * List transactions with filters.
     */
    public function listTransactions(array $params): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(MAX_PAGE_SIZE, max(1, (int) ($params['per_page'] ?? $params['limit'] ?? 50)));

        return TransactionRepository::list($page, $perPage, $params);
    }

    /**
     * Single query operational summary for Cashier dashboard counters.
     */
    public function getDashboardSummary(): array
    {
        return OrderRepository::getDashboardSummary();
    }

    /**
     * Edit an existing order (items, quantities, details) with transactional inventory delta reconciliation.
     * Admin / Super Admin only.
     *
     * @param int   $orderId  Order ID
     * @param array $input    New payload (items, customer_name, customer_phone, order_type, delivery_address, notes, edit_reason, packaging_quantity)
     * @param array $authUser Administrator performing the edit
     * @return array
     */
    public function editOrder(int $orderId, array $input, array $authUser): array
    {
        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            // 1. Lock order for update
            $order = OrderRepository::findWithLock($orderId);
            if (!$order) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order not found', 'code' => 404];
            }

            $currentStatus = $order['order_status'];
            if ($currentStatus === 'cancelled' || $currentStatus === 'rejected') {
                $db->rollBack();
                return ['success' => false, 'message' => "Cannot edit an order that has been {$currentStatus}", 'code' => 400];
            }

            $itemsInput = $input['items'] ?? [];
            if (empty($itemsInput) || !is_array($itemsInput)) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order must contain at least one item', 'code' => 400];
            }

            // 2. Load existing order items to compute inventory deltas
            $existingItems = OrderRepository::getOrderItemsBatch([$orderId])[$orderId] ?? [];
            $oldItemMap = [];
            foreach ($existingItems as $oldItem) {
                $mId = (int) ($oldItem['menu_item_id'] ?? 0);
                if ($mId > 0) {
                    $oldItemMap[$mId] = ($oldItemMap[$mId] ?? 0) + (float) $oldItem['quantity'];
                }
            }

            // 3. Process new items and validate menu items & stock
            $newItemMap = [];
            $itemsToProcess = [];
            $totalAmount = 0.00;

            foreach ($itemsInput as $itemInput) {
                $menuItemId = (int) ($itemInput['menu_item_id'] ?? $itemInput['id'] ?? 0);
                $qtyOrdered = (int) ($itemInput['quantity'] ?? 0);

                if ($qtyOrdered <= 0) {
                    continue; // Skip zero quantity items
                }

                if ($menuItemId > 0) {
                    $menuItem = MenuRepository::findByIdForUpdate($menuItemId);
                    if (!$menuItem) {
                        $db->rollBack();
                        return ['success' => false, 'message' => "Menu item not found: ID {$menuItemId}", 'code' => 404];
                    }

                    if ($menuItem['status'] === 'disabled') {
                        $db->rollBack();
                        return ['success' => false, 'message' => "Item '{$menuItem['name']}' is currently disabled", 'code' => 400];
                    }

                    $itemPrice = (float) $menuItem['price'];
                    $itemName = $menuItem['name'];
                    $requiresPackaging = (bool) ($menuItem['requires_packaging'] ?? true);
                    $newItemMap[$menuItemId] = ($newItemMap[$menuItemId] ?? 0) + $qtyOrdered;
                } else {
                    // Custom non-inventory item
                    $itemPrice = (float) ($itemInput['unit_price'] ?? $itemInput['price'] ?? 0);
                    $itemName = Sanitizer::clean($itemInput['item_name'] ?? $itemInput['name'] ?? 'Custom Item');
                    $requiresPackaging = true;
                }

                $itemSubtotal = round($itemPrice * $qtyOrdered, 2);
                $totalAmount += $itemSubtotal;

                $itemsToProcess[] = [
                    'menu_item_id'       => $menuItemId > 0 ? $menuItemId : null,
                    'item_name'          => $itemName,
                    'quantity'           => $qtyOrdered,
                    'unit_price'         => $itemPrice,
                    'subtotal'           => $itemSubtotal,
                    'requires_packaging' => $requiresPackaging,
                    'notes'              => isset($itemInput['notes']) ? Sanitizer::clean($itemInput['notes']) : null,
                ];
            }

            if (empty($itemsToProcess)) {
                $db->rollBack();
                return ['success' => false, 'message' => 'Order must contain at least one valid item with quantity greater than 0', 'code' => 400];
            }

            // 4. Compute stock deltas and verify availability
            $allMenuIds = array_unique(array_merge(array_keys($oldItemMap), array_keys($newItemMap)));
            $toDeduct = [];
            $toRestore = [];

            foreach ($allMenuIds as $mId) {
                $oldQty = $oldItemMap[$mId] ?? 0.0;
                $newQty = $newItemMap[$mId] ?? 0.0;
                $delta = $newQty - $oldQty;

                if ($delta > 0) {
                    $toDeduct[] = [
                        'menu_item_id' => $mId,
                        'quantity'     => $delta,
                    ];
                } elseif ($delta < 0) {
                    $toRestore[] = [
                        'menu_item_id' => $mId,
                        'quantity'     => abs($delta),
                    ];
                }
            }

            // Check availability for increased items
            if (!empty($toDeduct)) {
                $avail = InventoryService::checkAvailability($toDeduct);
                if (!$avail['available']) {
                    $db->rollBack();
                    return [
                        'success' => false,
                        'message' => $avail['errors'][0]['message'] ?? 'Insufficient inventory stock for edited items',
                        'code'    => 400,
                    ];
                }
            }

            // 5. Apply inventory adjustments
            $orderNumber = $order['order_number'];
            $adminId = (int) $authUser['id'];

            if (!empty($toDeduct)) {
                InventoryService::deductStock($toDeduct, "ORDER_EDIT_{$orderNumber}", $adminId);
            }

            if (!empty($toRestore)) {
                InventoryService::restoreStock($toRestore, "ORDER_EDIT_{$orderNumber}", $adminId);
            }

            // 6. Authoritative Pricing Calculation via PricingService
            $orderType = $input['order_type'] ?? $order['order_type'] ?? 'pickup';
            $explicitPackaging = isset($input['packaging_quantity']) ? (int) $input['packaging_quantity'] : null;
            $deliveryFee = isset($input['delivery_fee']) ? (float) $input['delivery_fee'] : (float) ($order['delivery_fee'] ?? 0.00);
            $discountAmount = isset($input['discount_amount']) ? (float) $input['discount_amount'] : (float) ($order['discount_amount'] ?? 0.00);

            $pricing = PricingService::calculateOrderTotals(
                $itemsToProcess,
                $order['source'],
                $explicitPackaging,
                $deliveryFee,
                $discountAmount
            );

            // 7. Update Order Header
            $editReason = !empty($input['edit_reason']) ? Sanitizer::clean($input['edit_reason']) : 'Order items updated by Admin';

            OrderRepository::updateAmendedOrder($orderId, [
                'customer_name'        => Sanitizer::clean($input['customer_name'] ?? $order['customer_name'] ?? ''),
                'customer_phone'       => Sanitizer::clean($input['customer_phone'] ?? $order['customer_phone'] ?? ''),
                'order_type'           => $orderType,
                'subtotal'             => $pricing['subtotal'],
                'packaging_quantity'   => $pricing['packaging_quantity'],
                'packaging_unit_price' => $pricing['packaging_unit_price'],
                'packaging_fee'        => $pricing['packaging_fee'],
                'delivery_fee'         => $pricing['delivery_fee'],
                'discount_amount'      => $pricing['discount_amount'],
                'total'                => $pricing['grand_total'],
                'delivery_address'     => isset($input['delivery_address']) ? Sanitizer::clean($input['delivery_address']) : $order['delivery_address'],
                'notes'                => isset($input['notes']) ? Sanitizer::clean($input['notes']) : $order['notes'],
                'edited_by'            => $adminId,
                'edit_reason'          => $editReason,
                'prev_total'           => (float) $order['total'],
            ]);

            // 8. Replace Order Items
            OrderRepository::replaceOrderItems($orderId, $itemsToProcess);

            // 9. Financial discrepancy calculation
            $previousTotal = (float) $order['total'];
            $newTotal = (float) $pricing['grand_total'];
            $priceDiff = round($newTotal - $previousTotal, 2);

            $db->commit();

            // 10. Notifications & Audit Logs (post-commit)
            try {
                $adminName = $authUser['full_name'] ?? 'Admin';
                
                // Notify cashier who created the order or cashier role
                $notifyMsg = "Order #{$orderNumber} was amended by {$adminName}. Reason: {$editReason}. New Total: ₦" . number_format($newTotal, 2);
                if ($priceDiff > 0) {
                    $notifyMsg .= " (Balance Due: ₦" . number_format($priceDiff, 2) . ")";
                } elseif ($priceDiff < 0) {
                    $notifyMsg .= " (Refund Due: ₦" . number_format(abs($priceDiff), 2) . ")";
                }

                if (!empty($order['cashier_id'])) {
                    NotificationService::toUser((int) $order['cashier_id'], 'Order Edited by Admin', $notifyMsg, NOTIFY_ORDER);
                } else {
                    NotificationService::toRole(ROLE_CASHIER, 'Order Edited by Admin', $notifyMsg, NOTIFY_ORDER);
                }

                // If in kitchen pipeline (accepted or preparing), notify kitchen
                if (in_array($currentStatus, ['accepted', 'preparing'], true)) {
                    NotificationService::toRole(ROLE_KITCHEN, 'Order Items Updated', "Order #{$orderNumber} items were modified by {$adminName}.", NOTIFY_ORDER);
                }

                // Audit log
                AuditService::log(
                    'order.edited',
                    'order',
                    (string) $orderId,
                    "Order #{$orderNumber} edited by {$adminName}. Old Total: ₦{$previousTotal}, New Total: ₦{$newTotal}. Reason: {$editReason}"
                );
            } catch (\Throwable $ne) {
                error_log("Post-order-edit notification error: " . $ne->getMessage());
            }

            // Return updated order
            $freshOrder = OrderRepository::findById($orderId);
            if ($freshOrder) {
                $freshOrder['items'] = OrderRepository::getOrderItemsBatch([$orderId])[$orderId] ?? [];
            }

            return [
                'success' => true,
                'message' => 'Order updated successfully',
                'data'    => [
                    'order'          => $freshOrder,
                    'price_diff'     => $priceDiff,
                    'previous_total' => $previousTotal,
                    'new_total'      => $newTotal,
                ],
            ];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
