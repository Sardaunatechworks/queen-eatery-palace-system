/**
 * Local-First Repository & Transactional Outbox Layer (Dexie.js / IndexedDB)
 *
 * Enforces:
 * - Integer minor units (kobo = Naira * 100) for all financial totals (no float drift)
 * - Atomic IndexedDB transactions combining business mutations + outbox event writes
 * - Preserves existing pricing, packaging, inventory, and payment safety rules
 */

import {
  qepDb,
  type QepLocalDatabase,
  type LocalCategory,
  type LocalMenuItem,
  type LocalInventoryItem,
  type LocalOrder,
  type LocalOrderItemSnapshot,
  type LocalOutboxEvent,
} from '../db/qepDatabase';
import { generateUuidV4 } from '../lib/connectivityManager';
import type { Category, MenuItem, Order } from '../types';

export function toKobo(naira: number): number {
  return Math.round((Number(naira) || 0) * 100);
}

export function fromKobo(kobo: number): number {
  return Math.round(kobo) / 100;
}

export interface LocalOrderCreateInput {
  items: Array<{
    menu_item_id: number;
    item_name?: string;
    quantity: number;
    unit_price?: number;
    requires_packaging?: boolean;
    notes?: string;
  }>;
  customer_name?: string;
  customer_phone?: string;
  order_type?: 'pickup' | 'delivery' | 'walk_in' | 'dine_in' | 'takeaway';
  payment_method?: 'cash' | 'pos' | 'transfer' | 'bank_transfer' | 'paystack';
  packaging_quantity?: number;
  delivery_fee?: number;
  discount_amount?: number;
  delivery_address?: string;
  notes?: string;
  source?: 'cashier' | 'customer' | 'online_customer';
  idempotency_token?: string;
}

export interface LocalActor {
  id: number;
  name: string;
  role: string;
}

export async function generateNextLocalOrderNumber(db: QepLocalDatabase = qepDb): Promise<string> {
  const datePart = new Date().toISOString().slice(0, 10).replace(/-/g, '');
  const prefix = `QEPL-${datePart}-`;
  const existing = await db.orders.where('orderNumber').startsWith(prefix).count();
  return `${prefix}${String(existing + 1).padStart(4, '0')}`;
}

/**
 * Save reference catalog snapshot from Cloud into IndexedDB atomically.
 */
export async function saveCatalogSnapshot(
  params: {
    categories?: Category[];
    menuItems?: MenuItem[];
    inventoryItems?: Array<{ id: number; menu_item_id: number; item_name?: string; quantity: number; low_stock_threshold: number }>;
    packagingUnitPrice?: number;
  },
  db: QepLocalDatabase = qepDb
): Promise<void> {
  const now = new Date().toISOString();
  await db.transaction('rw', [db.categories, db.menuItems, db.inventoryItems, db.settings], async () => {
    if (Array.isArray(params.categories) && params.categories.length > 0) {
      const cats: LocalCategory[] = params.categories.map((c) => ({
        id: Number(c.id),
        name: c.name,
        sort_order: Number(c.sort_order ?? 0),
        status: c.status || 'active',
        updated_at: now,
      }));
      await db.categories.bulkPut(cats);
    }

    if (Array.isArray(params.menuItems) && params.menuItems.length > 0) {
      const items: LocalMenuItem[] = params.menuItems.map((m) => ({
        id: Number(m.id),
        name: m.name,
        description: m.description ?? null,
        category_id: m.category_id ? Number(m.category_id) : null,
        category_name: m.category_name ?? null,
        price: Number(m.price),
        price_kobo: toKobo(Number(m.price)),
        image_path: m.image_path ?? m.image ?? null,
        quantity_available: Number(m.quantity_available ?? m.stockQuantity ?? 0),
        track_inventory: m.track_inventory !== false,
        requires_packaging: m.requires_packaging !== false,
        status: m.status || 'available',
        approval_status: m.approval_status || 'approved',
        updated_at: m.updated_at || now,
      }));
      await db.menuItems.bulkPut(items);
    }

    if (Array.isArray(params.inventoryItems) && params.inventoryItems.length > 0) {
      const inv: LocalInventoryItem[] = params.inventoryItems.map((i) => ({
        id: Number(i.id),
        menu_item_id: Number(i.menu_item_id),
        item_name: i.item_name,
        quantity: Number(i.quantity),
        low_stock_threshold: Number(i.low_stock_threshold ?? 5),
        updated_at: now,
      }));
      await db.inventoryItems.bulkPut(inv);
    }

    if (typeof params.packagingUnitPrice === 'number') {
      await db.settings.put({
        key: 'takeaway_pack_price',
        value: params.packagingUnitPrice,
        updatedAt: now,
      });
    }
  });
}

