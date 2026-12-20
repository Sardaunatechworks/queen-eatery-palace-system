import 'fake-indexeddb/auto';
import { QepLocalDatabase } from '../db/qepDatabase';

const assert = {
  equal<T>(actual: T, expected: T, msg?: string) {
    if (actual !== expected) {
      throw new Error(msg || `Expected ${String(expected)}, got ${String(actual)}`);
    }
  },
  ok(cond: unknown, msg?: string) {
    if (!cond) throw new Error(msg || 'Expected truthy value');
  },
  async rejects(fn: () => Promise<unknown>, pattern: RegExp) {
    let threw = false;
    try {
      await fn();
    } catch (err: any) {
      threw = true;
      if (!pattern.test(String(err?.message || err))) {
        throw new Error(`Expected error matching ${pattern}, got: ${err?.message || err}`);
      }
    }
    if (!threw) throw new Error(`Expected promise to reject matching ${pattern}`);
  },
};
import {
  toKobo,
  fromKobo,
  saveCatalogSnapshot,
  createLocalOrderAtomic,
  updateLocalOrderStatusAtomic,
  recordLocalInventoryMovementAtomic,
  exportLocalBackup,
  importLocalBackup,
} from '../repositories/localRepository';
import {
  saveOfflineStaffSnapshot,
  setOfflineUnlockPin,
  getValidOfflineStaffSession,
  unlockOfflineStaffSession,
  clearOfflineStaffSessions,
} from '../auth/offlineAuth';
import { SyncEngine } from '../sync/syncEngine';

