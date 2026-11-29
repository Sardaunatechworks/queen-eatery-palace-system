import React, { createContext, useContext, useState, useCallback, useEffect } from 'react';
import { useAuth } from './AuthContext';
import { useSSE } from '../hooks/useSSE';
import { getActiveOrders } from '../services/orderService';
import { POLLING_CONFIG } from '../lib/pollingConfig';

interface OrdersStreamContextValue {
  activeOrders: any[];
  lastUpdatedAt: number;
  refreshActiveOrders: () => Promise<void>;
}

const OrdersStreamContext = createContext<OrdersStreamContextValue>({
  activeOrders: [],
  lastUpdatedAt: 0,
  refreshActiveOrders: async () => {},
});

export const useOrdersStream = () => useContext(OrdersStreamContext);

/**
 * Owns the SINGLE `/sse/orders` connection for the entire browser tab.
 * Eliminates duplicate SSE streams and redundant REST refetches across
 * GlobalOrderNotifier, CashierTerminal, and KitchenScreen.
 */
export const OrdersStreamProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { profile } = useAuth();
  const [activeOrders, setActiveOrders] = useState<any[]>([]);
  const [lastUpdatedAt, setLastUpdatedAt] = useState<number>(0);

  const isStaffOperationalRole =
    !!profile &&
    (profile.role === 'super_admin' ||
      profile.role === 'admin' ||
      profile.role === 'cashier' ||
      profile.role === 'kitchen');

  // Role-targeted view parameter trims unnecessary payload fields on Kitchen displays
  const streamView = profile?.role === 'kitchen' ? 'kitchen' : 'cashier';

  const handleOrdersSnapshot = useCallback((ordersList: any[]) => {
    if (Array.isArray(ordersList)) {
      setActiveOrders(ordersList);
      setLastUpdatedAt(Date.now());
    }
  }, []);

  const refreshActiveOrders = useCallback(async () => {
    if (!isStaffOperationalRole) return;
    try {
      const orders = await getActiveOrders();
      if (Array.isArray(orders)) {
        setActiveOrders(orders);
        setLastUpdatedAt(Date.now());
      }
    } catch {
      // Handled gracefully by connectivity / retry policy
    }
  }, [isStaffOperationalRole]);

  // Clear cached active orders immediately on logout
  useEffect(() => {
    if (!isStaffOperationalRole) {
      setActiveOrders([]);
      setLastUpdatedAt(0);
    }
  }, [isStaffOperationalRole]);

  useSSE({
    endpoint: `/sse/orders?view=${streamView}`,
    eventName: 'orders_update',
    onMessage: handleOrdersSnapshot,
    fallbackPoll: refreshActiveOrders,
    fallbackIntervalMs:
      profile?.role === 'kitchen'
        ? POLLING_CONFIG.kitchen_active_orders.intervalMs
        : POLLING_CONFIG.cashier_active_orders.intervalMs,
    enabled: isStaffOperationalRole,
  });

  return (
    <OrdersStreamContext.Provider value={{ activeOrders, lastUpdatedAt, refreshActiveOrders }}>
      {children}
    </OrdersStreamContext.Provider>
  );
};
