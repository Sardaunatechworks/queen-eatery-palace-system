<?php
/**
 * Queen's Palace Eatery & Event Hall - Durable Local LAN Synchronisation Worker
 *
 * Runs continuously via systemd (`qep-sync-worker.service`) on the restaurant's
 * Local LAN Server (`NODE_ROLE=local`):
 * 1. Sends signed heartbeats to Cloud (`/api/v2/sync/heartbeat`).
 * 2. Pushes pending `sync_outbox` events in dependency-safe bounded batches
 *    (`/api/v2/sync/push`) with exponential retry backoff and poison-event isolation.
 * 3. Pulls Cloud catalog/staff/table deltas and Starlink-outage queued online orders
 *    (`/api/v2/sync/pull?since=...`) and updates `sync_checkpoints`.
 *
 * Usage:
 *   php api/v2/cli/sync_worker.php           # Continuous daemon loop
 *   php api/v2/cli/sync_worker.php --once    # Single sync cycle (cron / testing)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

define('QEP_APP', true);
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/SyncService.php';

use App\Config\Database;
use App\Services\SyncService;

$runOnce = in_array('--once', $argv ?? [], true);

// Enforce single-instance worker lock
$lockFile = sys_get_temp_dir() . '/qep_sync_worker.lock';
$lockFp = fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "[sync_worker] Another instance is already running. Exiting.\n");
    exit(0);
}

$cloudBaseUrl = rtrim((string) (getenv('CLOUD_API_URL') ?: 'https://api.queenspalaceeatery.com'), '/');
$sharedSecret = (string) (getenv('SYNC_SHARED_SECRET') ?: '');
$nodeId = SyncService::getNodeId();
$lanIp = (string) (getenv('LOCAL_LAN_IP') ?: gethostbyname(gethostname()));

if (strlen($sharedSecret) < 16) {
    fwrite(STDERR, "[sync_worker] ERROR: SYNC_SHARED_SECRET (>=16 chars) must be set in environment.\n");
    exit(1);
}

echo "[sync_worker] Started for node '{$nodeId}' -> Cloud '{$cloudBaseUrl}'\n";

$consecutiveOutageFailures = 0;
$lastPullTimestamp = 0;

/**
 * Send an HMAC-signed HTTP request to the Cloud Sync API.
 */
function callCloudSyncApi(
    string $cloudBaseUrl,
    string $nodeId,
    string $secret,
    string $method,
    string $endpointPath,
    ?array $jsonPayload = null
): array {
    $rawBody = $jsonPayload !== null ? (string) json_encode($jsonPayload, JSON_UNESCAPED_UNICODE) : '';
    $ts = time();
    $uriForSig = (string) strtok($endpointPath, '?');
    $canonical = SyncService::buildSignaturePayload($nodeId, $ts, $method, '/api/v2' . $uriForSig, $rawBody);
    $sig = hash_hmac('sha256', $canonical, $secret);

    $ch = curl_init($cloudBaseUrl . '/api/v2' . $endpointPath);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'error' => 'curl_init failed'];
    }

    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        "X-QEP-Node-Id: {$nodeId}",
        "X-QEP-Timestamp: {$ts}",
        "X-QEP-Signature: {$sig}",
    ];

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT        => 20,
    ]);

    if ($method !== 'GET' && $rawBody !== '') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
    }

    $respBody = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($respBody === false || $httpCode === 0) {
        return ['ok' => false, 'status' => 0, 'error' => $curlErr ?: 'Network unreachable'];
    }

    $decoded = json_decode((string) $respBody, true);
    if ($httpCode >= 200 && $httpCode < 300 && is_array($decoded) && !empty($decoded['success'])) {
        return ['ok' => true, 'status' => $httpCode, 'data' => $decoded['data'] ?? []];
    }

    return [
        'ok'     => false,
        'status' => $httpCode,
        'error'  => is_array($decoded) ? ($decoded['message'] ?? "HTTP {$httpCode}") : "HTTP {$httpCode}",
    ];
}

