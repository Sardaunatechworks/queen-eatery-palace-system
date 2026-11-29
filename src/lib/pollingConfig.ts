/**
 * Centralised Polling & Stream Interval Configuration
 *
 * Single source of truth for all background data refresh intervals across
 * Queen's Palace Eatery & Event Hall. Tuned to stay well within a 30GB
 * monthly bandwidth budget while preserving real-time restaurant operations.
 */

export type PolledResourceKey =
  | 'kitchen_active_orders'
  | 'cashier_active_orders'
  | 'cashier_transactions'
  | 'admin_orders_list'
  | 'admin_dashboard_summary'
  | 'admin_notifications'
  | 'admin_sync_health'
  | 'customer_orders'
  | 'guest_order_tracking';

export interface ResourcePollPolicy {
  intervalMs: number;
  maxBackoffMs: number;
  pauseWhenHidden: boolean;
  refreshOnFocus: boolean;
}

export const POLLING_CONFIG: Record<PolledResourceKey, ResourcePollPolicy> = {
  kitchen_active_orders: {
    intervalMs: 8000,
    maxBackoffMs: 30000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
  cashier_active_orders: {
    intervalMs: 12000,
    maxBackoffMs: 45000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
  cashier_transactions: {
    intervalMs: 20000,
    maxBackoffMs: 60000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
  admin_orders_list: {
    intervalMs: 20000,
    maxBackoffMs: 60000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
  admin_dashboard_summary: {
    intervalMs: 90000,
    maxBackoffMs: 180000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
  admin_notifications: {
    intervalMs: 45000,
    maxBackoffMs: 120000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
  admin_sync_health: {
    intervalMs: 15000,
    maxBackoffMs: 60000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
  customer_orders: {
    intervalMs: 15000,
    maxBackoffMs: 60000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
  guest_order_tracking: {
    intervalMs: 10000,
    maxBackoffMs: 45000,
    pauseWhenHidden: true,
    refreshOnFocus: true,
  },
};
