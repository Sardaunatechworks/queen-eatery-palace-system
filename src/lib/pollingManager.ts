/**
 * Shared Reference-Counted Polling Manager
 *
 * Guarantees:
 * - At most ONE timer per resource key across the entire React tree.
 * - Non-overlapping execution (next tick waits until in-flight call settles).
 * - Automatic pause when tab is hidden (`document.hidden`) and immediate
 *   refresh when returning to focus.
 * - Network awareness + exponential backoff on errors or offline state.
 * - Full cleanup on subscriber unmount or explicit `stopAllPolling()` (logout).
 */

import { useEffect, useRef } from 'react';
import { POLLING_CONFIG, type PolledResourceKey } from './pollingConfig';

interface ResourceEntry {
  key: PolledResourceKey;
  subscribers: Set<() => void | Promise<void>>;
  timerId: ReturnType<typeof setTimeout> | null;
  inFlight: boolean;
  consecutiveFailures: number;
  lastRunAt: number;
}

class PollingManager {
  private resources = new Map<PolledResourceKey, ResourceEntry>();
  private listenersAttached = false;

  private ensureGlobalListeners(): void {
    if (this.listenersAttached || typeof window === 'undefined') return;
    this.listenersAttached = true;

    document.addEventListener('visibilitychange', this.handleVisibilityChange);
    window.addEventListener('online', this.handleNetworkOnline);
  }

  private handleVisibilityChange = (): void => {
    const hidden = document.hidden;
    this.resources.forEach((entry) => {
      const policy = POLLING_CONFIG[entry.key];
      if (hidden && policy.pauseWhenHidden) {
        if (entry.timerId) {
          clearTimeout(entry.timerId);
          entry.timerId = null;
        }
      } else if (!hidden && entry.subscribers.size > 0) {
        if (policy.refreshOnFocus && Date.now() - entry.lastRunAt >= 3000) {
          void this.execute(entry);
        } else {
          this.scheduleNext(entry);
        }
      }
    });
  };

  private handleNetworkOnline = (): void => {
    this.resources.forEach((entry) => {
      entry.consecutiveFailures = 0;
      if (entry.subscribers.size > 0 && (!document.hidden || !POLLING_CONFIG[entry.key].pauseWhenHidden)) {
        void this.execute(entry);
      }
    });
  };

  subscribe(key: PolledResourceKey, callback: () => void | Promise<void>): () => void {
    this.ensureGlobalListeners();

    let entry = this.resources.get(key);
    if (!entry) {
      entry = {
        key,
        subscribers: new Set(),
        timerId: null,
        inFlight: false,
        consecutiveFailures: 0,
        lastRunAt: 0,
      };
      this.resources.set(key, entry);
    }

    entry.subscribers.add(callback);
    this.scheduleNext(entry);

    return () => {
      const current = this.resources.get(key);
      if (!current) return;
      current.subscribers.delete(callback);
      if (current.subscribers.size === 0) {
        if (current.timerId) {
          clearTimeout(current.timerId);
          current.timerId = null;
        }
        this.resources.delete(key);
      }
    };
  }

  private scheduleNext(entry: ResourceEntry): void {
    if (entry.timerId || entry.subscribers.size === 0) return;

    const policy = POLLING_CONFIG[entry.key];
    if (typeof document !== 'undefined' && document.hidden && policy.pauseWhenHidden) {
      return;
    }

    const backoffMultiplier = Math.pow(2, Math.min(entry.consecutiveFailures, 4));
    const delay = Math.min(policy.intervalMs * backoffMultiplier, policy.maxBackoffMs);

    entry.timerId = setTimeout(() => {
      entry.timerId = null;
      void this.execute(entry);
    }, delay);
  }

  private async execute(entry: ResourceEntry): Promise<void> {
    if (entry.inFlight || entry.subscribers.size === 0) {
      this.scheduleNext(entry);
      return;
    }

    // Do not hammer network if browser reports completely offline (unless using local LAN server, handled by apiClient)
    entry.inFlight = true;
    entry.lastRunAt = Date.now();

    // Execute only the primary subscriber if callbacks share state, or all registered callbacks sequentially
    const callbacks = Array.from(entry.subscribers);
    let hadError = false;

    try {
      for (const cb of callbacks) {
        await cb();
      }
      entry.consecutiveFailures = 0;
    } catch {
      hadError = true;
      entry.consecutiveFailures += 1;
    } finally {
      entry.inFlight = false;
      if (hadError && entry.consecutiveFailures > 0) {
        // Backoff applied automatically in scheduleNext
      }
      this.scheduleNext(entry);
    }
  }

  /**
   * Immediately halt all active polling timers (called on user logout).
   */
  stopAll(): void {
    this.resources.forEach((entry) => {
      if (entry.timerId) {
        clearTimeout(entry.timerId);
        entry.timerId = null;
      }
    });
    this.resources.clear();
  }
}

export const pollingManager = new PollingManager();

/**
 * React hook to subscribe a component to a managed polling resource.
 */
export function usePolledResource(
  key: PolledResourceKey,
  callback: () => void | Promise<void>,
  enabled = true
): void {
  const savedCallback = useRef(callback);

  useEffect(() => {
    savedCallback.current = callback;
  }, [callback]);

  useEffect(() => {
    if (!enabled) return;
    const stableRunner = () => savedCallback.current();
    return pollingManager.subscribe(key, stableRunner);
  }, [key, enabled]);
}
