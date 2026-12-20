import { apiClient } from '../lib/apiClient';
import { qepDb } from '../db/qepDatabase';
import {
  createLocalOrderAtomic,
  updateLocalOrderStatusAtomic,
  localOrderToUiOrder,
  fromKobo,
  toKobo,
} from '../repositories/localRepository';
import { syncEngine } from '../sync/syncEngine';
import type {
  ApiResponse,
  PaginatedResponse,
  Order,
  CreateOrderData,
  PaymentVerificationData,
  Transaction,
} from '../types';

function isNetworkFailure(err: unknown): boolean {
  if (typeof navigator !== 'undefined' && !navigator.onLine) return true;
  const e = err as { name?: string; message?: string } | undefined;
  if (!e) return false;
  if (e.name === 'AbortError' || e.name === 'TimeoutError' || e.name === 'TypeError') return true;
  const msg = String(e.message || '').toLowerCase();
  return msg.includes('failed to fetch') || msg.includes('timed out') || msg.includes('network') || msg.includes('offline');
}

function getLocalActorFallback(): { id: number; name: string; role: string } {
  try {
    const raw = localStorage.getItem('qep_offline_actor_hint');
    if (raw) return JSON.parse(raw);
  } catch {
    // ignore
  }
  return { id: 0, name: 'Cashier', role: 'cashier' };
}

async function cacheCloudOrdersToDexie(orders: Order[]): Promise<void> {
  if (!orders.length) return;
  try {
    await qepDb.transaction('rw', qepDb.orders, async () => {
      for (const o of orders) {
        const orderNum = o.order_number || o.orderId || String(o.id);
        const existing = await qepDb.orders.where('orderNumber').equals(orderNum).first();
        if (existing && existing.syncStatus !== 'synced') continue;
        const uuid = existing?.uuid || `cloud-${o.id}`;
        await qepDb.orders.put({
          uuid,
          cloudId: typeof o.id === 'number' ? o.id : Number(o.id) || undefined,
          orderNumber: orderNum,
          customerId: o.customer_id ?? null,
          cashierId: o.cashier_id ?? null,
          customerName: o.customer_name || o.customerName || 'Walk-in Customer',
          customerPhone: o.customer_phone ?? null,
          source: (o.source as string) || 'cashier',
          orderType: (o.order_type as string) || 'walk_in',
          subtotalKobo: toKobo(Number(o.subtotal ?? o.total ?? 0)),
          packagingQty: Number(o.packaging_quantity ?? 0),
          packagingUnitPriceKobo: toKobo(Number(o.packaging_unit_price ?? 0)),
          packagingFeeKobo: toKobo(Number(o.packaging_fee ?? 0)),
          deliveryFeeKobo: toKobo(Number(o.delivery_fee ?? 0)),
          discountAmountKobo: toKobo(Number(o.discount_amount ?? 0)),
          totalKobo: toKobo(Number(o.total ?? o.total_amount ?? 0)),
          paymentStatus: (o.payment_status as string) || 'pending',
          paymentMethod: (o.payment_method as string) || 'cash',
          orderStatus: (o.order_status as string) || 'pending',
          deliveryAddress: o.delivery_address ?? null,
          notes: o.notes ?? null,
          items: (o.items || []).map((it) => ({
            menu_item_id: Number(it.menu_item_id),
            item_name: it.item_name || `Item #${it.menu_item_id}`,
            quantity: Number(it.quantity),
            unit_price: Number(it.unit_price),
            unit_price_kobo: toKobo(Number(it.unit_price)),
            subtotal: Number(it.subtotal),
            subtotal_kobo: toKobo(Number(it.subtotal)),
            requires_packaging: false,
            notes: it.notes ?? null,
          })),
          createdAt: o.created_at || new Date().toISOString(),
          updatedAt: o.updated_at || o.created_at || new Date().toISOString(),
          syncStatus: 'synced',
        });
      }
    });
  } catch {
    // Non-fatal cache write
  }
}

