/**
 * Queen's Palace Eatery & Event Hall - IndexedDB Schema (Dexie.js)
 *
 * Local-first browser database for the single Windows 11 POS/Admin workstation.
 * Uses explicit versioned migrations and never silently deletes local data.
 */

import Dexie, { type Table } from 'dexie';

export type SyncStatus =
  | 'pending'
  | 'processing'
  | 'synced'
  | 'retrying'
  | 'conflict'
  | 'failed';

export interface LocalCategory {
  id: number;
  name: string;
  sort_order: number;
  status: string;
  updated_at?: string;
}

export interface LocalMenuItem {
  id: number;
  name: string;
  description?: string | null;
  category_id?: number | null;
  category_name?: string | null;
  price: number;
  price_kobo: number;
  image_path?: string | null;
  quantity_available: number;
  track_inventory?: boolean;
  requires_packaging?: boolean;
  status: string;
  approval_status: string;
  updated_at?: string;
}

export interface LocalInventoryItem {
  id: number;
  menu_item_id: number;
  item_name?: string;
  quantity: number;
  low_stock_threshold: number;
  updated_at?: string;
}

export interface LocalStockMovement {
  movementUuid: string;
  menuItemId: number;
  itemName: string;
  movementType: string;
  quantity: number;
  referenceId: string;
  notes?: string | null;
  createdBy: number;
  createdAt: string;
  syncStatus: SyncStatus;
}

export interface LocalRestaurantTable {
  id: number;
  table_number: string;
  name?: string | null;
  status: string;
  qr_enabled: boolean;
  current_state?: string;
}

export interface LocalSetting {
  key: string;
  value: unknown;
  updatedAt: string;
}

export interface LocalOrderItemSnapshot {
  menu_item_id: number;
  item_name: string;
  quantity: number;
  unit_price: number;
  unit_price_kobo: number;
  subtotal: number;
  subtotal_kobo: number;
  requires_packaging: boolean;
  notes?: string | null;
  movement_uuid?: string;
}

export interface LocalOrder {
  uuid: string;
  cloudId?: number | null;
  orderNumber: string;
  customerId?: number | null;
  cashierId?: number | null;
  customerName: string;
  customerPhone?: string | null;
  source: string;
  orderType: string;
  tableId?: number | null;
  tableNumber?: string | null;
  subtotalKobo: number;
  packagingQty: number;
  packagingUnitPriceKobo: number;
  packagingFeeKobo: number;
  deliveryFeeKobo: number;
  discountAmountKobo: number;
  totalKobo: number;
  orderStatus: string;
  paymentStatus: string;
  paymentMethod: string;
  deliveryAddress?: string | null;
  notes?: string | null;
  items: LocalOrderItemSnapshot[];
  syncStatus: SyncStatus;
  createdAt: string;
  updatedAt: string;
  raw?: Record<string, any>;
}

export interface LocalPayment {
  paymentUuid: string;
  orderUuid: string;
  orderCloudId?: number | null;
  orderNumber: string;
  reference: string;
  method: string;
  amountKobo: number;
  paymentStatus: 'paid' | 'pending' | 'failed';
  verificationState: 'verified' | 'local_recorded' | 'pending_provider_verify';
  cashierId: number;
  syncStatus: SyncStatus;
  createdAt: string;
}

export interface LocalOutboxEvent {
  seq?: number;
  eventId: string;
  entityType: 'order' | 'payment' | 'inventory' | 'audit';
  entityUuid: string;
  operation: string;
  idempotencyKey: string;
  dependsOnEventId?: string | null;
  payload: Record<string, any>;
  status: SyncStatus;
  attemptCount: number;
  nextRetryAt?: string | null;
  lastError?: string | null;
  ackedAt?: string | null;
  createdAt: string;
}

export interface LocalConflictRecord {
  id?: number;
  eventId: string;
  entityType: string;
  entityUuid: string;
  conflictType: string;
  localSnapshot: Record<string, any>;
  cloudSnapshot?: Record<string, any> | null;
  resolutionStatus: 'open' | 'resolved';
  createdAt: string;
}

export interface LocalStaffSession {
  userId: string;
  email: string;
  name: string;
  role: string;
  roleDisplay?: string;
  status: string;
  permissions: Record<string, boolean>;
  pinSalt?: string;
  pinHash?: string;
  lastOnlineVerifiedAt: string;
  expiresAt: string;
}

