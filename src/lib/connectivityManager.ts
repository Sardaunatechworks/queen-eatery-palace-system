/**
 * Central Connectivity Manager & API Origin Resolver
 *
 * Online-first architecture:
 * - Uses Cloud API (`VITE_API_URL`) whenever healthy.
 * - Fails over automatically to the restaurant's Local LAN Server when Cloud/WAN is
 *   unreachable (if a Local LAN origin is configured or the SPA is served directly from LAN).
 * - Never relies on `navigator.onLine` alone — executes active `/api/v2/health` probes.
 * - Never switches origin mid-flight for an in-progress transaction.
 */

import { useEffect, useState } from 'react';
import { setDynamicMediaOrigin } from '../utils/media';
import { flushOfflineOrderQueue, getOfflineOrderQueue } from './offlineQueue';

export type ConnectivityState =
  | 'online_synced'
  | 'online_pending_sync'
  | 'cloud_down_local_active'
  | 'offline_local_active'
  | 'local_unavailable'
  | 'synchronising'
  | 'sync_conflict_review';

export interface ConnectivitySnapshot {
  state: ConnectivityState;
  activeOrigin: 'cloud' | 'local';
  activeBaseUrl: string;
  cloudHealthy: boolean;
  localHealthy: boolean;
  localConfiguredUrl: string | null;
  pendingOutboxCount: number;
  openConflictCount: number;
  restaurantLinkDownOnCloud: boolean;
  lastCheckedAt: number;
}

const CLOUD_BASE_URL = (
  (import.meta.env?.VITE_API_URL as string | undefined) || 'https://api.queenspalaceeatery.com'
).replace(/\/+$/, '');

const LOCAL_URL_STORAGE_KEY = 'qep_local_lan_api_url';
const DEVICE_ID_STORAGE_KEY = 'qep_origin_device_id';

function detectInitialLocalUrl(): string | null {
  if (typeof window === 'undefined') return null;

  // 1. Explicit admin/tablet pairing override in localStorage
  try {
    const saved = localStorage.getItem(LOCAL_URL_STORAGE_KEY);
    if (saved && saved.trim().startsWith('http')) {
      return saved.trim().replace(/\/+$/, '');
    }
  } catch {}

  // 2. Build-time env variable if provided
  const envLocal = (import.meta.env.VITE_LOCAL_API_URL as string) || '';
  if (envLocal.trim().startsWith('http')) {
    return envLocal.trim().replace(/\/+$/, '');
  }

  // 3. If the SPA itself was loaded directly from the Local LAN Server (RFC1918 / .lan / .local)
  const host = window.location.hostname;
  if (
    host !== 'localhost' &&
    host !== '127.0.0.1' &&
    !host.endsWith('queenspalaceeatery.com') &&
    !host.endsWith('.vercel.app')
  ) {
    return window.location.origin.replace(/\/+$/, '');
  }

  return null;
}

export function generateUuidV4(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0;
    const v = c === 'x' ? r : (r & 0x3) | 0x8;
    return v.toString(16);
  });
}

class ConnectivityManager {
  private snapshot: ConnectivitySnapshot = {
    state: 'online_synced',
    activeOrigin: 'cloud',
    activeBaseUrl: CLOUD_BASE_URL,
    cloudHealthy: true,
    localHealthy: false,
    localConfiguredUrl: detectInitialLocalUrl(),
    pendingOutboxCount: 0,
    openConflictCount: 0,
    restaurantLinkDownOnCloud: false,
    lastCheckedAt: 0,
  };

  private listeners = new Set<(snap: ConnectivitySnapshot) => void>();
  private probeTimer: ReturnType<typeof setInterval> | null = null;
  private probing = false;
  private started = false;

  constructor() {
    // If booted directly from the Local LAN Server hostname/IP, start on local origin immediately
    if (typeof window !== 'undefined') {
      const host = window.location.hostname;
      const bootedFromLanHost =
        host !== 'localhost' &&
        host !== '127.0.0.1' &&
        !host.endsWith('queenspalaceeatery.com') &&
        !host.endsWith('.vercel.app');

      if (bootedFromLanHost && this.snapshot.localConfiguredUrl) {
        this.snapshot.activeOrigin = 'local';
        this.snapshot.activeBaseUrl = this.snapshot.localConfiguredUrl;
        setDynamicMediaOrigin(this.snapshot.localConfiguredUrl);
      }
    }
  }