async function resolveLocalOrderUuid(idOrOrderNum: number | string): Promise<string> {
  const str = String(idOrOrderNum);
  const byUuid = await qepDb.orders.get(str);
  if (byUuid) return byUuid.uuid;
  const byNum = await qepDb.orders.where('orderNumber').equals(str).first();
  if (byNum) return byNum.uuid;
  const numId = Number(idOrOrderNum);
  if (!Number.isNaN(numId) && numId > 0) {
    const byCloud = await qepDb.orders.where('cloudId').equals(numId).first();
    if (byCloud) return byCloud.uuid;
  }
  throw new Error(`Order '${str}' not found in local storage.`);
}

export interface OrderListParams {
  page?: number;
  per_page?: number;
  limit?: number;
  search?: string;
  order_status?: string;
  payment_status?: string;
  order_type?: string;
  source?: string;
  date_from?: string;
  date_to?: string;
}

export interface PaginatedResult<T> {
  items: T[];
  pagination: {
    total: number;
    page: number;
    per_page: number;
    total_pages: number;
  };
}

export interface TransactionListParams {
  page?: number;
  per_page?: number;
  limit?: number;
  search?: string;
  payment_method?: string;
  payment_status?: string;
  date_from?: string;
  date_to?: string;
}

/**
 * Normalizes order records returned from backend for frontend display.
 */
export function normalizeOrder(order: any): Order {
  const normalizedStatus = order.order_status || order.status || 'pending';
  const resolvedCustomer = order.guest_name || order.customer_name || order.customer_user_name || order.customerName || (order.table_number ? `Guest (${order.table_number})` : 'Counter Customer');
  const resolvedOrderNumber = order.order_number || order.orderNumber || order.orderId || (order.id ? `#${order.id}` : 'Order');

  return {
    ...order,
    id: Number(order.id),
    orderId: resolvedOrderNumber,
    orderNumber: resolvedOrderNumber,
    order_number: resolvedOrderNumber,
    table_id: order.table_id ? Number(order.table_id) : undefined,
    table_number: order.table_number || order.rt_table_number || undefined,
    guest_name: order.guest_name || undefined,
    payment_timing: order.payment_timing || undefined,
    guest_access_token: order.guest_access_token || undefined,
    source: order.source || 'customer',
    total_amount: Number(order.total ?? order.total_amount ?? 0),
    total: Number(order.total ?? order.total_amount ?? 0),
    subtotal: Number(order.subtotal ?? 0),
    packaging_quantity: Number(order.packaging_quantity ?? 0),
    packaging_unit_price: Number(order.packaging_unit_price ?? 0),
    packaging_fee: Number(order.packaging_fee ?? 0),
    status: normalizedStatus,
    order_status: normalizedStatus,
    paymentStatus: order.payment_status || order.paymentStatus || 'pending',
    payment_status: order.payment_status || order.paymentStatus || 'pending',
    paymentMethod: order.payment_method || order.paymentMethod,
    payment_method: order.payment_method || order.paymentMethod,
    deliveryType: order.order_type || order.deliveryType || 'pickup',
    address: order.delivery_address || order.address,
    customerName: resolvedCustomer,
    customer_name: resolvedCustomer,
    is_edited: Boolean(order.is_edited || order.isEdited),
    isEdited: Boolean(order.is_edited || order.isEdited),
    edited_by: order.edited_by ?? order.editedBy ?? null,
    editedBy: order.edited_by ?? order.editedBy ?? null,
    edited_at: order.edited_at || order.editedAt || null,
    editedAt: order.edited_at || order.editedAt || null,
    edit_reason: order.edit_reason || order.editReason || null,
    editReason: order.edit_reason || order.editReason || null,
    original_total: order.original_total ? Number(order.original_total) : (order.originalTotal ? Number(order.originalTotal) : undefined),
    originalTotal: order.original_total ? Number(order.original_total) : (order.originalTotal ? Number(order.originalTotal) : undefined),
    editor_name: order.editor_name || order.editorName || null,
    editorName: order.editor_name || order.editorName || null,
    createdAt: {
      toDate: () => new Date((order.created_at || new Date().toISOString()).replace(/-/g, '/')),
      toMillis: () => new Date((order.created_at || new Date().toISOString()).replace(/-/g, '/')).getTime(),
    },
  };
}

