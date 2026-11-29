import React, { useState } from 'react';
import { Wifi, WifiOff, RefreshCw, AlertTriangle, Server, CheckCircle2 } from 'lucide-react';
import {
  connectivityManager,
  useConnectivity,
  type ConnectivityState,
} from '../lib/connectivityManager';
import { useAuth } from '../context/AuthContext';

const STATE_META: Record<
  ConnectivityState,
  { label: string; shortLabel: string; classes: string; dotClass: string; icon: React.ElementType }
> = {
  online_synced: {
    label: 'Online & Synchronised',
    shortLabel: 'Online',
    classes: 'bg-emerald-50 text-emerald-800 border-emerald-200',
    dotClass: 'bg-emerald-500',
    icon: CheckCircle2,
  },
  online_pending_sync: {
    label: 'Online • Pending Sync',
    shortLabel: 'Pending Sync',
    classes: 'bg-amber-50 text-amber-800 border-amber-200',
    dotClass: 'bg-amber-500 animate-pulse',
    icon: RefreshCw,
  },
  synchronising: {
    label: 'Synchronising with Cloud…',
    shortLabel: 'Syncing…',
    classes: 'bg-sky-50 text-sky-800 border-sky-200',
    dotClass: 'bg-sky-500 animate-ping',
    icon: RefreshCw,
  },
  cloud_down_local_active: {
    label: 'Cloud Unavailable • Local LAN Active',
    shortLabel: 'Local LAN',
    classes: 'bg-amber-50 text-amber-900 border-amber-300',
    dotClass: 'bg-amber-500',
    icon: Server,
  },
  offline_local_active: {
    label: 'Internet Offline • Local LAN Operation',
    shortLabel: 'LAN Offline Mode',
    classes: 'bg-amber-50 text-amber-900 border-amber-300',
    dotClass: 'bg-amber-600',
    icon: Server,
  },
  local_unavailable: {
    label: 'Connection Lost • Retrying…',
    shortLabel: 'Offline',
    classes: 'bg-red-50 text-red-800 border-red-200',
    dotClass: 'bg-red-500 animate-pulse',
    icon: WifiOff,
  },
  sync_conflict_review: {
    label: 'Sync Conflict • Admin Review Needed',
    shortLabel: 'Sync Review',
    classes: 'bg-red-50 text-red-800 border-red-300',
    dotClass: 'bg-red-600 animate-pulse',
    icon: AlertTriangle,
  },
};

export const ConnectivityStatusPill: React.FC = () => {
  const snap = useConnectivity();
  const { isAdmin } = useAuth();
  const [open, setOpen] = useState(false);
  const [lanInput, setLanInput] = useState(snap.localConfiguredUrl || '');
  const [checking, setChecking] = useState(false);

  const meta = STATE_META[snap.state] || STATE_META.online_synced;
  const Icon = meta.icon;

  const handleCheckNow = async () => {
    setChecking(true);
    try {
      await connectivityManager.probeNow();
    } finally {
      setChecking(false);
    }
  };

  const handleSaveLanUrl = (e: React.FormEvent) => {
    e.preventDefault();
    connectivityManager.setLocalLanUrl(lanInput.trim() || null);
    setOpen(false);
  };

  return (
    <div className="relative">
      <button
        type="button"
        onClick={() => {
          setLanInput(snap.localConfiguredUrl || '');
          setOpen((v) => !v);
        }}
        className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md border text-xs font-medium transition-colors ${meta.classes}`}
        title={meta.label}
      >
        <span className={`w-2 h-2 rounded-full ${meta.dotClass}`} />
        <Icon size={13} className="shrink-0 hidden sm:inline" />
        <span className="hidden md:inline">{meta.label}</span>
        <span className="md:hidden">{meta.shortLabel}</span>
        {snap.pendingOutboxCount > 0 && (
          <span className="ml-0.5 px-1.5 py-0.2 rounded bg-black/10 text-[10px] font-bold">
            {snap.pendingOutboxCount}
          </span>
        )}
      </button>

      {open && (
        <div className="absolute right-0 mt-2 w-80 bg-white rounded-xl shadow-lg border border-stone-200 p-4 z-50 text-xs space-y-3">
          <div className="flex items-center justify-between border-b border-stone-100 pb-2">
            <span className="font-semibold text-stone-900 flex items-center gap-1.5">
              <Wifi size={14} className="text-[#8B1E1E]" />
              Connectivity & Continuity
            </span>
            <button
              type="button"
              onClick={handleCheckNow}
              disabled={checking}
              className="text-[11px] font-medium text-[#8B1E1E] hover:underline flex items-center gap-1"
            >
              <RefreshCw size={11} className={checking ? 'animate-spin' : ''} />
              Test Now
            </button>
          </div>

          <div className="space-y-1.5 text-stone-600">
            <div className="flex justify-between">
              <span>Active Target:</span>
              <span className="font-semibold text-stone-900 uppercase">{snap.activeOrigin}</span>
            </div>
            <div className="flex justify-between">
              <span>Cloud API:</span>
              <span className={snap.cloudHealthy ? 'text-emerald-700 font-medium' : 'text-red-600 font-medium'}>
                {snap.cloudHealthy ? 'Reachable' : 'Unreachable'}
              </span>
            </div>
            <div className="flex justify-between">
              <span>Local LAN Server:</span>
              <span className={snap.localHealthy ? 'text-emerald-700 font-medium' : 'text-stone-400'}>
                {snap.localConfiguredUrl
                  ? snap.localHealthy
                    ? 'Online (LAN)'
                    : 'Unreachable'
                  : 'Not Paired'}
              </span>
            </div>
            {snap.pendingOutboxCount > 0 && (
              <div className="flex justify-between text-amber-700 font-medium">
                <span>Pending Local Sync:</span>
                <span>{snap.pendingOutboxCount} event(s)</span>
              </div>
            )}
          </div>

          {snap.activeOrigin === 'local' && (
            <div className="p-2 rounded-lg bg-amber-50 border border-amber-200 text-amber-900 text-[11px] leading-snug">
              Operating on restaurant Local LAN server. Cash orders and kitchen updates are saved locally and will sync automatically when Starlink internet returns. Online Paystack payments are paused while offline.
            </div>
          )}

          {isAdmin && (
            <form onSubmit={handleSaveLanUrl} className="pt-2 border-t border-stone-100 space-y-1.5">
              <label className="block text-[11px] font-medium text-stone-700">
                Local LAN Server URL (Optional Failover)
              </label>
              <input
                type="url"
                value={lanInput}
                onChange={(e) => setLanInput(e.target.value)}
                placeholder="https://pos.queenspalace.lan"
                className="w-full px-2.5 py-1.5 text-xs border border-stone-300 rounded-md focus:outline-none focus:border-[#8B1E1E]"
              />
              <div className="flex justify-end gap-2 pt-1">
                <button
                  type="button"
                  onClick={() => setOpen(false)}
                  className="px-2.5 py-1 text-stone-500 hover:text-stone-800"
                >
                  Close
                </button>
                <button
                  type="submit"
                  className="px-3 py-1 bg-[#8B1E1E] text-white rounded-md font-medium hover:bg-[#731818]"
                >
                  Save Pairing
                </button>
              </div>
            </form>
          )}
        </div>
      )}
    </div>
  );
};
