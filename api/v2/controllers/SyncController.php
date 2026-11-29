<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 Sync, Health & Bandwidth Admin Controller
 *
 * Exposes:
 * - Public health probe (`GET /api/v2/health`) for active client connectivity checks
 * - Mutual-HMAC node sync endpoints (`POST /sync/push`, `GET /sync/pull`, `POST /sync/heartbeat`)
 * - Admin-only Resilience & Bandwidth Console APIs (`/admin/resilience/*`, `/admin/bandwidth/*`, `/admin/sync/*`)
 */

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Helpers\Response;
use App\Middleware\AuthMiddleware;
use App\Middleware\RoleMiddleware;
use App\Services\AuditService;
use App\Services\RequestMetricsService;
use App\Services\SyncService;
use PDO;

class SyncController
{
    /**
     * GET /api/v2/health — Active connectivity probe (public, lightweight, non-cached).
     */
    public function health(): void
    {
        $dbOk = false;
        $restaurantOffline = false;
        $pendingOutbox = 0;

        try {
            $db = Database::getConnection();
            $db->query('SELECT 1');
            $dbOk = true;
            $restaurantOffline = SyncService::isRestaurantLinkOffline($db);

            if (SyncService::isLocalNode()) {
                SyncService::ensureSyncSchema($db);
                $pendingOutbox = (int) $db->query("
                    SELECT COUNT(*) FROM sync_outbox WHERE status IN ('pending', 'retrying', 'processing')
                ")->fetchColumn();
            }
        } catch (\Throwable $e) {
            $dbOk = false;
        }

        Response::success([
            'status'               => $dbOk ? 'healthy' : 'degraded',
            'node_role'            => SyncService::getNodeRole(),
            'node_id'              => SyncService::getNodeId(),
            'db_ok'                => $dbOk,
            'restaurant_link_down' => $restaurantOffline,
            'pending_outbox'       => $pendingOutbox,
            'version'              => defined('QEP_VERSION') ? QEP_VERSION : '2.0.0',
            'server_time_utc'      => gmdate('c'),
        ], 'Health check OK');
    }

    /**
     * POST /api/v2/sync/heartbeat — Local LAN worker liveness report to Cloud.
     */
    public function heartbeat(): void
    {
        $rawBody = (string) file_get_contents('php://input');
        $auth = SyncService::verifyNodeSignature('POST', $_SERVER['REQUEST_URI'] ?? '/sync/heartbeat', $rawBody);
        if (!$auth['valid']) {
            Response::unauthorized($auth['message']);
        }

        $input = json_decode($rawBody, true) ?: [];
        $db = Database::getConnection();
        SyncService::ensureSyncSchema($db);

        $stmt = $db->prepare('
            INSERT INTO local_node_heartbeats
                (node_id, lan_ip, app_version, pending_outbox_count, enforce_outage_queue, last_seen_at)
            VALUES
                (:nid, :ip, :ver, :pending, 1, UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE
                lan_ip               = VALUES(lan_ip),
                app_version          = VALUES(app_version),
                pending_outbox_count = VALUES(pending_outbox_count),
                last_seen_at         = UTC_TIMESTAMP()
        ');
        $stmt->execute([
            'nid'     => $auth['node_id'],
            'ip'      => isset($input['lan_ip']) ? substr((string) $input['lan_ip'], 0, 64) : null,
            'ver'     => isset($input['version']) ? substr((string) $input['version'], 0, 32) : QEP_VERSION,
            'pending' => max(0, (int) ($input['pending_outbox_count'] ?? 0)),
        ]);

        Response::success([
            'node_id'         => $auth['node_id'],
            'acknowledged_at' => gmdate('c'),
        ], 'Heartbeat recorded');
    }

    /**
     * POST /api/v2/sync/push — Ingest bounded batch of outbox events from Local LAN Server.
     */
    public function push(): void
    {
        $rawBody = (string) file_get_contents('php://input');
        $auth = SyncService::verifyNodeSignature('POST', $_SERVER['REQUEST_URI'] ?? '/sync/push', $rawBody);
        if (!$auth['valid']) {
            Response::unauthorized($auth['message']);
        }

        $input = json_decode($rawBody, true) ?: [];
        $events = $input['events'] ?? [];
        if (!is_array($events) || count($events) > 100) {
            Response::badRequest('`events` must be an array of at most 100 events per batch');
        }

        $db = Database::getConnection();
        $results = SyncService::ingestBatchOnCloud($db, $auth['node_id'], $events);

        Response::success([
            'processed_count' => count($results),
            'results'         => $results,
            'server_time_utc' => gmdate('c'),
        ], 'Sync batch processed');
    }

    /**
     * GET /api/v2/sync/pull — Pull Cloud reference & pending-confirmation order deltas since cursor.
     */
    public function pull(): void
    {
        $auth = SyncService::verifyNodeSignature('GET', $_SERVER['REQUEST_URI'] ?? '/sync/pull', '');
        if (!$auth['valid']) {
            Response::unauthorized($auth['message']);
        }

        $since = isset($_GET['since']) ? trim((string) $_GET['since']) : '1970-01-01 00:00:00';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $since)) {
            $since = '1970-01-01 00:00:00';
        }

        $db = Database::getConnection();
        SyncService::ensureSyncSchema($db);
        $cursorNow = gmdate('Y-m-d H:i:s');

        // 1. Categories
        $cats = $db->query('SELECT id, name, sort_order, status, created_at FROM categories ORDER BY id ASC')->fetchAll();

        // 2. Menu items modified since cursor
        $miStmt = $db->prepare('SELECT * FROM menu_items WHERE updated_at >= :since ORDER BY id ASC LIMIT 500');
        $miStmt->execute(['since' => $since]);
        $menuItems = $miStmt->fetchAll();

        // 3. Inventory baselines modified since cursor
        $invStmt = $db->prepare('SELECT id, menu_item_id, quantity, low_stock_threshold, updated_at FROM inventory WHERE updated_at >= :since');
        $invStmt->execute(['since' => $since]);
        $inventories = $invStmt->fetchAll();

        // 4. Restaurant tables
        $tables = [];
        try {
            $tables = $db->query('SELECT * FROM restaurant_tables ORDER BY id ASC')->fetchAll();
        } catch (\Throwable $e) {}

        // 5. Authorised staff & roles/permissions snapshot (for offline local staff login & RBAC)
        $roles = $db->query('SELECT id, name, display_name FROM roles')->fetchAll();
        $permissions = $db->query('SELECT id, name, group_name, display_name FROM permissions')->fetchAll();
        $rolePerms = $db->query('SELECT role_id, permission_id FROM role_permissions')->fetchAll();

        $staffStmt = $db->prepare('
            SELECT u.id, u.full_name, u.email, u.phone, u.password_hash, u.role_id, u.status, u.updated_at
            FROM users u
            INNER JOIN roles r ON u.role_id = r.id
            WHERE r.name IN ("super_admin", "admin", "cashier", "kitchen")
              AND u.updated_at >= :since
        ');
        $staffStmt->execute(['since' => $since]);
        $staffUsers = $staffStmt->fetchAll();

        // 6. Remote online orders queued during Starlink outage (`pending_restaurant_confirmation`)
        $queuedStmt = $db->prepare('
            SELECT * FROM orders
            WHERE sync_state = "pending_restaurant_confirmation"
              AND payment_status = "paid"
            ORDER BY created_at ASC
            LIMIT 50
        ');
        $queuedStmt->execute();
        $queuedOrders = $queuedStmt->fetchAll();

        Response::success([
            'next_cursor'    => $cursorNow,
            'categories'     => $cats,
            'menu_items'     => $menuItems,
            'inventory'      => $inventories,
            'tables'         => $tables,
            'roles'          => $roles,
            'permissions'    => $permissions,
            'role_perms'     => $rolePerms,
            'staff_users'    => $staffUsers,
            'queued_orders'  => $queuedOrders,
        ], 'Delta snapshot retrieved');
    }

    /**
     * GET /api/v2/admin/resilience/overview — Unified Admin Connectivity, Sync & Bandwidth Dashboard API.
     */
    public function adminOverview(): void
    {
        AuthMiddleware::verify();
        RoleMiddleware::requireRole(ROLE_SUPER_ADMIN, ROLE_ADMIN);

        $db = Database::getConnection();
        SyncService::ensureSyncSchema($db);
        RequestMetricsService::ensureSchema($db);

        // 1. Outbox counts
        $outboxRows = $db->query('SELECT status, COUNT(*) AS cnt FROM sync_outbox GROUP BY status')->fetchAll();
        $outboxSummary = [
            'pending'         => 0,
            'processing'      => 0,
            'retrying'        => 0,
            'synced'          => 0,
            'conflict'        => 0,
            'failed'          => 0,
            'requires_review' => 0,
        ];
        foreach ($outboxRows as $r) {
            $st = (string) $r['status'];
            if (isset($outboxSummary[$st])) {
                $outboxSummary[$st] = (int) $r['cnt'];
            }
        }

        // 2. Recent failed / retrying outbox events (safe metadata only)
        $failedEvents = $db->query("
            SELECT id, event_id, entity_type, entity_uuid, operation, origin_node_id,
                   status, attempt_count, next_retry_at, last_error, occurred_at
            FROM sync_outbox
            WHERE status IN ('retrying', 'failed', 'conflict', 'requires_review')
            ORDER BY id DESC
            LIMIT 25
        ")->fetchAll();

        // 3. Open conflicts
        $conflicts = $db->query("
            SELECT id, event_id, entity_type, entity_uuid, conflict_type,
                   local_snapshot_json, cloud_snapshot_json, resolution_status, created_at
            FROM sync_conflicts
            WHERE resolution_status = 'open'
            ORDER BY id DESC
            LIMIT 30
        ")->fetchAll();

        // 4. Local node heartbeats & checkpoints
        $nodes = $db->query('SELECT * FROM local_node_heartbeats ORDER BY last_seen_at DESC')->fetchAll();
        $checkpoints = $db->query('SELECT * FROM sync_checkpoints ORDER BY stream_name ASC')->fetchAll();

        // 5. Reconciliation summary (pending confirmations, local cash pending sync)
        $pendingConfirmOrders = (int) $db->query("
            SELECT COUNT(*) FROM orders WHERE sync_state = 'pending_restaurant_confirmation'
        ")->fetchColumn();
        $unverifiedTxCount = (int) $db->query("
            SELECT COUNT(*) FROM transactions WHERE verification_state IN ('local_recorded', 'pending_provider_verify')
        ")->fetchColumn();

        // 6. Bandwidth settings & current calendar month metrics
        $bwSettings = $db->query('SELECT * FROM bandwidth_settings WHERE id = 1')->fetch() ?: [
            'plan_allocation_gb'     => 60.0,
            'target_budget_gb'       => 30.0,
            'manual_hosting_used_gb' => null,
            'manual_updated_at'      => null,
            'billing_cycle_day'      => 1,
            'notes'                  => null,
        ];

        $monthTotals = $db->query("
            SELECT COALESCE(SUM(request_count), 0) AS total_requests,
                   COALESCE(SUM(bytes_out), 0) AS total_bytes,
                   COALESCE(SUM(error_count), 0) AS total_errors
            FROM request_metrics_daily
            WHERE metric_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
        ")->fetch();

        $dailyTrend = $db->query("
            SELECT metric_date,
                   SUM(request_count) AS requests,
                   SUM(bytes_out) AS bytes_out,
                   SUM(error_count) AS errors
            FROM request_metrics_daily
            WHERE metric_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
            GROUP BY metric_date
            ORDER BY metric_date ASC
        ")->fetchAll();

        $topEndpointsByBytes = $db->query("
            SELECT endpoint_key, http_method, module_category,
                   SUM(request_count) AS requests,
                   SUM(bytes_out) AS bytes_out,
                   ROUND(SUM(total_duration_ms) / GREATEST(SUM(request_count), 1), 1) AS avg_ms,
                   MAX(max_duration_ms) AS max_ms,
                   SUM(error_count) AS errors
            FROM request_metrics_daily
            WHERE metric_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
            GROUP BY endpoint_key, http_method, module_category
            ORDER BY bytes_out DESC
            LIMIT 20
        ")->fetchAll();

        $byModule = $db->query("
            SELECT module_category,
                   SUM(request_count) AS requests,
                   SUM(bytes_out) AS bytes_out,
                   SUM(error_count) AS errors
            FROM request_metrics_daily
            WHERE metric_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
            GROUP BY module_category
            ORDER BY bytes_out DESC
        ")->fetchAll();

        $planGb = (float) ($bwSettings['plan_allocation_gb'] ?? 60.0);
        $targetGb = (float) ($bwSettings['target_budget_gb'] ?? 30.0);
        $manualGb = $bwSettings['manual_hosting_used_gb'] !== null ? (float) $bwSettings['manual_hosting_used_gb'] : null;
        $appMeasuredBytes = (int) ($monthTotals['total_bytes'] ?? 0);
        $appMeasuredGb = round($appMeasuredBytes / 1073741824, 4);

        $dayOfMonth = max(1, (int) date('j'));
        $daysInMonth = (int) date('t');
        $effectiveUsedGb = $manualGb ?? $appMeasuredGb;
        $projectedMonthEndGb = round(($effectiveUsedGb / $dayOfMonth) * $daysInMonth, 2);

        $pctOfTarget = $targetGb > 0 ? round(($effectiveUsedGb / $targetGb) * 100, 1) : 0.0;
        $pctOfPlan = $planGb > 0 ? round(($effectiveUsedGb / $planGb) * 100, 1) : 0.0;

        $alertLevel = match (true) {
            $pctOfPlan >= 95 || $pctOfTarget >= 100 => 'critical',
            $pctOfPlan >= 85 || $pctOfTarget >= 85  => 'high',
            $pctOfPlan >= 70 || $pctOfTarget >= 70  => 'warning',
            default                                  => 'normal',
        };

        Response::success([
            'node' => [
                'role'                 => SyncService::getNodeRole(),
                'node_id'              => SyncService::getNodeId(),
                'restaurant_link_down' => SyncService::isRestaurantLinkOffline($db),
                'registered_nodes'     => $nodes,
                'checkpoints'          => $checkpoints,
            ],
            'sync' => [
                'outbox_summary'                => $outboxSummary,
                'failed_events'                 => $failedEvents,
                'open_conflicts'                => $conflicts,
                'pending_confirm_remote_orders' => $pendingConfirmOrders,
                'unverified_transactions'       => $unverifiedTxCount,
            ],
            'bandwidth' => [
                'settings' => [
                    'plan_allocation_gb'     => $planGb,
                    'target_budget_gb'       => $targetGb,
                    'manual_hosting_used_gb' => $manualGb,
                    'manual_updated_at'      => $bwSettings['manual_updated_at'] ?? null,
                    'notes'                  => $bwSettings['notes'] ?? null,
                ],
                'summary' => [
                    'app_measured_bytes'     => $appMeasuredBytes,
                    'app_measured_gb'        => $appMeasuredGb,
                    'hosting_reported_gb'    => $manualGb,
                    'effective_used_gb'      => $effectiveUsedGb,
                    'remaining_target_gb'    => round(max(0, $targetGb - $effectiveUsedGb), 2),
                    'remaining_plan_gb'      => round(max(0, $planGb - $effectiveUsedGb), 2),
                    'pct_of_target_30gb'     => $pctOfTarget,
                    'pct_of_plan_60gb'       => $pctOfPlan,
                    'projected_month_end_gb' => $projectedMonthEndGb,
                    'alert_level'            => $alertLevel,
                    'month_requests'         => (int) ($monthTotals['total_requests'] ?? 0),
                    'month_errors'           => (int) ($monthTotals['total_errors'] ?? 0),
                ],
                'daily_trend'     => $dailyTrend,
                'top_endpoints'   => $topEndpointsByBytes,
                'module_breakdown'=> $byModule,
            ],
        ], 'Resilience and bandwidth overview retrieved');
    }

    /**
     * PUT /api/v2/admin/bandwidth/settings — Update monthly plan cap, target budget, or DirectAdmin reported figure.
     */
    public function updateBandwidthSettings(): void
    {
        AuthMiddleware::verify();
        RoleMiddleware::requireRole(ROLE_SUPER_ADMIN, ROLE_ADMIN);

        $input = $_REQUEST['json_input'] ?? [];
        $user = $_REQUEST['auth_user'];

        $planGb = isset($input['plan_allocation_gb']) ? max(1.0, (float) $input['plan_allocation_gb']) : 60.0;
        $targetGb = isset($input['target_budget_gb']) ? max(1.0, (float) $input['target_budget_gb']) : 30.0;
        $manualGb = array_key_exists('manual_hosting_used_gb', $input) && $input['manual_hosting_used_gb'] !== '' && $input['manual_hosting_used_gb'] !== null
            ? max(0.0, (float) $input['manual_hosting_used_gb'])
            : null;
        $notes = isset($input['notes']) ? substr(trim((string) $input['notes']), 0, 255) : null;

        $db = Database::getConnection();
        RequestMetricsService::ensureSchema($db);

        $stmt = $db->prepare('
            INSERT INTO bandwidth_settings
                (id, plan_allocation_gb, target_budget_gb, manual_hosting_used_gb, manual_updated_at, notes, updated_by)
            VALUES
                (1, :plan, :target, :manual, IF(:manual2 IS NOT NULL, UTC_TIMESTAMP(), NULL), :notes, :uid)
            ON DUPLICATE KEY UPDATE
                plan_allocation_gb     = VALUES(plan_allocation_gb),
                target_budget_gb       = VALUES(target_budget_gb),
                manual_hosting_used_gb = VALUES(manual_hosting_used_gb),
                manual_updated_at      = IF(VALUES(manual_hosting_used_gb) IS NOT NULL, UTC_TIMESTAMP(), manual_updated_at),
                notes                  = VALUES(notes),
                updated_by             = VALUES(updated_by)
        ');
        $stmt->execute([
            'plan'    => $planGb,
            'target'  => $targetGb,
            'manual'  => $manualGb,
            'manual2' => $manualGb,
            'notes'   => $notes,
            'uid'     => (int) $user['id'],
        ]);

        AuditService::log(
            'bandwidth.settings_updated',
            'system',
            '1',
            "Updated bandwidth settings: plan={$planGb}GB, target={$targetGb}GB, hosting_used=" . ($manualGb ?? 'auto')
        );

        Response::success(null, 'Bandwidth monitoring settings updated');
    }

    /**
     * POST /api/v2/admin/sync/retry — Reset failed/retrying outbox events for immediate worker retry.
     */
    public function retryFailedEvents(): void
    {
        AuthMiddleware::verify();
        RoleMiddleware::requireRole(ROLE_SUPER_ADMIN, ROLE_ADMIN);

        $input = $_REQUEST['json_input'] ?? [];
        $eventId = isset($input['event_id']) ? trim((string) $input['event_id']) : '';

        $db = Database::getConnection();
        SyncService::ensureSyncSchema($db);

        if ($eventId !== '') {
            $stmt = $db->prepare("
                UPDATE sync_outbox
                SET status = 'pending', next_retry_at = NULL
                WHERE event_id = :eid AND status IN ('failed', 'retrying', 'requires_review')
            ");
            $stmt->execute(['eid' => $eventId]);
            $count = $stmt->rowCount();
        } else {
            $count = (int) $db->exec("
                UPDATE sync_outbox
                SET status = 'pending', next_retry_at = NULL
                WHERE status IN ('failed', 'retrying')
            ");
        }

        Response::success(['requeued_count' => $count], "Re-queued {$count} event(s) for synchronisation");
    }

    /**
     * POST /api/v2/admin/sync/resolve-conflict — Mark a sync conflict resolved with audit notes.
     */
    public function resolveConflict(): void
    {
        AuthMiddleware::verify();
        RoleMiddleware::requireRole(ROLE_SUPER_ADMIN, ROLE_ADMIN);

        $input = $_REQUEST['json_input'] ?? [];
        $user = $_REQUEST['auth_user'];
        $conflictId = (int) ($input['conflict_id'] ?? 0);
        $resolution = (string) ($input['resolution'] ?? 'compensated');
        $notes = trim((string) ($input['notes'] ?? 'Reviewed by administrator'));

        $allowed = ['resolved_accept_local', 'resolved_accept_cloud', 'compensated'];
        if ($conflictId <= 0 || !in_array($resolution, $allowed, true)) {
            Response::badRequest('Valid conflict_id and resolution required');
        }

        $db = Database::getConnection();
        SyncService::ensureSyncSchema($db);

        $stmt = $db->prepare('
            UPDATE sync_conflicts
            SET resolution_status = :res, resolved_by = :uid, resolved_at = UTC_TIMESTAMP(), notes = :notes
            WHERE id = :id
        ');
        $stmt->execute([
            'res'   => $resolution,
            'uid'   => (int) $user['id'],
            'notes' => $notes,
            'id'    => $conflictId,
        ]);

        AuditService::log('sync.conflict_resolved', 'sync_conflict', (string) $conflictId, "Conflict #{$conflictId} marked {$resolution}: {$notes}");

        Response::success(null, 'Conflict marked resolved');
    }
}
