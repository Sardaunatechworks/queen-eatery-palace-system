import React, { useState, useEffect, useCallback, useRef } from 'react';
import {
  Server,
  RefreshCw,
  Wifi,
  ShieldCheck,
  ArrowUpDown,
  Download,
  Upload,
  HardDrive,
  CloudUpload,
} from 'lucide-react';
import {
  getResilienceOverview,
  retryFailedSyncEvents,
  resolveSyncConflict,
  type ResilienceOverviewData,
} from '../../services/resilienceService';
import { connectivityManager, useConnectivity } from '../../lib/connectivityManager';
import { usePolledResource } from '../../lib/pollingManager';
import { useUI } from '../../context/UIContext';
import { PageHeader, Badge, Button } from '../../components/ui';
import { qepDb, getStorageQuotaStatus, type StorageQuotaStatus } from '../../db/qepDatabase';
import { exportLocalBackup, importLocalBackup } from '../../repositories/localRepository';
import { syncEngine } from '../../sync/syncEngine';

export const SystemHealthAndSync: React.FC = () => {
  const [data, setData] = useState<ResilienceOverviewData | null>(null);
  const [loading, setLoading] = useState(true);
  const [activeTab, setActiveTab] = useState<'sync' | 'connectivity'>('sync');
  const [retrying, setRetrying] = useState(false);
  const [localStats, setLocalStats] = useState({ pending: 0, failed: 0, conflicts: 0, orders: 0 });
  const [quota, setQuota] = useState<StorageQuotaStatus | null>(null);
  const [syncingNow, setSyncingNow] = useState(false);
  const backupFileRef = useRef<HTMLInputElement | null>(null);

  const snap = useConnectivity();
  const { showToast } = useUI();

  const loadLocalDiagnostics = useCallback(async () => {
    try {
      const [pending, failed, conflicts, orders, quotaInfo] = await Promise.all([
        qepDb.outbox.where('status').anyOf(['pending', 'in_flight', 'retrying']).count(),
        qepDb.outbox.where('status').equals('failed').count(),
        qepDb.conflicts.where('resolutionStatus').equals('open').count(),
        qepDb.orders.count(),
        getStorageQuotaStatus(),
      ]);
      setLocalStats({ pending, failed, conflicts, orders });
      setQuota(quotaInfo);
    } catch {
      // ignore IndexedDB errors
    }
  }, []);

  const loadOverview = useCallback(async () => {
    await loadLocalDiagnostics();
    try {
      const res = await getResilienceOverview();
      if (res.success && res.data) {
        setData(res.data);
        const outbox = res.data.sync.outbox_summary;
        const pendingTotal =
          (outbox.pending || 0) + (outbox.retrying || 0) + (outbox.processing || 0);
        connectivityManager.updateAdminSyncCounts(
          pendingTotal,
          res.data.sync.open_conflicts.length
        );
      }
    } catch (err: any) {
      if (err?.name !== 'AbortError' && err?.name !== 'TimeoutError') {
        console.warn('Sync overview check warning:', err?.message || err);
      }
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadOverview();
  }, [loadOverview]);

  usePolledResource('admin_sync_health', loadOverview);

  const handleRetryEvents = async (eventId?: string) => {
    setRetrying(true);
    try {
      const res = await retryFailedSyncEvents(eventId);
      showToast(res.message || 'Events re-queued for sync', 'success');
      await loadOverview();
    } catch (err: any) {
      showToast(err.message || 'Retry failed', 'error');
    } finally {
      setRetrying(false);
    }
  };

  const handleResolveConflict = async (
    conflictId: number,
    resolution: 'resolved_accept_local' | 'resolved_accept_cloud' | 'compensated'
  ) => {
    const adminNote = window.prompt(
      'Enter reconciliation note for audit log:',
      'Verified stock / order ledger manually'
    );
    if (adminNote === null) return;

    try {
      await resolveSyncConflict({
        conflict_id: conflictId,
        resolution,
        notes: adminNote || 'Resolved by administrator',
      });
      showToast('Conflict marked resolved', 'success');
      await loadOverview();
    } catch (err: any) {
      showToast(err.message || 'Failed to resolve conflict', 'error');
    }
  };

  if (loading && !data) {
    return (
      <div className="py-20 flex flex-col items-center justify-center bg-white rounded-xl border border-stone-200">
        <div className="w-8 h-8 border-2 border-[#8B1E1E] border-t-transparent rounded-full animate-spin mb-3" />
        <p className="text-xs text-stone-500 font-medium">Loading Offline Sync & Continuity Status…</p>
      </div>
    );
  }

  const handleSyncNow = async () => {
    setSyncingNow(true);
    try {
      const result = await syncEngine.syncNow('manual');
      await loadOverview();
      if (result.lastError) {
        showToast(`Sync paused: ${result.lastError}`, 'error');
      } else {
        showToast(
          `Sync complete: ${result.pushed} pushed, ${result.conflicts} conflicts`,
          'success'
        );
      }
    } finally {
      setSyncingNow(false);
    }
  };

  const handleExportBackup = async () => {
    try {
      const json = await exportLocalBackup();
      const blob = new Blob([json], { type: 'application/json' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `qep-local-backup-${new Date().toISOString().slice(0, 10)}.json`;
      a.click();
      URL.revokeObjectURL(url);
      showToast('Local IndexedDB backup downloaded', 'success');
    } catch (err: any) {
      showToast(err?.message || 'Backup export failed', 'error');
    }
  };

  const handleImportBackup = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    try {
      const text = await file.text();
      const summary = await importLocalBackup(text);
      await loadLocalDiagnostics();
      showToast(
        `Restored ${summary.ordersRestored} orders and ${summary.outboxRestored} outbox events`,
        'success'
      );
    } catch (err: any) {
      showToast(err?.message || 'Invalid backup file', 'error');
    } finally {
      if (backupFileRef.current) backupFileRef.current.value = '';
    }
  };

  const sync = data?.sync;
  const node = data?.node;

  return (
    <div className="space-y-6">
      <PageHeader
        title="Offline Sync & LAN Continuity"
        description="Monitor local browser IndexedDB outbox, synchronisation queues, storage quota, and order/inventory reconciliation"
        actions={
          <div className="flex flex-wrap gap-2">
            <Button
              variant="primary"
              size="sm"
              loading={syncingNow}
              icon={<CloudUpload size={14} />}
              onClick={() => void handleSyncNow()}
            >
              Sync Now
            </Button>
            <Button
              variant="outline"
              size="sm"
              icon={<RefreshCw size={14} />}
              onClick={() => void loadOverview()}
            >
              Refresh Status
            </Button>
          </div>
        }
      />

      {/* Local Browser IndexedDB Resilience & Backup Card (Always available offline) */}
      <div className="bg-white rounded-xl border border-stone-200 p-4 sm:p-5 space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center gap-2.5">
            <div className="w-8 h-8 rounded-lg bg-stone-100 text-stone-700 flex items-center justify-center">
              <HardDrive size={16} />
            </div>
            <div>
              <h3 className="text-sm font-semibold text-stone-900">
                Local Computer Storage & Outbox (IndexedDB)
              </h3>
              <p className="text-xs text-stone-500">
                {quota
                  ? `Used ${(quota.usageBytes / 1024 / 1024).toFixed(2)} MB of ${(quota.quotaBytes / 1024 / 1024).toFixed(0)} MB (${quota.percentUsed}%) • Persistent: ${quota.persisted ? 'Yes' : 'Best-effort'}`
                  : 'Checking browser storage quota…'}
              </p>
            </div>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            <Button
              variant="outline"
              size="sm"
              icon={<Download size={14} />}
              onClick={() => void handleExportBackup()}
            >
              Export Local Backup
            </Button>
            <Button
              variant="outline"
              size="sm"
              icon={<Upload size={14} />}
              onClick={() => backupFileRef.current?.click()}
            >
              Restore Backup
            </Button>
            <input
              ref={backupFileRef}
              type="file"
              accept="application/json,.json"
              className="hidden"
              onChange={(e) => void handleImportBackup(e)}
            />
          </div>
        </div>

        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
          <div className="rounded-lg bg-stone-50 border border-stone-200 p-3">
            <p className="text-[11px] font-medium text-stone-500 uppercase">Pending Outbox</p>
            <p className="text-lg font-bold text-stone-900 mt-0.5">{localStats.pending}</p>
          </div>
          <div className="rounded-lg bg-stone-50 border border-stone-200 p-3">
            <p className="text-[11px] font-medium text-stone-500 uppercase">Failed Events</p>
            <p className="text-lg font-bold text-red-700 mt-0.5">{localStats.failed}</p>
          </div>
          <div className="rounded-lg bg-stone-50 border border-stone-200 p-3">
            <p className="text-[11px] font-medium text-stone-500 uppercase">Local Conflicts</p>
            <p className="text-lg font-bold text-amber-700 mt-0.5">{localStats.conflicts}</p>
          </div>
          <div className="rounded-lg bg-stone-50 border border-stone-200 p-3">
            <p className="text-[11px] font-medium text-stone-500 uppercase">Cached Orders</p>
            <p className="text-lg font-bold text-stone-900 mt-0.5">{localStats.orders}</p>
          </div>
        </div>
      </div>

      {/* Tabs */}
      <div className="flex gap-2 border-b border-stone-200">
        {[
          {
            key: 'sync',
            label: `Sync Queue & Reconciliation${sync?.open_conflicts.length ? ` (${sync.open_conflicts.length})` : ''}`,
            icon: ArrowUpDown,
          },
          { key: 'connectivity', label: 'LAN Continuity & Starlink Node', icon: Wifi },
        ].map((t) => {
          const Icon = t.icon;
          const isAct = activeTab === t.key;
          return (
            <button
              key={t.key}
              type="button"
              onClick={() => setActiveTab(t.key as 'sync' | 'connectivity')}
              className={`flex items-center gap-2 px-4 py-2.5 text-xs sm:text-sm font-semibold border-b-2 transition-colors ${
                isAct
                  ? 'border-[#8B1E1E] text-[#8B1E1E]'
                  : 'border-transparent text-stone-500 hover:text-stone-800'
              }`}
            >
              <Icon size={15} />
              <span>{t.label}</span>
            </button>
          );
        })}
      </div>

      {/* TAB 1: OFFLINE SYNC & RECONCILIATION */}
      {activeTab === 'sync' && sync && (
        <div className="space-y-6">
          <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
            {[
              { label: 'Pending Outbox', val: sync.outbox_summary.pending + sync.outbox_summary.processing },
              { label: 'Synced Events', val: sync.outbox_summary.synced },
              { label: 'Retrying / Failed', val: sync.outbox_summary.retrying + sync.outbox_summary.failed },
              { label: 'Open Conflicts', val: sync.open_conflicts.length },
              { label: 'Remote Queued Orders', val: sync.pending_confirm_remote_orders },
            ].map((c) => (
              <div key={c.label} className="bg-white p-4 rounded-xl border border-stone-200 shadow-xs">
                <span className="text-[11px] text-stone-500 block">{c.label}</span>
                <span className="text-xl font-bold text-stone-900 mt-1 block">{c.val}</span>
              </div>
            ))}
          </div>

          <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-3">
            <div className="flex items-center justify-between">
              <h3 className="text-sm font-semibold text-stone-900 flex items-center gap-2">
                <ShieldCheck size={16} className="text-[#8B1E1E]" />
                Reconciliation & Open Sync Conflicts
              </h3>
              <Button
                variant="outline"
                size="sm"
                disabled={retrying}
                onClick={() => void handleRetryEvents()}
              >
                {retrying ? 'Re-queueing…' : 'Retry All Failed Outbox Events'}
              </Button>
            </div>

            {sync.open_conflicts.length === 0 ? (
              <p className="text-xs text-emerald-700 bg-emerald-50 border border-emerald-200 rounded-lg p-3">
                Zero unresolved synchronisation or inventory conflicts. Local and Cloud ledgers are reconciled.
              </p>
            ) : (
              <div className="space-y-3">
                {sync.open_conflicts.map((conf) => (
                  <div
                    key={conf.id}
                    className="p-4 rounded-lg border border-red-200 bg-red-50/40 space-y-2 text-xs"
                  >
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span className="font-bold text-red-900 uppercase">
                        {conf.conflict_type.replace(/_/g, ' ')} • {conf.entity_type} (
                        {conf.entity_uuid.slice(0, 8)})
                      </span>
                      <span className="text-stone-500">{conf.created_at} UTC</span>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-2 font-mono text-[11px] bg-white p-2.5 rounded border border-stone-200">
                      <div>
                        <strong className="text-stone-600 block mb-0.5">Local Snapshot:</strong>
                        <pre className="whitespace-pre-wrap break-all">{conf.local_snapshot_json}</pre>
                      </div>
                      <div>
                        <strong className="text-stone-600 block mb-0.5">Cloud Snapshot:</strong>
                        <pre className="whitespace-pre-wrap break-all">{conf.cloud_snapshot_json}</pre>
                      </div>
                    </div>
                    <div className="flex flex-wrap gap-2 pt-1">
                      <Button
                        size="sm"
                        variant="primary"
                        onClick={() => void handleResolveConflict(conf.id, 'compensated')}
                      >
                        Mark Reconciled / Physical Stock Verified
                      </Button>
                      <Button
                        size="sm"
                        variant="outline"
                        onClick={() => void handleResolveConflict(conf.id, 'resolved_accept_cloud')}
                      >
                        Keep Cloud State
                      </Button>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
      )}

      {/* TAB 2: CONNECTIVITY & STARLINK LOCAL NODE */}
      {activeTab === 'connectivity' && node && (
        <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-4">
          <div className="flex items-center justify-between">
            <div>
              <h3 className="text-sm font-semibold text-stone-900 flex items-center gap-2">
                <Server size={16} className="text-[#8B1E1E]" />
                Server Topology & Continuity Status
              </h3>
              <p className="text-xs text-stone-500 mt-0.5">
                Current API Node: <strong className="uppercase">{node.role}</strong> ({node.node_id}) •
                Browser Active Target: <strong className="uppercase">{snap.activeOrigin}</strong>
              </p>
            </div>
            <Badge variant={node.restaurant_link_down ? 'warning' : 'success'}>
              {node.restaurant_link_down
                ? 'Starlink Outage Queue Active'
                : 'Normal Online Operation'}
            </Badge>
          </div>

          {node.registered_nodes.length === 0 ? (
            <div className="p-4 rounded-lg bg-stone-50 border border-stone-200 text-xs text-stone-600 space-y-1">
              <p className="font-semibold text-stone-800">
                No Local LAN Continuity Server Paired Yet
              </p>
              <p>
                The system is operating in Cloud-primary mode. When your restaurant local server is
                provisioned on the LAN, its heartbeat and sync checkpoints will appear here automatically.
              </p>
            </div>
          ) : (
            <div className="space-y-2">
              {node.registered_nodes.map((n) => (
                <div
                  key={n.node_id}
                  className="p-3 rounded-lg border border-stone-200 flex flex-wrap justify-between items-center text-xs"
                >
                  <div>
                    <span className="font-semibold text-stone-900">{n.node_id}</span>
                    {n.lan_ip && <span className="text-stone-500 ml-2">LAN IP: {n.lan_ip}</span>}
                  </div>
                  <div className="text-stone-600">
                    Pending Outbox: <strong>{n.pending_outbox_count}</strong> • Last Heartbeat:{' '}
                    <strong>{n.last_seen_at} UTC</strong>
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>
      )}
    </div>
  );
};
