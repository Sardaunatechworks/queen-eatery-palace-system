# Online-First, Offline-Resilient System Architecture

## 1. Design Principles
- **Cloud-Primary Operation:** Under normal Starlink connectivity, client devices talk directly to the Vercel React SPA and DirectAdmin PHP 8.3 API (`NODE_ROLE=cloud`). Paystack webhooks, public remote ordering, and central reporting run on Cloud.
- **Local LAN Continuity (`NODE_ROLE=local`):** During Starlink or Cloud API outages, Cashier, Kitchen, Admin, and LAN QR devices fail over over restaurant Wi-Fi to a dedicated local server running the **exact same PHP 8.3 V2 codebase** and MySQL 8 schema.
- **Zero Divergent Business Rules:** `OrderService`, `PricingService`, `InventoryService`, and `GuestOrderService` power both Cloud and Local nodes.
- **Event-Driven Synchronisation:** Nodes never copy raw `.ibd`/SQL dumps or overwrite inventory counts blindly. Local mutations write atomically to `sync_outbox` and replay exact-once on Cloud through `sync_inbox_ledger`.

## 2. Topology
1. **Cloud Tier:** Vercel CDN (`queenspalaceeatery.com`) + DirectAdmin PHP 8.3/MySQL 8 (`api.queenspalaceeatery.com`).
2. **Restaurant LAN Tier:** Starlink Dish → Starlink Ethernet Adapter → Managed Router (VLAN 10 Staff `192.168.10.0/24`, VLAN 20 Guest `192.168.20.0/24`) → Local Ubuntu LTS Server (`192.168.10.10` / `pos.queenspalace.lan`) on UPS.
3. **Client Tier:** React 19 SPA with PWA App-Shell Service Worker (`public/sw.js`), `connectivityManager.ts` active health prober, shared `OrdersStreamProvider`, and `pollingManager.ts`.