export async function getLocalMenuItems(db: QepLocalDatabase = qepDb): Promise<MenuItem[]> {
  const rows = await db.menuItems.toArray();
  return rows.map((r) => ({
    id: r.id,
    name: r.name,
    description: r.description ?? null,
    category_id: r.category_id ?? null,
    category_name: r.category_name ?? undefined,
    price: fromKobo(r.price_kobo),
    image_path: r.image_path ?? null,
    quantity_available: r.quantity_available,
    track_inventory: r.track_inventory,
    requires_packaging: r.requires_packaging,
    status: r.status as MenuItem['status'],
    approval_status: r.approval_status as MenuItem['approval_status'],
    created_by: 0,
    approved_by: null,
    created_at: r.updated_at || '',
    updated_at: r.updated_at || '',
  }));
}

export async function getLocalCategories(db: QepLocalDatabase = qepDb): Promise<Category[]> {
  const rows = await db.categories.orderBy('sort_order').toArray();
  return rows.map((r) => ({
    id: r.id,
    name: r.name,
    sort_order: r.sort_order,
    status: (r.status === 'disabled' ? 'disabled' : 'active') as Category['status'],
    created_at: r.updated_at || '',
  }));
}

export async function getLocalPackPrice(db: QepLocalDatabase = qepDb): Promise<number> {
  const row = await db.settings.get('takeaway_pack_price');
  return typeof row?.value === 'number' ? row.value : 300;
}

/**
 * Create an order locally in ONE atomic IndexedDB transaction:
 * - Validates item sellability & stock against synced local menu
 * - Calculates totals in integer kobo (no float rounding bugs)
 * - Deducts local stock & records immutable stock movements
 * - Records payment (`paid` for Cash, `pending` for Transfer; Paystack rejected offline)
 * - Writes `order.created` event to `db.outbox` in the exact same transaction
 */