async function runTests() {
  const dbName = `qep_test_db_${Date.now()}`;
  const db = new QepLocalDatabase(dbName);
  await db.open();

  const actor = { id: 101, name: 'Cashier Ada', role: 'cashier' };

  // 1. Money math in integer kobo (no floating-point drift)
  assert.equal(toKobo(1500.55), 150055);
  assert.equal(fromKobo(150055), 1500.55);
  assert.equal(toKobo(0.1) + toKobo(0.2), 30);

  // 2. Seed catalog snapshot
  await saveCatalogSnapshot(
    {
      categories: [{ id: 1, name: 'Rice', sort_order: 1, status: 'active', created_at: '' }],
      menuItems: [
        {
          id: 10,
          name: 'Jollof Rice',
          description: 'Smoky party jollof',
          category_id: 1,
          price: 2500,
          image_path: null,
          quantity_available: 5,
          track_inventory: true,
          requires_packaging: true,
          status: 'available',
          approval_status: 'approved',
          created_by: 1,
          approved_by: null,
          created_at: '',
          updated_at: '',
        },
      ],
      packagingUnitPrice: 300,
    },
    db
  );

  // 3. Reject Paystack offline
  await assert.rejects(
    () =>
      createLocalOrderAtomic(
        {
          items: [{ menu_item_id: 10, quantity: 1 }],
          payment_method: 'paystack',
          order_type: 'pickup',
        },
        actor,
        db
      ),
    /Paystack/i
  );

  // 4. Atomic rollback on insufficient stock (no partial order or outbox event)
  await assert.rejects(
    () =>
      createLocalOrderAtomic(
        {
          items: [{ menu_item_id: 10, quantity: 99 }],
          payment_method: 'cash',
          order_type: 'walk_in',
        },
        actor,
        db
      ),
    /Insufficient local stock/i
  );
  assert.equal(await db.orders.count(), 0);
  assert.equal(await db.outbox.count(), 0);

  // 5. Atomic order + stock deduction + payment + outbox write
  const idemToken = 'test-order-idem-001';
  const { order, outboxEvent } = await createLocalOrderAtomic(
    {
      items: [{ menu_item_id: 10, quantity: 2 }],
      payment_method: 'cash',
      order_type: 'takeaway',
      customer_name: 'Walk-in Guest',
      idempotency_token: idemToken,
    },
    actor,
    db
  );

  assert.ok(order.orderNumber.startsWith('QEPL-'));
  assert.equal(order.paymentStatus, 'paid');
  assert.equal(order.totalKobo, toKobo(2500 * 2 + 300 * 2)); // 5600 NGN = 560000 kobo
  assert.equal(outboxEvent.operation, 'order.created');
  assert.equal(outboxEvent.status, 'pending');

  const updatedMenu = await db.menuItems.get(10);
  assert.equal(updatedMenu?.quantity_available, 3);
  assert.equal(await db.stockMovements.count(), 1);
  assert.equal(await db.payments.count(), 1);

  // 6. Duplicate idempotency token returns existing order without double-deducting stock
  const dup = await createLocalOrderAtomic(
    {
      items: [{ menu_item_id: 10, quantity: 2 }],
      payment_method: 'cash',
      order_type: 'takeaway',
      idempotency_token: idemToken,
    },
    actor,
    db
  );
  assert.equal(dup.order.uuid, order.uuid);
  assert.equal((await db.menuItems.get(10))?.quantity_available, 3);
  assert.equal(await db.orders.count(), 1);

  // 7. Dependency ordering: status update depends on pending order.created eventId
  const statusEvt = await updateLocalOrderStatusAtomic(order.uuid, 'preparing', actor, db);
  assert.equal(statusEvt.operation, 'order.status_updated');
  assert.equal(statusEvt.dependsOnEventId, outboxEvent.eventId);

  // 8. Inventory movement atomic write
  const invEvt = await recordLocalInventoryMovementAtomic(10, 'stock_in', 7, 'Restock', actor, db);
  assert.equal(invEvt.operation, 'inventory.movement_recorded');
  assert.equal((await db.menuItems.get(10))?.quantity_available, 10);

  // 9. Persistence across database close & reopen
  db.close();
  const dbReopened = new QepLocalDatabase(dbName);
  await dbReopened.open();
  assert.equal(await dbReopened.orders.count(), 1);
  assert.equal(await dbReopened.outbox.count(), 3);

  // 10. Backup export & restore into a fresh database
  const backupJson = await exportLocalBackup(dbReopened);
  const restoreDbName = `qep_restore_db_${Date.now()}`;
  const restoreDb = new QepLocalDatabase(restoreDbName);
  await restoreDb.open();
  const summary = await importLocalBackup(backupJson, restoreDb);
  assert.equal(summary.ordersRestored, 1);
  assert.equal(summary.outboxRestored, 3);
  assert.equal(await restoreDb.orders.count(), 1);

  // 11. Offline authentication: 72h bounded window, salted PIN verification, expiry & clear
  await saveOfflineStaffSnapshot(
    {
      uid: '101',
      name: 'Cashier Ada',
      email: 'ada@queenspalaceeatery.com',
      phone: '',
      role: 'cashier',
      roleDisplay: 'Cashier',
      status: 'active',
      permissions: { create_order: true },
    },
    dbReopened
  );
  await setOfflineUnlockPin('101', '4829', dbReopened);

  await assert.rejects(
    () => unlockOfflineStaffSession('ada@queenspalaceeatery.com', '0000', Date.now(), dbReopened),
    /Invalid/i
  );
  const unlocked = await unlockOfflineStaffSession('ada@queenspalaceeatery.com', '4829', Date.now(), dbReopened);
  assert.equal(unlocked.uid, '101');
  assert.equal(unlocked.role, 'cashier');

  // Force expiry
  await dbReopened.staffSessions.update('101', { expiresAt: new Date(Date.now() - 1000).toISOString() });
  const expired = await getValidOfflineStaffSession('ada@queenspalaceeatery.com', Date.now(), dbReopened);
  assert.equal(expired, null);

  await clearOfflineStaffSessions(dbReopened);
  assert.equal(await dbReopened.staffSessions.count(), 0);

  // 12. SyncEngine instantiation & pending count check
  const engine = new SyncEngine();
  assert.equal(await engine.getPendingCount(dbReopened), 3);

  dbReopened.close();
  restoreDb.close();
  await dbReopened.delete();
  await restoreDb.delete();

  console.log('ALL 12 OFFLINE RESILIENCE TESTS PASSED');
}

runTests().catch((err) => {
  console.error('TEST FAILURE:', err);
  throw err;
});
