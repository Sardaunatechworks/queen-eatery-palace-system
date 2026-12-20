/**
 * Mandatory Automatic Cloud Synchronisation Engine (Dexie.js Outbox <-> PHP API)
 *
 * Triggers:
 * - After local business writes
 * - Application startup
 * - Network reconnection (`online` event)
 * - Page visibility / focus return
 * - Periodic active check (every 20s)
 *
 * Guarantees:
 * - Single-flight lock (no overlapping sync loops)
 * - Exponential backoff with jitter on transient failures
 * - Dependency-safe ordering (e.g. `order.created` before `order.status_updated`)
 * - Never deletes an outbox event until Cloud durably acknowledges it
 * - Surfaces conflicts in `qepDb.conflicts` without silent discard
 */

import { qepDb, type QepLocalDatabase, type LocalOutboxEvent } from '../db/qepDatabase';
import { apiClient } from '../lib/apiClient';
import { connectivityManager } from '../lib/connectivityManager';
import { saveCatalogSnapshot } from '../repositories/localRepository';
import type { ApiResponse } from '../types';

export interface SyncCycleReport {
  pushed: number;
  acked: number;
  conflicts: number;
  remaining: number;
  catalogRefreshed: boolean;
  lastError?: string | null;
}

export class SyncEngine {
  private isSyncing = false;
  private started = false;
  private periodicTimer: ReturnType<typeof setInterval> | null = null;
  private lastCatalogPullAt = 0;