export async function createLocalOrderAtomic(
  input: LocalOrderCreateInput,
  actor: LocalActor,
  db: QepLocalDatabase = qepDb
): Promise<{ order: LocalOrder; outboxEvent: LocalOutboxEvent }> {
  const paymentMethod = String(input.payment_method || 'cash').toLowerCase();
  if (paymentMethod === 'paystack') {
    throw new Error('Online Paystack checkout requires internet connectivity. Use Cash or wait for Cloud recovery.');
  }

  if (!Array.isArray(input.items) || input.items.length === 0) {
    throw new Error('Order must contain at least one item.');
  }

  const idemKey = input.idempotency_token || generateUuidV4();
  const existingOutbox = await db.outbox.where('idempotencyKey').equals(`order.created:${idemKey}`).first();
  if (existingOutbox) {
    const existingOrder = await db.orders.get(existingOutbox.entityUuid);
    if (existingOrder) {
      return { order: existingOrder, outboxEvent: existingOutbox };
    }
  }

  const orderUuid = generateUuidV4();
  const eventId = generateUuidV4();
  const nowIso = new Date().toISOString();
  const nowSql = nowIso.slice(0, 19).replace('T', ' ');

  return db.transaction(
    'rw',
    [db.orders, db.menuItems, db.inventoryItems, db.stockMovements, db.payments, db.outbox, db.auditEvents, db.settings],
    async () => {
      const orderNumber = await generateNextLocalOrderNumber(db);
      const packPriceNaira = await getLocalPackPrice(db);
      const packUnitKobo = toKobo(packPriceNaira);

      let subtotalKobo = 0;
      let defaultPackQty = 0;
      const itemSnapshots: LocalOrderItemSnapshot[] = [];

      for (const rawItem of input.items) {
        const menuId = Number(rawItem.menu_item_id);
        const qty = Math.max(1, Math.floor(Number(rawItem.quantity || 1)));
        const localMenu = await db.menuItems.get(menuId);

        if (localMenu) {
          if (localMenu.status === 'disabled') {
            throw new Error(`Item '${localMenu.name}' is currently unavailable.`);
          }
          if (localMenu.track_inventory !== false && localMenu.quantity_available < qty) {
            throw new Error(
              `Insufficient local stock for '${localMenu.name}'. Available: ${localMenu.quantity_available}, requested: ${qty}.`
            );
          }

          const newQty = localMenu.track_inventory !== false ? Math.max(0, localMenu.quantity_available - qty) : localMenu.quantity_available;
          if (localMenu.track_inventory !== false) {
            await db.menuItems.update(menuId, {
              quantity_available: newQty,
              status: newQty <= 0 ? 'out_of_stock' : localMenu.status,
              updated_at: nowIso,
            });
            const inv = await db.inventoryItems.where('menu_item_id').equals(menuId).first();
            if (inv) {
              await db.inventoryItems.update(inv.id, { quantity: newQty, updated_at: nowIso });
            }
          }
        }

        const unitPriceNaira = localMenu ? fromKobo(localMenu.price_kobo) : Number(rawItem.unit_price || 0);
        const unitPriceKobo = toKobo(unitPriceNaira);
        const lineSubKobo = unitPriceKobo * qty;
        const requiresPkg = localMenu ? localMenu.requires_packaging !== false : rawItem.requires_packaging !== false;
        const movementUuid = generateUuidV4();

        subtotalKobo += lineSubKobo;
        if (requiresPkg) {
          defaultPackQty += qty;
        }

        if (localMenu?.track_inventory !== false) {
          await db.stockMovements.put({
            movementUuid,
            menuItemId: menuId,
            itemName: localMenu?.name || rawItem.item_name || `Item #${menuId}`,
            movementType: 'deduction',
            quantity: qty,
            referenceId: `ORDER_${orderNumber}`,
            notes: 'Local offline order deduction',
            createdBy: actor.id,
            createdAt: nowIso,
            syncStatus: 'pending',
          });
        }

        itemSnapshots.push({
          menu_item_id: menuId,
          item_name: localMenu?.name || rawItem.item_name || `Item #${menuId}`,
          quantity: qty,
          unit_price: fromKobo(unitPriceKobo),
          unit_price_kobo: unitPriceKobo,
          subtotal: fromKobo(lineSubKobo),
          subtotal_kobo: lineSubKobo,
          requires_packaging: requiresPkg,
          notes: rawItem.notes || null,
          movement_uuid: movementUuid,
        });
      }

      const source = input.source || 'cashier';
      const orderType = input.order_type || 'pickup';
      const packagingQty =
        typeof input.packaging_quantity === 'number'
          ? Math.max(0, Math.floor(input.packaging_quantity))
          : orderType === 'dine_in' || orderType === 'walk_in'
          ? 0
          : defaultPackQty;
      const packagingFeeKobo = packagingQty * packUnitKobo;
      const deliveryFeeKobo = orderType === 'delivery' ? toKobo(Number(input.delivery_fee || 0)) : 0;
      const discountKobo = toKobo(Number(input.discount_amount || 0));
      const totalKobo = Math.max(0, subtotalKobo + packagingFeeKobo + deliveryFeeKobo - discountKobo);

      // Payment safety: only Cash is settled locally; offline bank transfers remain pending verification
      const isCashPaid = paymentMethod === 'cash';
      const paymentStatus: 'paid' | 'pending' = isCashPaid ? 'paid' : 'pending';
      const orderStatus = 'accepted';

      const orderRecord: LocalOrder = {
        uuid: orderUuid,
        cloudId: null,
        orderNumber,
        cashierId: actor.id,
        customerName: (input.customer_name || 'Counter Customer').trim(),
        customerPhone: input.customer_phone || null,
        source,
        orderType,
        subtotalKobo,
        packagingQty,
        packagingUnitPriceKobo: packUnitKobo,
        packagingFeeKobo,
        deliveryFeeKobo,
        discountAmountKobo: discountKobo,
        totalKobo,
        orderStatus,
        paymentStatus,
        paymentMethod,
        deliveryAddress: input.delivery_address || null,
        notes: input.notes || null,
        items: itemSnapshots,
        syncStatus: 'pending',
        createdAt: nowIso,
        updatedAt: nowIso,
      };

      await db.orders.put(orderRecord);

      let txSnapshot: Record<string, any> | null = null;
      if (isCashPaid) {
        const paymentUuid = generateUuidV4();
        const payRef = `CASH_LOCAL_${orderUuid.slice(0, 8).toUpperCase()}`;
        await db.payments.put({
          paymentUuid,
          orderUuid,
          orderNumber,
          reference: payRef,
          method: 'cash',
          amountKobo: totalKobo,
          paymentStatus: 'paid',
          verificationState: 'local_recorded',
          cashierId: actor.id,
          syncStatus: 'pending',
          createdAt: nowIso,
        });
        txSnapshot = {
          transaction_uuid: paymentUuid,
          transaction_reference: payRef,
          amount: fromKobo(totalKobo),
          payment_method: 'cash',
          created_at: nowSql,
        };
      }

      const outboxEvent: LocalOutboxEvent = {
        eventId,
        entityType: 'order',
        entityUuid: orderUuid,
        operation: 'order.created',
        idempotencyKey: `order.created:${idemKey}`,
        dependsOnEventId: null,
        payload: {
          order_uuid: orderUuid,
          order_number: orderNumber,
          cashier_id: actor.id,
          customer_name: orderRecord.customerName,
          customer_phone: orderRecord.customerPhone || '',
          source,
          order_type: orderType,
          subtotal: fromKobo(subtotalKobo),
          packaging_quantity: packagingQty,
          packaging_unit_price: fromKobo(packUnitKobo),
          packaging_fee: fromKobo(packagingFeeKobo),
          delivery_fee: fromKobo(deliveryFeeKobo),
          discount_amount: fromKobo(discountKobo),
          total: fromKobo(totalKobo),
          payment_status: paymentStatus,
          payment_method: paymentMethod,
          order_status: orderStatus,
          delivery_address: orderRecord.deliveryAddress,
          notes: orderRecord.notes,
          idempotency_token: idemKey,
          created_at: nowSql,
          items: itemSnapshots,
          transaction: txSnapshot,
        },
        status: 'pending',
        attemptCount: 0,
        createdAt: nowIso,
      };

      const seq = await db.outbox.add(outboxEvent);
      outboxEvent.seq = seq;

      await db.auditEvents.put({
        eventUuid: generateUuidV4(),
        action: 'order.created_offline',
        entityType: 'order',
        entityId: orderUuid,
        details: `Created local order ${orderNumber} (${paymentMethod}) total ₦${fromKobo(totalKobo).toFixed(2)}`,
        actorId: actor.id,
        createdAt: nowIso,
        syncStatus: 'pending',
      });

      return { order: orderRecord, outboxEvent };
    }
  );
}