export interface LocalAuditEvent {
  eventUuid: string;
  action: string;
  entityType: string;
  entityId: string;
  details: string;
  actorId: number;
  createdAt: string;
  syncStatus: SyncStatus;
}

export interface LocalSyncCheckpoint {
  streamName: string;
  cursorValue: string;
  lastSyncedAt: string;
  lastStatus: string;
}

export class QepLocalDatabase extends Dexie {
  categories!: Table<LocalCategory, number>;
  menuItems!: Table<LocalMenuItem, number>;
  inventoryItems!: Table<LocalInventoryItem, number>;
  stockMovements!: Table<LocalStockMovement, string>;
  diningTables!: Table<LocalRestaurantTable, number>;
  settings!: Table<LocalSetting, string>;
  orders!: Table<LocalOrder, string>;
  payments!: Table<LocalPayment, string>;
  outbox!: Table<LocalOutboxEvent, number>;
  conflicts!: Table<LocalConflictRecord, number>;
  staffSessions!: Table<LocalStaffSession, string>;
  auditEvents!: Table<LocalAuditEvent, string>;
  syncCheckpoints!: Table<LocalSyncCheckpoint, string>;

  constructor(name = 'QueensPalaceOfflineDB') {
    super(name);

    this.version(1).stores({
      categories: 'id, sort_order, status',
      menuItems: 'id, category_id, status, approval_status, updated_at',
      inventoryItems: 'id, menu_item_id, updated_at',
      stockMovements: 'movementUuid, menuItemId, referenceId, syncStatus, createdAt',
      diningTables: 'id, table_number, status',
      settings: 'key',
      orders: 'uuid, cloudId, orderNumber, orderStatus, paymentStatus, syncStatus, createdAt',
      payments: 'paymentUuid, orderUuid, reference, syncStatus, createdAt',
      outbox: '++seq, &eventId, &idempotencyKey, entityUuid, status, nextRetryAt, createdAt',
      conflicts: '++id, eventId, entityUuid, resolutionStatus, createdAt',
      staffSessions: 'userId, email, expiresAt',
      auditEvents: 'eventUuid, entityType, syncStatus, createdAt',
      syncCheckpoints: 'streamName',
    });
  }
}

export const qepDb = new QepLocalDatabase();

/**
 * Request persistent browser storage so Windows/Chrome does not evict IndexedDB under pressure.
 */
export async function requestPersistentStorage(): Promise<boolean> {
  if (typeof navigator === 'undefined' || !navigator.storage?.persist) {
    return false;
  }
  try {
    const already = await navigator.storage.persisted();
    if (already) return true;
    return await navigator.storage.persist();
  } catch {
    return false;
  }
}

export interface StorageQuotaStatus {
  supported: boolean;
  persisted: boolean;
  usageBytes: number;
  quotaBytes: number;
  percentUsed: number;
  lowSpaceWarning: boolean;
}

export async function getStorageQuotaStatus(): Promise<StorageQuotaStatus> {
  if (typeof navigator === 'undefined' || !navigator.storage?.estimate) {
    return {
      supported: false,
      persisted: false,
      usageBytes: 0,
      quotaBytes: 0,
      percentUsed: 0,
      lowSpaceWarning: false,
    };
  }
  try {
    const [est, persisted] = await Promise.all([
      navigator.storage.estimate(),
      navigator.storage.persisted ? navigator.storage.persisted() : Promise.resolve(false),
    ]);
    const usage = Number(est.usage || 0);
    const quota = Number(est.quota || 0);
    const pct = quota > 0 ? Math.round((usage / quota) * 1000) / 10 : 0;
    const freeBytes = quota > 0 ? quota - usage : Infinity;
    return {
      supported: true,
      persisted,
      usageBytes: usage,
      quotaBytes: quota,
      percentUsed: pct,
      lowSpaceWarning: pct >= 85 || freeBytes < 50 * 1024 * 1024,
    };
  } catch {
    return {
      supported: false,
      persisted: false,
      usageBytes: 0,
      quotaBytes: 0,
      percentUsed: 0,
      lowSpaceWarning: false,
    };
  }
}
