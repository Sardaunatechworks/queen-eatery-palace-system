<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 Health, Sync & Admin Resilience Routes
 */

declare(strict_types=1);

use App\Controllers\SyncController;

route('GET', '/health', fn() => (new SyncController())->health());

// Mutual-HMAC Local Server <-> Cloud Synchronisation Endpoints
route('POST', '/sync/heartbeat', fn() => (new SyncController())->heartbeat());
route('POST', '/sync/push', fn() => (new SyncController())->push());
route('POST', '/sync/browser-push', fn() => (new SyncController())->browserPush());
route('GET', '/sync/pull', fn() => (new SyncController())->pull());

// Admin-Only Resilience & Bandwidth Monitoring Endpoints
route('GET', '/admin/resilience/overview', fn() => (new SyncController())->adminOverview());
route('PUT', '/admin/bandwidth/settings', fn() => (new SyncController())->updateBandwidthSettings());
route('POST', '/admin/sync/retry', fn() => (new SyncController())->retryFailedEvents());
route('POST', '/admin/sync/resolve-conflict', fn() => (new SyncController())->resolveConflict());