/**
 * Update a local order's status atomically + enqueue `order.status_updated` (ordered after parent `order.created`).
 */
export async function updateLocalOrderStatusAtomic(
  orderUuidOrNumber: string,
  newStatus: string,
  actor: LocalActor,
  db: QepLocalDatabase = qepDb
): Promise<LocalOutboxEvent> {
  const nowIso = new Date().toISOString();
  return db.transaction('rw', [db.orders, db.outbox, db.auditEvents], async () => {
    let order = await db.orders.get(orderUuidOrNumber);
    if (!order) {
      order = await db.orders.where('orderNumber').equals(orderUuidOrNumber).first();
    }
    if (!order) {
      throw new Error(`Order '${orderUuidOrNumber}' not found in local IndexedDB.`);
    }

    const oldStatus = order.orderStatus;
    await db.orders.update(order.uuid, {
      orderStatus: newStatus,
      updatedAt: nowIso,
      syncStatus: 'pending',
    });

    const parentCreate = await db.outbox
      .where('entityUuid')
      .equals(order.uuid)
      .filter((e) => e.operation === 'order.created' && e.status !== 'synced')
      .first();

    const eventId = generateUuidV4();
    const outboxEvent: LocalOutboxEvent = {
      eventId,
      entityType: 'order',
      entityUuid: order.uuid,
      operation: 'order.status_updated',
      idempotencyKey: `order.status_updated:${order.uuid}:${newStatus}:${eventId}`,
      dependsOnEventId: parentCreate?.eventId ?? null,
      payload: {
        order_uuid: order.uuid,
        order_number: order.orderNumber,
        from_status: oldStatus,
        to_status: newStatus,
        actor_id: actor.id,
      },
      status: 'pending',
      attemptCount: 0,
      createdAt: nowIso,
    };

    const seq = await db.outbox.add(outboxEvent);
    outboxEvent.seq = seq;

    await db.auditEvents.put({
      eventUuid: generateUuidV4(),
      action: 'order.status_updated_offline',
      entityType: 'order',
      entityId: order.uuid,
      details: `Order ${order.orderNumber}: ${oldStatus} -> ${newStatus}`,
      actorId: actor.id,
      createdAt: nowIso,
      syncStatus: 'pending',
    });

    return outboxEvent;
  });
}

