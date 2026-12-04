/**
 * Browser-Level Offline Read Cache & Pending Cash Order Queue
 *
 * Ensures offline resilience works on staff & customer devices even when no
 * dedicated Local LAN mini-PC is paired yet:
 * - Persists safe read-only snapshots (`/menu`, `/categories`, `/cms`, `/auth/me`)
 *   in localStorage so the app boots and displays catalog/menu offline.
 * - Queues offline Cash POS orders with a stable `X-Idempotency-Key` and
 *   automatically replays them exact-once when connectivity returns.
 */

const CACHE_PREFIX = 'qep_offline_get_v1:';
const QUEUE_STORAGE_KEY = 'qep_offline_order_queue_v1';

export interface QueuedOfflineOrder {
  idempotencyKey: string;
  localOrderNumber: string;
  endpoint: string;
  payload: Record<string, any>;
  createdAt: string;
  attempts: number;
  lastError?: string;
}

const CACHEABLE_READ_PATHS = ['/menu', '/categories', '/cms', '/auth/me', '/orders/active'];

export function isOfflineCacheableEndpoint(endpoint: string): boolean {
  return CACHEABLE_READ_PATHS.some((prefix) => endpoint.startsWith(prefix));
}

export function saveOfflineGetSnapshot(endpoint: string, data: unknown): void {
  if (typeof window === 'undefined' || !isOfflineCacheableEndpoint(endpoint)) return;
  try {
    localStorage.setItem(
      CACHE_PREFIX + endpoint,
      JSON.stringify({ savedAt: Date.now(), data })
    );
  } catch {
    // Ignore quota errors
  }
}

export function loadOfflineGetSnapshot<T = unknown>(endpoint: string): T | null {
  if (typeof window === 'undefined' || !isOfflineCacheableEndpoint(endpoint)) return null;
  try {
    const raw = localStorage.getItem(CACHE_PREFIX + endpoint);
    if (!raw) return null;
    const parsed = JSON.parse(raw);
    return (parsed?.data as T) ?? null;
  } catch {
    return null;
  }
}

export function getOfflineOrderQueue(): QueuedOfflineOrder[] {
  if (typeof window === 'undefined') return [];
  try {
    const raw = localStorage.getItem(QUEUE_STORAGE_KEY);
    if (!raw) return [];
    const parsed = JSON.parse(raw);
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}

function saveOfflineOrderQueue(queue: QueuedOfflineOrder[]): void {
  if (typeof window === 'undefined') return;
  try {
    localStorage.setItem(QUEUE_STORAGE_KEY, JSON.stringify(queue));
  } catch {}
}

export function enqueueOfflineOrder(
  endpoint: string,
  payload: Record<string, any>,
  idempotencyKey: string
): QueuedOfflineOrder {
  const queue = getOfflineOrderQueue();
  const existing = queue.find((q) => q.idempotencyKey === idempotencyKey);
  if (existing) return existing;

  const datePart = new Date().toISOString().slice(0, 10).replace(/-/g, '');
  const seq = String(queue.length + 1).padStart(4, '0');
  const entry: QueuedOfflineOrder = {
    idempotencyKey,
    localOrderNumber: `QEPL-${datePart}-${seq}`,
    endpoint,
    payload,
    createdAt: new Date().toISOString(),
    attempts: 0,
  };

  queue.push(entry);
  saveOfflineOrderQueue(queue);
  return entry;
}

let flushing = false;

export async function flushOfflineOrderQueue(
  baseUrl: string,
  csrfToken: string | null,
  deviceId: string
): Promise<{ synced: number; remaining: number }> {
  if (flushing || typeof window === 'undefined') {
    return { synced: 0, remaining: getOfflineOrderQueue().length };
  }

  const queue = getOfflineOrderQueue();
  if (queue.length === 0) return { synced: 0, remaining: 0 };

  flushing = true;
  let synced = 0;
  const remaining: QueuedOfflineOrder[] = [];

  try {
    for (const item of queue) {
      try {
        const headers: Record<string, string> = {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'X-Idempotency-Key': item.idempotencyKey,
          'X-Device-Id': deviceId,
        };
        if (csrfToken) headers['X-CSRF-Token'] = csrfToken;

        const res = await fetch(`${baseUrl}/api/v2${item.endpoint}`, {
          method: 'POST',
          credentials: 'include',
          headers,
          body: JSON.stringify(item.payload),
        });

        if (res.ok) {
          synced++;
        } else if (res.status >= 400 && res.status < 500 && res.status !== 408 && res.status !== 429) {
          // Permanent validation error: keep with error note so it isn't silently dropped
          remaining.push({ ...item, attempts: item.attempts + 1, lastError: `HTTP ${res.status}` });
        } else {
          remaining.push({ ...item, attempts: item.attempts + 1, lastError: `HTTP ${res.status}` });
        }
      } catch (err: any) {
        remaining.push({
          ...item,
          attempts: item.attempts + 1,
          lastError: err?.message || 'Network error',
        });
      }
    }

    saveOfflineOrderQueue(remaining);
    return { synced, remaining: remaining.length };
  } finally {
    flushing = false;
  }
}