  start(): void {
    if (this.started || typeof window === 'undefined') return;
    this.started = true;

    void this.probeNow();
    this.probeTimer = setInterval(() => {
      if (!document.hidden) {
        void this.probeNow();
      }
    }, 25000);

    window.addEventListener('online', () => void this.probeNow());
    window.addEventListener('offline', () => void this.probeNow());
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden && Date.now() - this.snapshot.lastCheckedAt > 15000) {
        void this.probeNow();
      }
    });
  }

  getSnapshot(): ConnectivitySnapshot {
    return this.snapshot;
  }

  getActiveApiBaseUrl(): string {
    return this.snapshot.activeBaseUrl;
  }

  getCloudBaseUrl(): string {
    return CLOUD_BASE_URL;
  }

  getDeviceId(): string {
    if (typeof window === 'undefined') return 'server';
    try {
      let id = localStorage.getItem(DEVICE_ID_STORAGE_KEY);
      if (!id) {
        id = 'dev-' + generateUuidV4().slice(0, 12);
        localStorage.setItem(DEVICE_ID_STORAGE_KEY, id);
      }
      return id;
    } catch {
      return 'browser-session';
    }
  }

  setLocalLanUrl(url: string | null): void {
    const cleaned = url && url.trim() ? url.trim().replace(/\/+$/, '') : null;
    try {
      if (cleaned) {
        localStorage.setItem(LOCAL_URL_STORAGE_KEY, cleaned);
      } else {
        localStorage.removeItem(LOCAL_URL_STORAGE_KEY);
      }
    } catch {}

    this.snapshot = {
      ...this.snapshot,
      localConfiguredUrl: cleaned,
    };
    this.emit();
    void this.probeNow();
  }

  updateAdminSyncCounts(pendingOutbox: number, openConflicts: number): void {
    const next = {
      ...this.snapshot,
      pendingOutboxCount: pendingOutbox + getOfflineOrderQueue().length,
      openConflictCount: openConflicts,
    };
    next.state = this.computeState(next);
    this.snapshot = next;
    this.emit();
  }

  syncBrowserQueueCount(): void {
    const next = {
      ...this.snapshot,
      pendingOutboxCount: getOfflineOrderQueue().length,
    };
    next.state = this.computeState(next);
    this.snapshot = next;
    this.emit();
  }

  reportNetworkFailure(): void {
    // Trigger an out-of-band health probe if a regular API call failed at network level
    if (!this.probing && Date.now() - this.snapshot.lastCheckedAt > 4000) {
      void this.probeNow();
    }
  }

  async probeNow(): Promise<ConnectivitySnapshot> {
    if (this.probing) return this.snapshot;
    this.probing = true;

    try {
      const localUrl = this.snapshot.localConfiguredUrl;
      const [cloudRes, localRes] = await Promise.all([
        this.checkEndpointHealth(CLOUD_BASE_URL, 10000),
        localUrl ? this.checkEndpointHealth(localUrl, 3500) : Promise.resolve(null),
      ]);

      const cloudOk = !!cloudRes?.ok;
      const localOk = !!localRes?.ok;
      let browserQueueCount = getOfflineOrderQueue().length;

      let activeOrigin: 'cloud' | 'local' = 'cloud';
      let activeBaseUrl = CLOUD_BASE_URL;

      // Online-first resolution: prefer Cloud when healthy; fail over to Local LAN when Cloud is down
      if (cloudOk) {
        activeOrigin = 'cloud';
        activeBaseUrl = CLOUD_BASE_URL;
        setDynamicMediaOrigin(null);
      } else if (localOk && localUrl) {
        activeOrigin = 'local';
        activeBaseUrl = localUrl;
        setDynamicMediaOrigin(localUrl);
      }

      // Automatically flush browser-queued offline cash orders when any API origin is healthy
      if ((cloudOk || localOk) && browserQueueCount > 0 && typeof document !== 'undefined') {
        const match = document.cookie.match(/(?:^|;\s*)qep_csrf_token=([^;]+)/);
        const csrf = match ? decodeURIComponent(match[1]) : null;
        const flushed = await flushOfflineOrderQueue(activeBaseUrl, csrf, this.getDeviceId());
        browserQueueCount = flushed.remaining;
      }

      const serverPending =
        typeof localRes?.pendingOutbox === 'number' ? localRes.pendingOutbox : 0;
      const pendingOutbox = serverPending + browserQueueCount;

      const next: ConnectivitySnapshot = {
        ...this.snapshot,
        activeOrigin,
        activeBaseUrl,
        cloudHealthy: cloudOk,
        localHealthy: localOk,
        pendingOutboxCount: pendingOutbox,
        restaurantLinkDownOnCloud: !!cloudRes?.restaurantLinkDown,
        lastCheckedAt: Date.now(),
      };
      next.state = this.computeState(next);

      this.snapshot = next;
      this.emit();
      return next;
    } finally {
      this.probing = false;
    }
  }

  subscribe(listener: (snap: ConnectivitySnapshot) => void): () => void {
    this.start();
    this.listeners.add(listener);
    listener(this.snapshot);
    return () => {
      this.listeners.delete(listener);
    };
  }

  private computeState(s: ConnectivitySnapshot): ConnectivityState {
    if (s.openConflictCount > 0) {
      return 'sync_conflict_review';
    }
    if (s.cloudHealthy && s.pendingOutboxCount > 0) {
      return s.localHealthy ? 'synchronising' : 'online_pending_sync';
    }
    if (s.cloudHealthy) {
      return 'online_synced';
    }
    if (s.localHealthy) {
      const browserOffline = typeof navigator !== 'undefined' && navigator.onLine === false;
      return browserOffline ? 'offline_local_active' : 'cloud_down_local_active';
    }
    return 'local_unavailable';
  }

  private async checkEndpointHealth(
    baseUrl: string,
    timeoutMs: number
  ): Promise<{ ok: boolean; pendingOutbox?: number; restaurantLinkDown?: boolean } | null> {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    try {
      const res = await fetch(`${baseUrl}/api/v2/health`, {
        method: 'GET',
        credentials: 'omit',
        cache: 'no-store',
        signal: controller.signal,
      });
      if (!res.ok) return { ok: false };
      const body = await res.json().catch(() => null);
      if (!body || !body.success) return { ok: false };
      return {
        ok: body.data?.db_ok !== false,
        pendingOutbox: Number(body.data?.pending_outbox ?? 0),
        restaurantLinkDown: Boolean(body.data?.restaurant_link_down),
      };
    } catch {
      return { ok: false };
    } finally {
      clearTimeout(timer);
    }
  }

  private emit(): void {
    this.listeners.forEach((cb) => cb(this.snapshot));
  }
}

export const connectivityManager = new ConnectivityManager();

export function useConnectivity(): ConnectivitySnapshot {
  const [snap, setSnap] = useState<ConnectivitySnapshot>(() => connectivityManager.getSnapshot());

  useEffect(() => {
    return connectivityManager.subscribe(setSnap);
  }, []);

  return snap;
}