while (true) {
    try {
        $db = Database::getConnection();
        SyncService::ensureSyncSchema($db);

        // Count pending items for heartbeat visibility
        $pendingCount = (int) $db->query("
            SELECT COUNT(*) FROM sync_outbox WHERE status IN ('pending', 'retrying')
        ")->fetchColumn();

        // 1. Send heartbeat / check Cloud reachability
        $hb = callCloudSyncApi($cloudBaseUrl, $nodeId, $sharedSecret, 'POST', '/sync/heartbeat', [
            'lan_ip'               => $lanIp,
            'version'              => QEP_VERSION,
            'pending_outbox_count' => $pendingCount,
        ]);

        if (!$hb['ok']) {
            $consecutiveOutageFailures++;
            $sleepSec = min(60, (int) (5 * pow(2, min($consecutiveOutageFailures - 1, 4))));
            echo "[sync_worker] Cloud unreachable ({$hb['error']}). Offline mode active; next check in {$sleepSec}s.\n";
            if ($runOnce) {
                break;
            }
            sleep($sleepSec);
            continue;
        }

        if ($consecutiveOutageFailures > 0) {
            echo "[sync_worker] Cloud connectivity restored! Resuming bidirectional sync...\n";
            $consecutiveOutageFailures = 0;
        }

        // 2. Push pending outbox events in dependency-safe FIFO order (bounded batch of 40)
        $batchStmt = $db->query("
            SELECT o.*
            FROM sync_outbox o
            LEFT JOIN sync_outbox dep ON o.depends_on_event_id = dep.event_id
            WHERE o.status IN ('pending', 'retrying')
              AND (o.next_retry_at IS NULL OR o.next_retry_at <= UTC_TIMESTAMP())
              AND (o.depends_on_event_id IS NULL OR dep.status = 'synced')
            ORDER BY o.id ASC
            LIMIT 40
        ");
        $rows = $batchStmt ? $batchStmt->fetchAll() : [];

        if (!empty($rows)) {
            $eventsPayload = [];
            foreach ($rows as $row) {
                $eventsPayload[] = [
                    'event_id'        => $row['event_id'],
                    'entity_type'     => $row['entity_type'],
                    'entity_uuid'     => $row['entity_uuid'],
                    'operation'       => $row['operation'],
                    'origin_node_id'  => $row['origin_node_id'],
                    'origin_device_id'=> $row['origin_device_id'],
                    'occurred_at'     => $row['occurred_at'],
                    'schema_version'  => (int) $row['schema_version'],
                    'idempotency_key' => $row['idempotency_key'],
                    'payload'         => json_decode((string) $row['payload_json'], true) ?: [],
                ];
            }

            $pushRes = callCloudSyncApi($cloudBaseUrl, $nodeId, $sharedSecret, 'POST', '/sync/push', [
                'events' => $eventsPayload,
            ]);

            if ($pushRes['ok'] && !empty($pushRes['data']['results'])) {
                foreach ($pushRes['data']['results'] as $res) {
                    $eid = (string) ($res['event_id'] ?? '');
                    $st = (string) ($res['status'] ?? '');
                    if ($eid === '') {
                        continue;
                    }

                    if (in_array($st, ['acked', 'already_acked', 'acked_with_conflict'], true)) {
                        $db->prepare("
                            UPDATE sync_outbox
                            SET status = 'synced', acked_at = UTC_TIMESTAMP(), last_error = NULL
                            WHERE event_id = :eid
                        ")->execute(['eid' => $eid]);
                    } elseif ($st === 'conflict' || $st === 'rejected') {
                        $db->prepare("
                            UPDATE sync_outbox
                            SET status = :st, last_error = :err, attempt_count = attempt_count + 1
                            WHERE event_id = :eid
                        ")->execute([
                            'st'  => $st === 'conflict' ? 'conflict' : 'requires_review',
                            'err' => $res['error'] ?? 'Flagged by Cloud sync validator',
                            'eid' => $eid,
                        ]);
                    } else {
                        $db->prepare("
                            UPDATE sync_outbox
                            SET status = IF(attempt_count + 1 >= 10, 'failed', 'retrying'),
                                attempt_count = attempt_count + 1,
                                next_retry_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL LEAST(300, POW(2, attempt_count) * 5) SECOND),
                                last_error = :err
                            WHERE event_id = :eid
                        ")->execute([
                            'err' => $res['error'] ?? 'Transient Cloud ingestion error',
                            'eid' => $eid,
                        ]);
                    }
                }
            }
        }

        // 3. Pull downstream Cloud reference updates every 30s
        if ((time() - $lastPullTimestamp) >= 30 || $runOnce) {
            $cpStmt = $db->prepare("SELECT cursor_value FROM sync_checkpoints WHERE stream_name = 'cloud_reference'");
            $cpStmt->execute();
            $sinceCursor = (string) ($cpStmt->fetchColumn() ?: '1970-01-01 00:00:00');

            $pullRes = callCloudSyncApi(
                $cloudBaseUrl,
                $nodeId,
                $sharedSecret,
                'GET',
                '/sync/pull?since=' . rawurlencode($sinceCursor)
            );

            if ($pullRes['ok'] && is_array($pullRes['data'])) {
                $d = $pullRes['data'];
                $db->beginTransaction();
                try {
                    // Upsert categories
                    if (!empty($d['categories'])) {
                        $cStmt = $db->prepare('
                            INSERT INTO categories (id, name, sort_order, status, created_at)
                            VALUES (:id, :name, :sort, :status, :cat)
                            ON DUPLICATE KEY UPDATE name = VALUES(name), sort_order = VALUES(sort_order), status = VALUES(status)
                        ');
                        foreach ($d['categories'] as $c) {
                            $cStmt->execute([
                                'id'     => $c['id'],
                                'name'   => $c['name'],
                                'sort'   => $c['sort_order'],
                                'status' => $c['status'],
                                'cat'    => $c['created_at'],
                            ]);
                        }
                    }

                    // Upsert menu_items metadata & prices (preserving local stock if pending outbox movements exist)
                    if (!empty($d['menu_items'])) {
                        $mStmt = $db->prepare('
                            INSERT INTO menu_items (id, name, description, category_id, price, image_path, quantity_available, status, approval_status)
                            VALUES (:id, :name, :desc, :cid, :price, :img, :qty, :status, :app)
                            ON DUPLICATE KEY UPDATE
                                name = VALUES(name),
                                description = VALUES(description),
                                category_id = VALUES(category_id),
                                price = VALUES(price),
                                image_path = VALUES(image_path),
                                status = VALUES(status),
                                approval_status = VALUES(approval_status),
                                quantity_available = IF(:has_pending = 0, VALUES(quantity_available), quantity_available)
                        ');
                        foreach ($d['menu_items'] as $m) {
                            $mStmt->execute([
                                'id'          => $m['id'],
                                'name'        => $m['name'],
                                'desc'        => $m['description'] ?? null,
                                'cid'         => $m['category_id'] ?? null,
                                'price'       => $m['price'],
                                'img'         => $m['image_path'] ?? null,
                                'qty'         => $m['quantity_available'] ?? 0,
                                'status'      => $m['status'] ?? 'available',
                                'app'         => $m['approval_status'] ?? 'approved',
                                'has_pending' => $pendingCount > 0 ? 1 : 0,
                            ]);
                        }
                    }

                    // Upsert staff credentials & status snapshot for offline RBAC / suspension enforcement
                    if (!empty($d['staff_users'])) {
                        $uStmt = $db->prepare('
                            INSERT INTO users (id, full_name, email, phone, password_hash, role_id, status)
                            VALUES (:id, :name, :email, :phone, :hash, :rid, :status)
                            ON DUPLICATE KEY UPDATE
                                full_name = VALUES(full_name),
                                email = VALUES(email),
                                phone = VALUES(phone),
                                password_hash = VALUES(password_hash),
                                role_id = VALUES(role_id),
                                status = VALUES(status)
                        ');
                        foreach ($d['staff_users'] as $u) {
                            $uStmt->execute([
                                'id'     => $u['id'],
                                'name'   => $u['full_name'],
                                'email'  => $u['email'],
                                'phone'  => $u['phone'] ?? null,
                                'hash'   => $u['password_hash'],
                                'rid'    => $u['role_id'],
                                'status' => $u['status'],
                            ]);
                        }
                    }

                    // Save checkpoint cursor
                    $nextCursor = (string) ($d['next_cursor'] ?? gmdate('Y-m-d H:i:s'));
                    $db->prepare("
                        INSERT INTO sync_checkpoints (stream_name, cursor_value, last_synced_at, last_status, last_error)
                        VALUES ('cloud_reference', :cur, UTC_TIMESTAMP(), 'ok', NULL)
                        ON DUPLICATE KEY UPDATE
                            cursor_value = VALUES(cursor_value),
                            last_synced_at = UTC_TIMESTAMP(),
                            last_status = 'ok',
                            last_error = NULL
                    ")->execute(['cur' => $nextCursor]);

                    $db->commit();
                    $lastPullTimestamp = time();
                } catch (\Throwable $pe) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    error_log('[sync_worker] Pull apply error: ' . $pe->getMessage());
                }
            }
        }
    } catch (\Throwable $loopErr) {
        error_log('[sync_worker] Loop exception: ' . $loopErr->getMessage());
    }

    if ($runOnce) {
        break;
    }

    sleep(4);
}
