import React, { createContext, useContext, useEffect, useState, useCallback, useRef } from 'react';
import { apiClient, clearApiCache } from '../lib/apiClient';
import { pollingManager } from '../lib/pollingManager';
import { useSSE } from '../hooks/useSSE';
import { requestPersistentStorage } from '../db/qepDatabase';
import {
  clearOfflineStaffSessions,
  getValidOfflineStaffSession,
  saveOfflineStaffSnapshot,
} from '../auth/offlineAuth';
import { syncEngine } from '../sync/syncEngine';
import type { UserProfile, ApiResponse, UserRole, UserPermissions } from '../types';

export type { UserProfile, UserRole, UserPermissions };

interface AuthContextType {
  user: UserProfile | null;
  profile: UserProfile | null;
  loading: boolean;
  signOut: () => Promise<void>;
  login: (profile: UserProfile) => void;
  isStaff: boolean;
  isAdmin: boolean;
  isSuperAdmin: boolean;
  hasPermission: (permission: string) => boolean;
  refreshSession: () => Promise<void>;
}

const AuthContext = createContext<AuthContextType>({
  user: null,
  profile: null,
  loading: true,
  signOut: async () => {},
  login: () => {},
  isStaff: false,
  isAdmin: false,
  isSuperAdmin: false,
  hasPermission: () => false,
  refreshSession: async () => {},
});