/**
 * Record an inventory adjustment locally (Admin offline workflow) and enqueue to outbox.
 */
export async function recordLocalInventoryMovementAtomic(
  menuItemId: number,
  movementType: 'stock_in' | 'wastage' | 'damaged' | 'deduction' | 'add' | 'adjustment',
  quantity: number,
  notes: string,
  actor: LocalActor,
  db: QepLocalDatabase = qepDb
): Promise<LocalOutboxEvent> {
  const qty = Math.max(1, Math.floor(Number(quantity)));
  const nowIso = new Date().toISOString();
  const movementUuid = generateUuidV4();
  const eventId = generateUuidV4();
  const isAddition = movementType === 'add' || movementType === 'stock_in';

  return db.transaction('rw', [db.menuItems, db.inventoryItems, db.stockMovements, db.outbox, db.auditEvents], async () => {
    const item = await db.menuItems.get(menuItemId);
    if (!item) {
      throw new Error(`Menu item #${menuItemId} not found locally.`);
    }

    const nextQty = isAddition ? item.quantity_available + qty : Math.max(0, item.quantity_available - qty);
    await db.menuItems.update(menuItemId, {
      quantity_available: nextQty,
      status: nextQty <= 0 ? 'out_of_stock' : 'available',
      updated_at: nowIso,
    });

    const inv = await db.inventoryItems.where('menu_item_id').equals(menuItemId).first();
    if (inv) {
      await db.inventoryItems.update(inv.id, { quantity: nextQty, updated_at: nowIso });
    }

    await db.stockMovements.put({
      movementUuid,
      menuItemId,
      itemName: item.name,
      movementType,
      quantity: qty,
      referenceId: `LOCAL_ADJ_${movementUuid.slice(0, 8).toUpperCase()}`,
      notes,
      createdBy: actor.id,
      createdAt: nowIso,
      syncStatus: 'pending',
    });

    const outboxEvent: LocalOutboxEvent = {
      eventId,
      entityType: 'inventory',
      entityUuid: movementUuid,
      operation: 'inventory.movement_recorded',
      idempotencyKey: `inventory.movement:${movementUuid}`,
      dependsOnEventId: null,
      payload: {
        menu_item_id: menuItemId,
        movement_type: isAddition ? 'stock_in' : movementType,
        quantity: qty,
        notes,
        created_by: actor.id,
        reference_id: `LOCAL_ADJ_${movementUuid.slice(0, 8).toUpperCase()}`,
      },
      status: 'pending',
      attemptCount: 0,
      createdAt: nowIso,
    };

    const seq = await db.outbox.add(outboxEvent);
    outboxEvent.seq = seq;

    return outboxEvent;
  });
}

/**
 * Convert a LocalOrder to the frontend `Order` shape for seamless UI & receipt printing.
 */