// ============================================
// Orders Service
// ============================================

export const getOrders = async (params: OrderListParams = {}): Promise<PaginatedResult<Order>> => {
  const queryParts: string[] = [];
  if (params.page !== undefined) queryParts.push(`page=${encodeURIComponent(params.page)}`);
  const perPage = params.per_page || params.limit;
  if (perPage !== undefined) queryParts.push(`per_page=${encodeURIComponent(perPage)}`);
  if (params.search) queryParts.push(`search=${encodeURIComponent(params.search)}`);
  if (params.order_status) queryParts.push(`order_status=${encodeURIComponent(params.order_status)}`);
  if (params.payment_status) queryParts.push(`payment_status=${encodeURIComponent(params.payment_status)}`);
  if (params.order_type) queryParts.push(`order_type=${encodeURIComponent(params.order_type)}`);
  if (params.source) queryParts.push(`source=${encodeURIComponent(params.source)}`);
  if (params.date_from) queryParts.push(`date_from=${encodeURIComponent(params.date_from)}`);
  if (params.date_to) queryParts.push(`date_to=${encodeURIComponent(params.date_to)}`);

  const queryStr = queryParts.length > 0 ? `?${queryParts.join('&')}` : '';
  try {
    const response = await apiClient.get<PaginatedResponse<Order>>(`/orders${queryStr}`);

    if (response.success && response.data) {
      const items = response.data.map(normalizeOrder);
      void cacheCloudOrdersToDexie(items);

      let merged = items;
      if (!params.page || params.page === 1) {
        const unsynced = await qepDb.orders.where('syncStatus').notEqual('synced').toArray();
        if (unsynced.length > 0) {
          const seen = new Set(items.map((i) => i.order_number));
          const localExtras = unsynced
            .map(localOrderToUiOrder)
            .filter((o) => !seen.has(o.order_number));
          merged = [...localExtras, ...items];
        }
      }

      const pagination = response.pagination || {
        total: merged.length,
        page: params.page || 1,
        per_page: perPage || merged.length,
        total_pages: 1,
      };
      return { items: merged, pagination };
    }

    return {
      items: [],
      pagination: { total: 0, page: 1, per_page: 10, total_pages: 0 },
    };
  } catch (err) {
    if (isNetworkFailure(err)) {
      const allLocal = await qepDb.orders.orderBy('createdAt').reverse().toArray();
      const filtered = allLocal
        .map(localOrderToUiOrder)
        .filter((o) => {
          if (params.order_status && o.order_status !== params.order_status) return false;
          if (params.payment_status && o.payment_status !== params.payment_status) return false;
          if (params.order_type && o.order_type !== params.order_type) return false;
          if (params.search) {
            const q = params.search.toLowerCase();
            return (
              o.order_number.toLowerCase().includes(q) ||
              (o.customer_name || '').toLowerCase().includes(q)
            );
          }
          return true;
        });
      return {
        items: filtered,
        pagination: {
          total: filtered.length,
          page: 1,
          per_page: filtered.length || 20,
          total_pages: 1,
        },
      };
    }
    throw err;
  }
};

export const getMyOrders = async (params: { page?: number; limit?: number } = {}): Promise<PaginatedResult<Order>> => {
  const queryParts: string[] = [];
  if (params.page !== undefined) queryParts.push(`page=${encodeURIComponent(params.page)}`);
  if (params.limit !== undefined) queryParts.push(`per_page=${encodeURIComponent(params.limit)}`);

  const queryStr = queryParts.length > 0 ? `?${queryParts.join('&')}` : '';
  const response = await apiClient.get<PaginatedResponse<Order>>(`/orders/my-orders${queryStr}`);

  if (response.success && response.data) {
    const items = response.data.map(normalizeOrder);
    const pagination = response.pagination || {
      total: items.length,
      page: params.page || 1,
      per_page: params.limit || items.length,
      total_pages: 1,
    };
    return { items, pagination };
  }

  return {
    items: [],
    pagination: { total: 0, page: 1, per_page: 10, total_pages: 0 },
  };
};

