# Windows 11 Single-Workstation PWA Deployment Guide

## 1. Prerequisites
- Windows 11 workstation with Google Chrome or Microsoft Edge (latest stable).
- Stable initial internet connection (Starlink) for first-time PWA install and Cloud login.
- No XAMPP, local PHP, or local MySQL installation is needed.

## 2. Installation Steps
1. Open `https://www.queenspalaceeatery.com` in Chrome or Edge.
2. Click the **Install Queen's Palace Eatery** icon in the address bar (or **Menu -> Apps -> Install this site as an app**).
3. Pin the installed PWA to the Windows 11 Taskbar for one-click startup.
4. Sign in online as Cashier or Admin:
   - Wait 5–10 seconds for the initial catalog, categories, inventory, and pricing snapshot to sync into IndexedDB.
   - Optionally open **Profile Settings** and configure a 4–8 digit **Offline Terminal Unlock PIN**.
5. Verify **Admin -> System Health & Sync** shows **Persistent: Yes** (or **Best-effort**; Chrome grants persistence automatically once installed as a PWA).

## 3. Daily Operations
- Leave the PWA installed; updates are announced via the non-destructive **Update Available** banner (`PwaUpdateBanner.tsx`).
- Export a periodic JSON backup from **Admin -> System Health & Sync -> Export Local Backup** before clearing browser data or migrating to a new Windows 11 PC.