export function localOrderToUiOrder(lo: LocalOrder): Order {
  return {
    id: (lo.cloudId ?? lo.orderNumber) as any,
    order_number: lo.orderNumber,
    orderId: lo.orderNumber,
    customer_id: lo.customerId ?? null,
    cashier_id: lo.cashierId ?? null,
    customer_name: lo.customerName,
    customerName: lo.customerName,
    customer_phone: lo.customerPhone ?? null,
    source: lo.source as any,
    order_type: lo.orderType as any,
    deliveryType: lo.orderType,
    subtotal: fromKobo(lo.subtotalKobo),
    packaging_quantity: lo.packagingQty,
    packaging_unit_price: fromKobo(lo.packagingUnitPriceKobo),
    packaging_fee: fromKobo(lo.packagingFeeKobo),
    delivery_fee: fromKobo(lo.deliveryFeeKobo),
    discount_amount: fromKobo(lo.discountAmountKobo),
    total: fromKobo(lo.totalKobo),
    total_amount: fromKobo(lo.totalKobo),
    payment_status: lo.paymentStatus as any,
    paymentStatus: lo.paymentStatus,
    payment_method: lo.paymentMethod as any,
    order_status: lo.orderStatus as any,
    status: lo.orderStatus,
    delivery_address: lo.deliveryAddress ?? null,
    notes: lo.notes ?? null,
    items: lo.items.map((it, idx) => ({
      id: idx + 1,
      order_id: Number(lo.cloudId || 0),
      menu_item_id: it.menu_item_id,
      item_name: it.item_name,
      quantity: it.quantity,
      unit_price: it.unit_price,
      subtotal: it.subtotal,
      notes: it.notes ?? null,
    })),
    created_at: lo.createdAt,
    updated_at: lo.updatedAt,
    createdAt: {
      toDate: () => new Date(lo.createdAt),
      toMillis: () => new Date(lo.createdAt).getTime(),
    },
  };
}

/**
 * Export local IndexedDB business data & outbox for backup (never includes auth tokens or secrets).
 */
export async function exportLocalBackup(db: QepLocalDatabase = qepDb): Promise<string> {
  const [categories, menuItems, inventoryItems, stockMovements, orders, payments, outbox, conflicts, settings] =
    await Promise.all([
      db.categories.toArray(),
      db.menuItems.toArray(),
      db.inventoryItems.toArray(),
      db.stockMovements.toArray(),
      db.orders.toArray(),
      db.payments.toArray(),
      db.outbox.toArray(),
      db.conflicts.toArray(),
      db.settings.toArray(),
    ]);

  return JSON.stringify(
    {
      schema_version: 1,
      exported_at: new Date().toISOString(),
      source: 'QueensPalaceOfflineDB',
      data: { categories, menuItems, inventoryItems, stockMovements, orders, payments, outbox, conflicts, settings },
    },
    null,
    2
  );
}

/**
 * Restore a previously exported local backup JSON into IndexedDB safely (upsert without wiping unexported data).
 */
export async function importLocalBackup(
  jsonText: string,
  db: QepLocalDatabase = qepDb
): Promise<{ ordersRestored: number; outboxRestored: number }> {
  const parsed = JSON.parse(jsonText);
  if (!parsed || parsed.source !== 'QueensPalaceOfflineDB' || !parsed.data) {
    throw new Error('Invalid Queen\'s Palace offline backup file.');
  }

  const d = parsed.data;
  await db.transaction(
    'rw',
    [db.categories, db.menuItems, db.inventoryItems, db.stockMovements, db.orders, db.payments, db.outbox, db.conflicts, db.settings],
    async () => {
      if (Array.isArray(d.categories)) await db.categories.bulkPut(d.categories);
      if (Array.isArray(d.menuItems)) await db.menuItems.bulkPut(d.menuItems);
      if (Array.isArray(d.inventoryItems)) await db.inventoryItems.bulkPut(d.inventoryItems);
      if (Array.isArray(d.stockMovements)) await db.stockMovements.bulkPut(d.stockMovements);
      if (Array.isArray(d.orders)) await db.orders.bulkPut(d.orders);
      if (Array.isArray(d.payments)) await db.payments.bulkPut(d.payments);
      if (Array.isArray(d.conflicts)) await db.conflicts.bulkPut(d.conflicts);
      if (Array.isArray(d.settings)) await db.settings.bulkPut(d.settings);
      if (Array.isArray(d.outbox)) {
        for (const ev of d.outbox as LocalOutboxEvent[]) {
          const exists = await db.outbox.where('eventId').equals(ev.eventId).first();
          if (!exists) {
            const { seq: _drop, ...withoutSeq } = ev;
            await db.outbox.add(withoutSeq);
          }
        }
      }
    }
  );

  return {
    ordersRestored: Array.isArray(d.orders) ? d.orders.length : 0,
    outboxRestored: Array.isArray(d.outbox) ? d.outbox.length : 0,
  };
}