export const getActiveOrders = async (): Promise<Order[]> => {
  try {
    const response = await apiClient.get<ApiResponse<Order[]>>('/orders/active');
    if (response.success && response.data) {
      const cloudItems = response.data.map(normalizeOrder);
      void cacheCloudOrdersToDexie(cloudItems);
      const unsynced = await qepDb.orders.where('syncStatus').notEqual('synced').toArray();
      if (unsynced.length > 0) {
        const seen = new Set(cloudItems.map((i) => i.order_number));
        const localActive = unsynced
          .filter((o) => ['pending', 'preparing', 'ready'].includes(o.orderStatus))
          .map(localOrderToUiOrder)
          .filter((o) => !seen.has(o.order_number));
        return [...localActive, ...cloudItems];
      }
      return cloudItems;
    }
    return [];
  } catch (err) {
    if (isNetworkFailure(err)) {
      const local = await qepDb.orders
        .where('orderStatus')
        .anyOf(['pending', 'preparing', 'ready'])
        .toArray();
      return local
        .sort((a, b) => b.createdAt.localeCompare(a.createdAt))
        .map(localOrderToUiOrder);
    }
    throw err;
  }
};

export const getOrder = async (id: number): Promise<Order> => {
  const response = await apiClient.get<ApiResponse<Order>>(`/orders/${id}`);
  if (response.success && response.data) {
    return normalizeOrder(response.data);
  }
  throw new Error(response.message || 'Failed to fetch order');
};

export const createOrder = async (
  data: CreateOrderData
): Promise<{
  id: number;
  orderNumber: string;
  total: number;
  status: string;
  paymentStatus: string;
}> => {
  const createOffline = async () => {
    const { order } = await createLocalOrderAtomic(data as any, getLocalActorFallback());
    void syncEngine.syncNow('write').catch(() => {});
    return {
      id: (order.cloudId ?? order.orderNumber) as any,
      orderNumber: order.orderNumber,
      total: fromKobo(order.totalKobo),
      status: order.orderStatus,
      paymentStatus: order.paymentStatus,
    };
  };

  if (typeof navigator !== 'undefined' && !navigator.onLine) {
    return createOffline();
  }

  try {
    const response = await apiClient.post<ApiResponse<any>>('/orders', data);
    if (response.success && response.data) {
      return {
        id: Number(response.data.id),
        orderNumber: response.data.order_number || response.data.orderNumber,
        total: Number(response.data.total ?? response.data.total_amount ?? 0),
        status: response.data.order_status || response.data.status || 'pending',
        paymentStatus: response.data.payment_status || 'pending',
      };
    }
    throw new Error(response.message || 'Failed to place order');
  } catch (err) {
    if (isNetworkFailure(err)) {
      return createOffline();
    }
    throw err;
  }
};

export const updateOrderStatus = async (id: number | string, status: string): Promise<void> => {
  const updateOffline = async () => {
    const uuid = await resolveLocalOrderUuid(id);
    await updateLocalOrderStatusAtomic(uuid, status, getLocalActorFallback());
    void syncEngine.syncNow('write').catch(() => {});
  };

  if (typeof navigator !== 'undefined' && !navigator.onLine) {
    return updateOffline();
  }

  try {
    const response = await apiClient.patch<ApiResponse<null>>(`/orders/${id}/status`, { status });
    if (!response.success) {
      throw new Error(response.message || 'Failed to update order status');
    }
  } catch (err) {
    if (isNetworkFailure(err)) {
      return updateOffline();
    }
    throw err;
  }
};