  start(): void {
    if (this.started || typeof window === 'undefined') return;
    this.started = true;

    window.addEventListener('online', () => void this.syncNow('reconnect'));
    window.addEventListener('focus', () => void this.syncNow('focus'));
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) {
        void this.syncNow('visibility');
      }
    });

    this.periodicTimer = setInterval(() => {
      if (!document.hidden) {
        void this.syncNow('periodic');
      }
    }, 20000);
  }

  stop(): void {
    if (this.periodicTimer) {
      clearInterval(this.periodicTimer);
      this.periodicTimer = null;
    }
    this.started = false;
  }

  async getPendingCount(db: QepLocalDatabase = qepDb): Promise<number> {
    return db.outbox
      .where('status')
      .anyOf(['pending', 'retrying', 'processing'])
      .count();
  }

  async syncNow(
    _trigger: 'startup' | 'write' | 'reconnect' | 'focus' | 'visibility' | 'periodic' | 'manual' = 'manual',
    db: QepLocalDatabase = qepDb
  ): Promise<SyncCycleReport> {
    if (this.isSyncing) {
      return {
        pushed: 0,
        acked: 0,
        conflicts: 0,
        remaining: await this.getPendingCount(db),
        catalogRefreshed: false,
      };
    }

    // Do not attempt sync when no authenticated session cookie exists
    if (typeof document !== 'undefined' && !/(?:^|;\s*)qep_csrf_token=/.test(document.cookie)) {
      return {
        pushed: 0,
        acked: 0,
        conflicts: 0,
        remaining: await this.getPendingCount(db),
        catalogRefreshed: false,
      };
    }

    const snap = connectivityManager.getSnapshot();
    if (!snap.cloudHealthy) {
      return {
        pushed: 0,
        acked: 0,
        conflicts: 0,
        remaining: await this.getPendingCount(db),
        catalogRefreshed: false,
        lastError: 'Cloud API unreachable',
      };
    }

    this.isSyncing = true;
    let pushed = 0;
    let acked = 0;
    let conflicts = 0;
    let catalogRefreshed = false;
    let lastError: string | null = null;

    try {
      // 1. Gather eligible outbox events in FIFO sequence order
      const nowIso = new Date().toISOString();
      const allPending = await db.outbox
        .where('status')
        .anyOf(['pending', 'retrying'])
        .sortBy('seq');

      const eligible: LocalOutboxEvent[] = [];
      for (const ev of allPending) {
        if (ev.nextRetryAt && ev.nextRetryAt > nowIso) continue;
        if (ev.dependsOnEventId) {
          const parent = await db.outbox.where('eventId').equals(ev.dependsOnEventId).first();
          if (parent && parent.status !== 'synced') {
            continue; // Wait for parent order.created ACK first
          }
        }
        eligible.push(ev);
        if (eligible.length >= 25) break;
      }

      if (eligible.length > 0) {
        pushed = eligible.length;
        const wireEvents = eligible.map((ev) => ({
          event_id: ev.eventId,
          entity_type: ev.entityType,
          entity_uuid: ev.entityUuid,
          operation: ev.operation,
          origin_node_id: 'win11-pwa-browser',
          origin_device_id: connectivityManager.getDeviceId(),
          occurred_at: ev.createdAt.slice(0, 19).replace('T', ' '),
          schema_version: 1,
          idempotency_key: ev.idempotencyKey,
          payload: ev.payload,
        }));

        const res = await apiClient.post<
          ApiResponse<{
            results: Array<{
              event_id: string;
              status: string;
              cloud_entity_id?: number | null;
              error?: string;
            }>;
          }>
        >('/sync/browser-push', { events: wireEvents });

        if (res.success && Array.isArray(res.data?.results)) {
          for (const item of res.data.results) {
            const match = eligible.find((e) => e.eventId === item.event_id);
            if (!match || match.seq === undefined) continue;

            if (
              item.status === 'acked' ||
              item.status === 'already_acked' ||
              item.status === 'acked_with_conflict'
            ) {
              acked++;
              await db.transaction('rw', [db.outbox, db.orders, db.payments, db.stockMovements], async () => {
                await db.outbox.update(match.seq!, {
                  status: 'synced',
                  ackedAt: new Date().toISOString(),
                  lastError: null,
                });

                if (match.entityType === 'order') {
                  await db.orders.update(match.entityUuid, {
                    cloudId: item.cloud_entity_id ?? null,
                    syncStatus: item.status === 'acked_with_conflict' ? 'conflict' : 'synced',
                  });
                }
              });

              if (item.status === 'acked_with_conflict') {
                conflicts++;
                await db.conflicts.add({
                  eventId: match.eventId,
                  entityType: match.entityType,
                  entityUuid: match.entityUuid,
                  conflictType: 'cloud_stock_or_state_collision',
                  localSnapshot: match.payload,
                  cloudSnapshot: { cloud_entity_id: item.cloud_entity_id },
                  resolutionStatus: 'open',
                  createdAt: new Date().toISOString(),
                });
              }
            } else if (item.status === 'conflict' || item.status === 'rejected') {
              conflicts++;
              await db.outbox.update(match.seq, {
                status: 'conflict',
                attemptCount: match.attemptCount + 1,
                lastError: item.error || 'Flagged by Cloud sync validator',
              });
              await db.conflicts.add({
                eventId: match.eventId,
                entityType: match.entityType,
                entityUuid: match.entityUuid,
                conflictType: item.status,
                localSnapshot: match.payload,
                cloudSnapshot: { error: item.error },
                resolutionStatus: 'open',
                createdAt: new Date().toISOString(),
              });
            } else {
              const attempts = match.attemptCount + 1;
              const baseDelayMs = Math.min(300000, Math.pow(2, Math.min(attempts, 6)) * 5000);
              const jitterMs = Math.floor(Math.random() * 2000);
              await db.outbox.update(match.seq, {
                status: attempts >= 10 ? 'failed' : 'retrying',
                attemptCount: attempts,
                nextRetryAt: new Date(Date.now() + baseDelayMs + jitterMs).toISOString(),
                lastError: item.error || 'Transient Cloud ingestion error',
              });
            }
          }
        }
      }

      // 2. Periodically refresh local reference catalog (every 2 minutes when online & no pending stock mutations)
      const remainingAfterPush = await this.getPendingCount(db);
      if (remainingAfterPush === 0 && Date.now() - this.lastCatalogPullAt > 120000) {
        try {
          const [catsRes, menuRes, pricingRes] = await Promise.all([
            apiClient.get<ApiResponse<any[]>>('/categories'),
            apiClient.get<ApiResponse<any[]>>('/menu?per_page=200&status=approved'),
            apiClient.get<ApiResponse<{ takeaway_pack_price: number }>>('/settings/pricing'),
          ]);

          await saveCatalogSnapshot(
            {
              categories: catsRes.success ? catsRes.data : undefined,
              menuItems: menuRes.success ? menuRes.data : undefined,
              packagingUnitPrice:
                pricingRes.success && typeof pricingRes.data?.takeaway_pack_price === 'number'
                  ? pricingRes.data.takeaway_pack_price
                  : undefined,
            },
            db
          );

          await db.syncCheckpoints.put({
            streamName: 'cloud_catalog',
            cursorValue: new Date().toISOString(),
            lastSyncedAt: new Date().toISOString(),
            lastStatus: 'ok',
          });
          this.lastCatalogPullAt = Date.now();
          catalogRefreshed = true;
        } catch {
          // Non-fatal: retain existing local IndexedDB snapshot
        }
      }

      const openConflictCount = await db.conflicts.where('resolutionStatus').equals('open').count();
      connectivityManager.updateAdminSyncCounts(remainingAfterPush, openConflictCount);

      return {
        pushed,
        acked,
        conflicts,
        remaining: remainingAfterPush,
        catalogRefreshed,
        lastError,
      };
    } catch (err: any) {
      lastError = err?.message || 'Sync error';
      const remaining = await this.getPendingCount(db);
      return {
        pushed,
        acked,
        conflicts,
        remaining,
        catalogRefreshed,
        lastError,
      };
    } finally {
      this.isSyncing = false;
    }
  }
}

export const syncEngine = new SyncEngine();
