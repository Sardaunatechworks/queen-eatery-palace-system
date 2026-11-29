import React, { useState, useEffect, useCallback } from 'react';
import {
  Activity,
  Server,
  HardDrive,
  RefreshCw,
  AlertTriangle,
  CheckCircle2,
  Wifi,
  ShieldCheck,
  ArrowUpDown,
} from 'lucide-react';
import {
  getResilienceOverview,
  updateBandwidthSettings,
  retryFailedSyncEvents,
  resolveSyncConflict,
  type ResilienceOverviewData,
} from '../../services/resilienceService';
import { connectivityManager, useConnectivity } from '../../lib/connectivityManager';
import { usePolledResource } from '../../lib/pollingManager';
import { useUI } from '../../context/UIContext';
import { PageHeader, Badge, Button, Input } from '../../components/ui';

function formatBytes(bytes: number): string {
  if (!bytes || bytes <= 0) return '0 B';
  const units = ['B', 'KB', 'MB', 'GB'];
  let idx = 0;
  let val = bytes;
  while (val >= 1024 && idx < units.length - 1) {
    val /= 1024;
    idx++;
  }
  return `${val.toFixed(idx >= 2 ? 2 : 1)} ${units[idx]}`;
}

export const SystemHealthAndSync: React.FC = () => {
  const [data, setData] = useState<ResilienceOverviewData | null>(null);
  const [loading, setLoading] = useState(true);
  const [activeTab, setActiveTab] = useState<'bandwidth' | 'sync' | 'connectivity'>('bandwidth');
  const [savingSettings, setSavingSettings] = useState(false);
  const [retrying, setRetrying] = useState(false);

  // Editable bandwidth settings form
  const [planGb, setPlanGb] = useState('60');
  const [targetGb, setTargetGb] = useState('30');
  const [manualUsedGb, setManualUsedGb] = useState('');
  const [notes, setNotes] = useState('');

  const snap = useConnectivity();
  const { showToast } = useUI();

  const loadOverview = useCallback(async () => {
    try {
      const res = await getResilienceOverview();
      if (res.success && res.data) {
        setData(res.data);
        const s = res.data.bandwidth.settings;
        setPlanGb(String(s.plan_allocation_gb ?? 60));
        setTargetGb(String(s.target_budget_gb ?? 30));
        setManualUsedGb(s.manual_hosting_used_gb !== null ? String(s.manual_hosting_used_gb) : '');
        setNotes(s.notes || '');

        const outbox = res.data.sync.outbox_summary;
        const pendingTotal = (outbox.pending || 0) + (outbox.retrying || 0) + (outbox.processing || 0);
        connectivityManager.updateAdminSyncCounts(pendingTotal, res.data.sync.open_conflicts.length);
      }
    } catch (err: any) {
      console.error('Failed to load resilience overview:', err);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadOverview();
  }, [loadOverview]);

  usePolledResource('admin_sync_health', loadOverview);

  const handleSaveBandwidth = async (e: React.FormEvent) => {
    e.preventDefault();
    setSavingSettings(true);
    try {
      await updateBandwidthSettings({
        plan_allocation_gb: Number(planGb) || 60,
        target_budget_gb: Number(targetGb) || 30,
        manual_hosting_used_gb: manualUsedGb.trim() === '' ? null : Number(manualUsedGb),
        notes: notes.trim() || undefined,
      });
      showToast('Bandwidth settings updated', 'success');
      await loadOverview();
    } catch (err: any) {
      showToast(err.message || 'Failed to save bandwidth settings', 'error');
    } finally {
      setSavingSettings(false);
    }
  };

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
    const adminNote = window.prompt('Enter reconciliation note for audit log:', 'Verified stock / order ledger manually');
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
        <p className="text-xs text-stone-500 font-medium">Loading Resilience & Bandwidth Telemetry…</p>
      </div>
    );
  }

  const bw = data?.bandwidth;
  const sync = data?.sync;
  const node = data?.node;
  const alertLevel = bw?.summary.alert_level || 'normal';

  const alertBannerStyles: Record<string, string> = {
    normal: 'bg-emerald-50 border-emerald-200 text-emerald-900',
    warning: 'bg-amber-50 border-amber-200 text-amber-900',
    high: 'bg-orange-50 border-orange-300 text-orange-900',
    critical: 'bg-red-50 border-red-300 text-red-900',
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="System Health, Offline Sync & Bandwidth"
        description="Monitor DirectAdmin hosting bandwidth (30 GB target / 60 GB allocation), API response volume, and Local LAN continuity sync"
        actions={
          <Button
            variant="outline"
            size="sm"
            icon={<RefreshCw size={14} />}
            onClick={() => void loadOverview()}
          >
            Refresh Telemetry
          </Button>
        }
      />

      {/* Threshold Alert Strip */}
      {bw && (
        <div className={`p-4 rounded-xl border flex flex-wrap items-center justify-between gap-3 ${alertBannerStyles[alertLevel]}`}>
          <div className="flex items-center gap-2.5">
            {alertLevel === 'normal' ? <CheckCircle2 size={18} /> : <AlertTriangle size={18} />}
            <div className="text-xs sm:text-sm">
              <span className="font-semibold uppercase mr-2">[{alertLevel} usage]</span>
              Effective monthly usage: <strong>{bw.summary.effective_used_gb} GB</strong> —{' '}
              <strong>{bw.summary.pct_of_target_30gb}%</strong> of {bw.settings.target_budget_gb} GB efficiency target (
              <strong>{bw.summary.pct_of_plan_60gb}%</strong> of {bw.settings.plan_allocation_gb} GB hosting plan).
            </div>
          </div>
          <span className="text-xs font-medium opacity-80">
            Projected month-end: {bw.summary.projected_month_end_gb} GB
          </span>
        </div>
      )}

      {/* Tabs */}
      <div className="flex gap-2 border-b border-stone-200">
        {[
          { key: 'bandwidth', label: 'Bandwidth & API Traffic', icon: HardDrive },
          {
            key: 'sync',
            label: `Offline Sync & Reconciliation${sync?.open_conflicts.length ? ` (${sync.open_conflicts.length})` : ''}`,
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
              onClick={() => setActiveTab(t.key as any)}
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

      {/* TAB 1: BANDWIDTH MONITOR */}
      {activeTab === 'bandwidth' && bw && (
        <div className="space-y-6">
          {/* Clear Source Distinction Cards (Required by Spec Section 10.3 / 13) */}
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-1.5">
              <span className="text-[11px] font-semibold uppercase tracking-wider text-stone-500">
                1. DirectAdmin Actual Hosting Usage
              </span>
              <div className="text-2xl font-bold text-stone-900">
                {bw.summary.hosting_reported_gb !== null ? `${bw.summary.hosting_reported_gb} GB` : 'Not Entered'}
              </div>
              <p className="text-xs text-stone-500">
                {bw.settings.manual_updated_at
                  ? `Last entered from DirectAdmin: ${bw.settings.manual_updated_at} UTC`
                  : 'Enter your DirectAdmin Bandwidth Breakdown figure below for exact Apache+Upload accounting.'}
              </p>
            </div>

            <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-1.5">
              <span className="text-[11px] font-semibold uppercase tracking-wider text-stone-500">
                2. App-Measured PHP API Traffic (This Month)
              </span>
              <div className="text-2xl font-bold text-[#8B1E1E]">
                {formatBytes(bw.summary.app_measured_bytes)} ({bw.summary.app_measured_gb} GB)
              </div>
              <p className="text-xs text-stone-500">
                {bw.summary.month_requests.toLocaleString()} API requests • {bw.summary.month_errors.toLocaleString()} HTTP 4xx/5xx responses (excludes raw static `/uploads` hits).
              </p>
            </div>

            <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-1.5">
              <span className="text-[11px] font-semibold uppercase tracking-wider text-stone-500">
                3. Budget & Month-End Projection
              </span>
              <div className="text-2xl font-bold text-stone-900">
                {bw.summary.projected_month_end_gb} GB <span className="text-sm font-normal text-stone-500">est.</span>
              </div>
              <p className="text-xs text-stone-500">
                Remaining: <strong>{bw.summary.remaining_target_gb} GB</strong> of {bw.settings.target_budget_gb} GB target •{' '}
                <strong>{bw.summary.remaining_plan_gb} GB</strong> of {bw.settings.plan_allocation_gb} GB plan.
              </p>
            </div>
          </div>

          {/* Admin Configuration Form */}
          <form onSubmit={handleSaveBandwidth} className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-4">
            <h3 className="text-sm font-semibold text-stone-900">
              Configure Monthly Bandwidth Thresholds & DirectAdmin Figure
            </h3>
            <div className="grid grid-cols-1 sm:grid-cols-4 gap-4">
              <Input
                label="Hosting Plan Cap (GB)"
                type="number"
                step="0.5"
                value={planGb}
                onChange={(e) => setPlanGb(e.target.value)}
              />
              <Input
                label="Efficiency Target Budget (GB)"
                type="number"
                step="0.5"
                value={targetGb}
                onChange={(e) => setTargetGb(e.target.value)}
              />
              <Input
                label="DirectAdmin Reported Used (GB)"
                type="number"
                step="0.01"
                placeholder="e.g. 12.45"
                value={manualUsedGb}
                onChange={(e) => setManualUsedGb(e.target.value)}
              />
              <Input
                label="Audit Note (Optional)"
                placeholder="e.g. Go54 60GB upgrade"
                value={notes}
                onChange={(e) => setNotes(e.target.value)}
              />
            </div>
            <div className="flex justify-end">
              <Button type="submit" variant="primary" size="sm" disabled={savingSettings}>
                {savingSettings ? 'Saving…' : 'Save Bandwidth Settings'}
              </Button>
            </div>
          </form>

          {/* Module Breakdown + Top Endpoints */}
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-3">
              <h3 className="text-sm font-semibold text-stone-900">Traffic by Module (Current Month)</h3>
              {bw.module_breakdown.length === 0 ? (
                <p className="text-xs text-stone-500">No API requests recorded yet today.</p>
              ) : (
                <div className="space-y-2">
                  {bw.module_breakdown.map((m) => (
                    <div key={m.module_category} className="flex items-center justify-between text-xs py-1.5 border-b border-stone-100 last:border-0">
                      <div>
                        <span className="font-semibold text-stone-800 uppercase">{m.module_category}</span>
                        <span className="text-stone-400 ml-2">{Number(m.requests).toLocaleString()} reqs</span>
                      </div>
                      <span className="font-mono font-semibold text-stone-900">{formatBytes(Number(m.bytes_out))}</span>
                    </div>
                  ))}
                </div>
              )}
            </div>

            <div className="lg:col-span-2 bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-3 overflow-x-auto">
              <h3 className="text-sm font-semibold text-stone-900">Top 20 API Endpoints by Transferred Bytes</h3>
              <table className="w-full text-left text-xs">
                <thead>
                  <tr className="border-b border-stone-200 text-stone-500">
                    <th className="py-2 pr-3">Endpoint</th>
                    <th className="py-2 px-2">Requests</th>
                    <th className="py-2 px-2">Response Volume</th>
                    <th className="py-2 px-2">Avg / Max ms</th>
                    <th className="py-2 pl-2">Errors</th>
                  </tr>
                </thead>
                <tbody>
                  {bw.top_endpoints.map((ep, i) => (
                    <tr key={i} className="border-b border-stone-100 last:border-0">
                      <td className="py-2 pr-3 font-mono text-stone-800">
                        <span className="font-bold text-[#8B1E1E] mr-1.5">{ep.http_method}</span>
                        {ep.endpoint_key}
                      </td>
                      <td className="py-2 px-2">{Number(ep.requests).toLocaleString()}</td>
                      <td className="py-2 px-2 font-mono font-semibold">{formatBytes(Number(ep.bytes_out))}</td>
                      <td className="py-2 px-2 text-stone-500">
                        {ep.avg_ms} / {Math.round(Number(ep.max_ms))} ms
                      </td>
                      <td className="py-2 pl-2">
                        {Number(ep.errors) > 0 ? (
                          <span className="text-red-600 font-semibold">{ep.errors}</span>
                        ) : (
                          <span className="text-stone-400">0</span>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </div>
        </div>
      )}

      {/* TAB 2: OFFLINE SYNC & RECONCILIATION */}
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

          {/* Open Conflicts */}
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
                  <div key={conf.id} className="p-4 rounded-lg border border-red-200 bg-red-50/40 space-y-2 text-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span className="font-bold text-red-900 uppercase">
                        {conf.conflict_type.replace(/_/g, ' ')} • {conf.entity_type} ({conf.entity_uuid.slice(0, 8)})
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

      {/* TAB 3: CONNECTIVITY & STARLINK LOCAL NODE */}
      {activeTab === 'connectivity' && node && (
        <div className="bg-white p-5 rounded-xl border border-stone-200 shadow-xs space-y-4">
          <div className="flex items-center justify-between">
            <div>
              <h3 className="text-sm font-semibold text-stone-900 flex items-center gap-2">
                <Server size={16} className="text-[#8B1E1E]" />
                Server Topology & Starlink Continuity Status
              </h3>
              <p className="text-xs text-stone-500 mt-0.5">
                Current API Node: <strong className="uppercase">{node.role}</strong> ({node.node_id}) • Browser Active Target:{' '}
                <strong className="uppercase">{snap.activeOrigin}</strong>
              </p>
            </div>
            <Badge variant={node.restaurant_link_down ? 'warning' : 'success'}>
              {node.restaurant_link_down ? 'Starlink Outage Queue Active' : 'Normal Online Operation'}
            </Badge>
          </div>

          {node.registered_nodes.length === 0 ? (
            <div className="p-4 rounded-lg bg-stone-50 border border-stone-200 text-xs text-stone-600 space-y-1">
              <p className="font-semibold text-stone-800">No Local LAN Continuity Server Registered Yet</p>
              <p>
                The system is operating in optimised Cloud-only mode over Starlink. When your restaurant mini-PC arrives, deploy the turnkey bundle in{' '}
                <code>ops/local-server/</code> to enable automatic LAN POS/Kitchen failover.
              </p>
            </div>
          ) : (
            <div className="space-y-2">
              {node.registered_nodes.map((n) => (
                <div key={n.node_id} className="p-3 rounded-lg border border-stone-200 flex flex-wrap justify-between items-center text-xs">
                  <div>
                    <span className="font-semibold text-stone-900">{n.node_id}</span>
                    {n.lan_ip && <span className="text-stone-500 ml-2">LAN IP: {n.lan_ip}</span>}
                  </div>
                  <div className="text-stone-600">
                    Pending Outbox: <strong>{n.pending_outbox_count}</strong> • Last Heartbeat: <strong>{n.last_seen_at} UTC</strong>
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