export const acceptOrder = async (id: number | string): Promise<void> => {
  if (typeof navigator !== 'undefined' && !navigator.onLine) {
    const uuid = await resolveLocalOrderUuid(id);
    await updateLocalOrderStatusAtomic(uuid, 'preparing', getLocalActorFallback());
    void syncEngine.syncNow('write').catch(() => {});
    return;
  }

  try {
    const response = await apiClient.post<ApiResponse<any>>(`/orders/${id}/accept`, {});
    if (!response.success) {
      throw new Error(response.message || 'Failed to accept order');
    }
  } catch (err) {
    if (isNetworkFailure(err)) {
      const uuid = await resolveLocalOrderUuid(id);
      await updateLocalOrderStatusAtomic(uuid, 'preparing', getLocalActorFallback());
      void syncEngine.syncNow('write').catch(() => {});
      return;
    }
    throw err;
  }
};

export const rejectOrder = async (id: number | string, reason: string): Promise<void> => {
  const response = await apiClient.post<ApiResponse<any>>(`/orders/${id}/reject`, { reason });
  if (!response.success) {
    throw new Error(response.message || 'Failed to reject order');
  }
};

export const markOrderServed = async (id: number | string): Promise<void> => {
  if (typeof navigator !== 'undefined' && !navigator.onLine) {
    const uuid = await resolveLocalOrderUuid(id);
    await updateLocalOrderStatusAtomic(uuid, 'served', getLocalActorFallback());
    void syncEngine.syncNow('write').catch(() => {});
    return;
  }

  try {
    const response = await apiClient.post<ApiResponse<any>>(`/orders/${id}/served`, {});
    if (!response.success) {
      throw new Error(response.message || 'Failed to mark order as served');
    }
  } catch (err) {
    if (isNetworkFailure(err)) {
      const uuid = await resolveLocalOrderUuid(id);
      await updateLocalOrderStatusAtomic(uuid, 'served', getLocalActorFallback());
      void syncEngine.syncNow('write').catch(() => {});
      return;
    }
    throw err;
  }
};

export const recordOrderPayment = async (
  id: number | string,
  data: { payment_method: string; amount?: number; reference?: string }
): Promise<void> => {
  const recordOffline = async () => {
    if (data.payment_method === 'paystack') {
      throw new Error('Online Paystack payment cannot be recorded offline.');
    }
    const uuid = await resolveLocalOrderUuid(id);
    const nowIso = new Date().toISOString();
    const actor = getLocalActorFallback();
    await qepDb.transaction('rw', [qepDb.orders, qepDb.outbox], async () => {
      const order = await qepDb.orders.get(uuid);
      if (!order) throw new Error('Order not found locally.');
      const nextPayStatus = data.payment_method === 'cash' ? 'paid' : 'pending';
      await qepDb.orders.update(uuid, {
        paymentMethod: data.payment_method,
        paymentStatus: nextPayStatus,
        updatedAt: nowIso,
        syncStatus: 'pending',
      });
      const parentCreate = await qepDb.outbox
        .where('entityUuid')
        .equals(uuid)
        .filter((e) => e.operation === 'order.created' && e.status !== 'synced')
        .first();
      const eventId = `pay-${Date.now()}-${Math.random().toString(16).slice(2, 8)}`;
      await qepDb.outbox.add({
        eventId,
        entityType: 'payment',
        entityUuid: uuid,
        operation: 'payment.recorded',
        idempotencyKey: `payment.recorded:${uuid}:${eventId}`,
        dependsOnEventId: parentCreate?.eventId ?? null,
        payload: {
          order_uuid: uuid,
          order_number: order.orderNumber,
          payment_method: data.payment_method,
          payment_status: nextPayStatus,
          amount: data.amount ?? fromKobo(order.totalKobo),
          reference: data.reference ?? null,
          actor_id: actor.id,
        },
        status: 'pending',
        attemptCount: 0,
        createdAt: nowIso,
      });
    });
    void syncEngine.syncNow('write').catch(() => {});
  };

  if (typeof navigator !== 'undefined' && !navigator.onLine) {
    return recordOffline();
  }

  try {
    const response = await apiClient.post<ApiResponse<any>>(`/orders/${id}/payment`, data);
    if (!response.success) {
      throw new Error(response.message || 'Failed to record payment');
    }
  } catch (err) {
    if (isNetworkFailure(err)) {
      return recordOffline();
    }
    throw err;
  }
};