export const useAuth = () => useContext(AuthContext);

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [user, setUser] = useState<UserProfile | null>(null);
  const [loading, setLoading] = useState(true);

  // Authenticate user profile in state (tokens are managed in HttpOnly cookies)
  const login = useCallback((profile: UserProfile) => {
    setUser(profile);
    void saveOfflineStaffSnapshot(profile);
    void requestPersistentStorage();
    syncEngine.start();
    void syncEngine.syncNow('startup');
  }, []);

  const signOut = useCallback(async () => {
    pollingManager.stopAll();
    syncEngine.stop();
    clearApiCache();
    await clearOfflineStaffSessions().catch(() => {});
    try {
      await apiClient.post('/auth/logout').catch(() => {});
    } finally {
      setUser(null);
    }
  }, []);

  // Deduplication and debounce refs for verifySession
  const verifyingRef = useRef(false);
  const lastVerifyRef = useRef(0);
  const VERIFY_DEBOUNCE_MS = 5000; // Minimum 5s between verify calls

  // Initialize and restore auth state via HttpOnly cookie session (or bounded offline snapshot if unreachable)
  const verifySession = useCallback(async () => {
    const hasSessionCookie =
      typeof document !== 'undefined' && /(?:^|;\s*)qep_csrf_token=/.test(document.cookie);

    if (!hasSessionCookie) {
      // Check if an unexpired offline staff session exists when browser is offline
      const offlineSession = await getValidOfflineStaffSession().catch(() => null);
      if (offlineSession && typeof navigator !== 'undefined' && navigator.onLine === false && !offlineSession.pinHash) {
        setUser({
          uid: offlineSession.userId,
          name: offlineSession.name,
          email: offlineSession.email,
          phone: '',
          role: offlineSession.role as UserRole,
          roleDisplay: offlineSession.roleDisplay,
          status: offlineSession.status as UserProfile['status'],
          permissions: offlineSession.permissions,
        });
        syncEngine.start();
      } else {
        setUser(null);
      }
      setLoading(false);
      return;
    }

    // Debounce: skip if verified within the last 5 seconds
    const now = Date.now();
    if (now - lastVerifyRef.current < VERIFY_DEBOUNCE_MS) return;

    // Deduplicate: skip if already verifying
    if (verifyingRef.current) return;
    verifyingRef.current = true;
    lastVerifyRef.current = now;

    try {
      const response = await apiClient.get<ApiResponse<{ profile: UserProfile }>>('/auth/me');
      if (response.success && response.data?.profile) {
        setUser(response.data.profile);
        void saveOfflineStaffSnapshot(response.data.profile);
        void requestPersistentStorage();
        syncEngine.start();
        void syncEngine.syncNow('startup');
      } else {
        setUser(null);
      }
    } catch (err: any) {
      // If throttled by rate limiter, retain current state and do not clear session
      if (err?.status === 429) {
        return;
      }

      // If Cloud is unreachable (network/timeout), keep bounded offline staff session if valid
      if (!err?.status || err?.status >= 500) {
        const offlineSession = await getValidOfflineStaffSession().catch(() => null);
        if (offlineSession) {
          setUser({
            uid: offlineSession.userId,
            name: offlineSession.name,
            email: offlineSession.email,
            phone: '',
            role: offlineSession.role as UserRole,
            roleDisplay: offlineSession.roleDisplay,
            status: offlineSession.status as UserProfile['status'],
            permissions: offlineSession.permissions,
          });
          syncEngine.start();
          return;
        }
      }

      // Only clear user on actual 401 Unauthorized session expiration
      if (err?.status === 401) {
        await clearOfflineStaffSessions().catch(() => {});
        setUser(null);
      }
    } finally {
      verifyingRef.current = false;
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    verifySession();
  }, [verifySession]);

  // Real-time SSE profile and permissions stream (60s cadence + Last-Event-ID heartbeat)
  useSSE({
    endpoint: '/sse/profile',
    eventName: 'profile_update',
    enabled: !!user,
    fallbackIntervalMs: 60000,
    onMessage: (profileData: any) => {
      if (profileData && profileData.uid) {
        if (profileData.status && profileData.status !== 'active') {
          void signOut();
          return;
        }
        setUser((prev) => {
          if (!prev) return profileData;
          // Sync if permissions, role, status or photo changed
          if (
            JSON.stringify(prev.permissions) !== JSON.stringify(profileData.permissions) ||
            prev.role !== profileData.role ||
            prev.status !== profileData.status ||
            prev.name !== profileData.name
          ) {
            return { ...prev, ...profileData };
          }
          return prev;
        });
      }
    },
  });

  // Cross-tab synchronization via BroadcastChannel
  useEffect(() => {
    let channel: BroadcastChannel | null = null;
    try {
      if (typeof window !== 'undefined' && 'BroadcastChannel' in window) {
        channel = new BroadcastChannel('qep_auth_channel');
        channel.onmessage = (event) => {
          if (event.data?.type === 'PERMISSIONS_UPDATED' || event.data?.type === 'AUTH_STATE_CHANGED') {
            if (!event.data.userId || String(event.data.userId) === String(user?.uid)) {
              verifySession();
            }
          }
        };
      }
    } catch {
      // Ignore in unsupported environments
    }

    return () => {
      channel?.close();
    };
  }, [user?.uid, verifySession]);

  // Multi-tab sync & Page Visibility: re-verify session when tab becomes visible
  useEffect(() => {
    const handleVisibility = () => {
      if (!document.hidden) {
        verifySession();
      }
    };

    document.addEventListener('visibilitychange', handleVisibility);
    return () => document.removeEventListener('visibilitychange', handleVisibility);
  }, [verifySession]);

  const isStaff = !!user && ['super_admin', 'admin', 'cashier', 'kitchen'].includes(user.role);
  const isAdmin = !!user && ['super_admin', 'admin'].includes(user.role);
  const isSuperAdmin = !!user && user.role === 'super_admin';

  const hasPermission = useCallback(
    (permission: string): boolean => {
      if (!user) return false;
      if (user.role === 'super_admin' || user.role === 'admin') return true;
      if (!user.permissions) return false;

      // Direct check
      if (user.permissions[permission] !== undefined) {
        return !!user.permissions[permission];
      }

      // Check common alias translations
      const aliases: Record<string, string[]> = {
        manageOrders: ['orders.view', 'orders.create', 'orders.update_status'],
        manageInventory: ['inventory.view', 'inventory.adjust'],
        manageMenu: ['menu.view', 'menu.create', 'menu.edit'],
        manageReports: ['reports.view', 'reports.export'],
        manageCMS: ['cms.view', 'cms.edit'],
        manageNotifications: ['notifications.view', 'notifications.manage'],
        manageStaff: ['staff.view', 'staff.manage_permissions'],
        viewDashboard: ['reports.view', 'orders.view', 'dashboard.view'],
      };

      if (aliases[permission]) {
        return aliases[permission].some((k) => !!user.permissions[k]);
      }

      return false;
    },
    [user]
  );

  return (
    <AuthContext.Provider
      value={{
        user,
        profile: user,
        loading,
        signOut,
        login,
        isStaff,
        isAdmin,
        isSuperAdmin,
        hasPermission,
        refreshSession: verifySession,
      }}
    >
      {children}
    </AuthContext.Provider>
  );
};
