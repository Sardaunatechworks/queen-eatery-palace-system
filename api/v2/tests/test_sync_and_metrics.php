<?php
/**
 * Automated Verification Suite: Sync Protocol, HMAC Auth, Endpoint Normalisation & Order References
 *
 * Runs standalone without requiring a live MySQL server so CI/pre-deploy checks
 * can validate cryptographic signatures, UUIDv4 invariants, endpoint cardinality
 * normalisation, and node-role switching deterministically.
 */

declare(strict_types=1);

define('QEP_APP', true);
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../services/SyncService.php';
require_once __DIR__ . '/../services/RequestMetricsService.php';

use App\Services\SyncService;
use App\Services\RequestMetricsService;

$passed = 0;
$failed = 0;

function assertCheck(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "=== Queen's Palace Sync & Bandwidth Unit Verification ===\n";

// 1. UUIDv4 uniqueness & RFC4122 format
$u1 = SyncService::uuidV4();
$u2 = SyncService::uuidV4();
assertCheck(
    (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $u1),
    'UUIDv4 conforms to RFC 4122 format'
);
assertCheck($u1 !== $u2, 'Consecutive UUIDv4 values are unique');

// 2. Node role detection (`cloud` default vs `local`)
putenv('NODE_ROLE=cloud');
assertCheck(!SyncService::isLocalNode() && SyncService::getNodeRole() === 'cloud', 'Default NODE_ROLE resolves to cloud');
putenv('NODE_ROLE=local');
assertCheck(SyncService::isLocalNode() && SyncService::getNodeRole() === 'local', 'NODE_ROLE=local activates local continuity mode');
putenv('NODE_ROLE=cloud');

// 3. Mutual HMAC-SHA256 node authentication & replay protection
$secret = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
putenv("SYNC_SHARED_SECRET={$secret}");
$body = json_encode(['events' => [['event_id' => $u1]]]);
$now = time();
$canonical = SyncService::buildSignaturePayload('qep-lan-01', $now, 'POST', '/api/v2/sync/push', (string) $body);
$validSig = hash_hmac('sha256', $canonical, $secret);

$_SERVER['HTTP_X_QEP_NODE_ID'] = 'qep-lan-01';
$_SERVER['HTTP_X_QEP_TIMESTAMP'] = (string) $now;
$_SERVER['HTTP_X_QEP_SIGNATURE'] = $validSig;

$verOk = SyncService::verifyNodeSignature('POST', '/api/v2/sync/push', (string) $body);
assertCheck($verOk['valid'] === true && $verOk['node_id'] === 'qep-lan-01', 'Valid HMAC-SHA256 sync signature accepted');

// Tampered body must fail
$verTampered = SyncService::verifyNodeSignature('POST', '/api/v2/sync/push', '{"events":[]}');
assertCheck($verTampered['valid'] === false, 'Tampered sync payload rejected');

// Expired timestamp (>5m drift) must fail
$_SERVER['HTTP_X_QEP_TIMESTAMP'] = (string) ($now - 600);
$verReplay = SyncService::verifyNodeSignature('POST', '/api/v2/sync/push', (string) $body);
assertCheck($verReplay['valid'] === false, 'Stale timestamp (>300s) rejected against replay attack');

// 4. Endpoint normalisation & token redaction for bandwidth telemetry
assertCheck(
    RequestMetricsService::normalizeEndpoint('/api/v2/orders/482/status?foo=bar') === '/orders/{id}/status',
    'Numeric order IDs & query strings normalised in bandwidth telemetry'
);
assertCheck(
    RequestMetricsService::normalizeEndpoint('/api/v2/qr/track/A9F3K2L8') === '/qr/track/{token}',
    'Guest QR tracking tokens redacted from bandwidth telemetry'
);
assertCheck(
    RequestMetricsService::categorizeEndpoint('/sse/orders') === 'sse_realtime',
    'SSE endpoints categorised under sse_realtime'
);

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