export const deleteOrder = async (id: number): Promise<void> => {
  const response = await apiClient.delete<ApiResponse<null>>(`/orders/${id}`);
  if (!response.success) {
    throw new Error(response.message || 'Failed to delete order');
  }
};

// ============================================
// Payments & Transactions Service
// ============================================

export const verifyPayment = async (
  data: PaymentVerificationData
): Promise<{
  order_id: string;
  payment_status: string;
  order_status: string;
}> => {
  const response = await apiClient.post<ApiResponse<any>>('/payments/verify', data);
  if (response.success && response.data) {
    return {
      order_id: String(response.data.order_id),
      payment_status: response.data.payment_status,
      order_status: response.data.order_status,
    };
  }
  throw new Error(response.message || 'Payment verification failed');
};

export const getTransactions = async (
  params: TransactionListParams = {}
): Promise<PaginatedResult<Transaction>> => {
  const queryParts: string[] = [];
  if (params.page !== undefined) queryParts.push(`page=${encodeURIComponent(params.page)}`);
  const perPage = params.per_page || params.limit;
  if (perPage !== undefined) queryParts.push(`per_page=${encodeURIComponent(perPage)}`);
  if (params.search) queryParts.push(`search=${encodeURIComponent(params.search)}`);
  if (params.payment_method) queryParts.push(`payment_method=${encodeURIComponent(params.payment_method)}`);
  if (params.payment_status) queryParts.push(`payment_status=${encodeURIComponent(params.payment_status)}`);
  if (params.date_from) queryParts.push(`date_from=${encodeURIComponent(params.date_from)}`);
  if (params.date_to) queryParts.push(`date_to=${encodeURIComponent(params.date_to)}`);

  const queryStr = queryParts.length > 0 ? `?${queryParts.join('&')}` : '';
  const response = await apiClient.get<PaginatedResponse<Transaction>>(`/payments/transactions${queryStr}`);

  if (response.success && response.data) {
    return {
      items: response.data,
      pagination: response.pagination || {
        total: response.data.length,
        page: params.page || 1,
        per_page: perPage || response.data.length,
        total_pages: 1,
      },
    };
  }

  return {
    items: [],
    pagination: { total: 0, page: 1, per_page: 10, total_pages: 0 },
  };
};

export interface CashierDashboardSummary {
  new_online: number;
  new_qr: number;
  new_total: number;
  accepted: number;
  preparing: number;
  ready: number;
  served: number;
  completed_today: number;
}

export const getCashierDashboardSummary = async (): Promise<CashierDashboardSummary> => {
  const response = await apiClient.get<ApiResponse<CashierDashboardSummary>>('/cashier/dashboard-summary');
  if (response.success && response.data) {
    return response.data;
  }
  return {
    new_online: 0,
    new_qr: 0,
    new_total: 0,
    accepted: 0,
    preparing: 0,
    ready: 0,
    served: 0,
    completed_today: 0,
  };
};

export interface EditOrderItemPayload {
  menu_item_id?: number | null;
  id?: number;
  item_name?: string;
  quantity: number;
  unit_price?: number;
  notes?: string;
}

export interface EditOrderPayload {
  items: EditOrderItemPayload[];
  customer_name?: string;
  customer_phone?: string;
  order_type?: string;
  delivery_address?: string;
  notes?: string;
  edit_reason: string;
  packaging_quantity?: number;
}

export interface EditOrderResult {
  order: Order;
  price_diff: number;
  previous_total: number;
  new_total: number;
}

export const editOrder = async (
  orderId: number,
  data: EditOrderPayload
): Promise<ApiResponse<EditOrderResult>> => {
  return apiClient.put<ApiResponse<EditOrderResult>>(`/orders/${orderId}`, data);
};
