<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 Rate Limiter
 *
 * Endpoint-aware, fixed-window rate limiter designed for shared restaurant Wi-Fi /
 * Starlink CGNAT networks:
 * - Authenticated staff requests are bucketed PER USER ID (so multiple POS/KDS
 *   terminals behind one Starlink IP never block each other).
 * - Public catalog endpoints are protected against scrapers/bots (120 req/min/IP)
 *   instead of being left unlimited.
 * - Sensitive workflows (QR order submit, uploads, payment verify, auth) enforce
 *   dedicated per-endpoint limits with standard HTTP 429 + Retry-After headers.
 */

declare(strict_types=1);

namespace App\Middleware;

use App\Config\Database;
use App\Helpers\CookieHelper;
use App\Helpers\Response;
use App\Services\JWTService;

class RateLimiter
{
    private static string $storageDir = '';

    /**
     * Enforce endpoint-group rate limits for the incoming request.
     */
    public static function check(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $config = self::getConfig();
        if (!($config['enabled'] ?? true)) {
            return;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'OPTIONS') {
            return;
        }

        $uri = strtolower((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?'));

        // Exempt cryptographic webhooks and HMAC-authenticated local-server sync routes
        if (
            str_contains($uri, '/payments/webhook') ||
            str_contains($uri, '/payments/paystack/webhook') ||
            str_contains($uri, '/sync/push') ||
            str_contains($uri, '/sync/browser-push') ||
            str_contains($uri, '/sync/pull') ||
            str_contains($uri, '/sync/heartbeat')
        ) {
            return;
        }

        $ip = self::getClientIp();
        $userId = self::extractAuthenticatedUserId();

        // Determine bucket scope, limit, and window based on route & identity
        [$scope, $maxRequests, $windowSeconds, $blockSeconds] = self::resolvePolicy(
            $method,
            $uri,
            $ip,
            $userId,
            $config
        );

        self::enforceBucket(
            $scope,
            $maxRequests,
            $windowSeconds,
            $blockSeconds,
            'Too many requests. Please slow down and try again shortly.'
        );

        // Opportunistic cleanup of expired fixed-window counter files (~1% of requests)
        if (mt_rand(1, 100) === 1) {
            self::pruneStaleFiles();
        }
    }

    /**
     * Rate limit for sensitive authentication endpoints (login, signup, password reset, refresh).
     */
    public static function checkAuth(?string $identifier = null): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $config = self::getConfig();
        $ip = self::getClientIp();
        $ipMaxAttempts = (int) ($config['auth_max'] ?? 60);
        $windowSeconds = (int) ($config['auth_window'] ?? 300);

        self::enforceBucket(
            'auth_ip_' . md5($ip),
            $ipMaxAttempts,
            $windowSeconds,
            120,
            'Too many authentication attempts from this network. Please try again in a couple of minutes.'
        );

        if ($identifier !== null && trim($identifier) !== '') {
            self::enforceBucket(
                'auth_acct_' . md5(strtolower(trim($identifier))),
                15,
                $windowSeconds,
                $windowSeconds,
                'Too many login attempts for this account. Please wait 5 minutes before trying again.'
            );
        }
    }

    /**
     * Resolve bucket key and thresholds tailored to endpoint sensitivity and user identity.
     *
     * @return array{0: string, 1: int, 2: int, 3: int}
     */
    private static function resolvePolicy(
        string $method,
        string $uri,
        string $ip,
        ?int $userId,
        array $config
    ): array {
        $actorKey = $userId !== null ? "u_{$userId}" : 'ip_' . md5($ip);

        // 1. Anonymous QR table order submission (strict anti-spam per IP)
        if ($method === 'POST' && str_contains($uri, '/qr/order/')) {
            return ['qr_submit_' . md5($ip), 15, 60, 60];
        }

        // 2. Guest QR order status tracking
        if ($method === 'GET' && str_contains($uri, '/qr/track/')) {
            return ['qr_track_' . md5($ip), 40, 60, 30];
        }

        // 3. File / image upload endpoints
        if ($method === 'POST' && (str_contains($uri, '/upload') || !empty($_FILES))) {
            return ['upload_' . $actorKey, 15, 60, 60];
        }

        // 4. Payment verification endpoint
        if ($method === 'POST' && str_contains($uri, '/payments/verify')) {
            return ['pay_verify_' . $actorKey, 25, 60, 45];
        }

        // 5. Public read-only catalog / CMS / health endpoints (scraper protection without blocking guests)
        if (
            $method === 'GET' &&
            $userId === null &&
            (
                str_contains($uri, '/menu') ||
                str_contains($uri, '/categories') ||
                str_contains($uri, '/cms') ||
                str_contains($uri, '/settings') ||
                str_contains($uri, '/qr/menu') ||
                str_contains($uri, '/event-hall/availability') ||
                str_contains($uri, '/health') ||
                str_contains($uri, '/status')
            )
        ) {
            return ['pub_read_' . md5($ip), 120, 60, 30];
        }

        // 6. Authenticated staff / customer general API bucket (keyed per user ID, NOT shared Starlink IP)
        if ($userId !== null) {
            $staffMax = (int) ($config['max_requests'] ?? 600);
            $window = (int) ($config['window_seconds'] ?? 60);
            return ['user_api_' . $userId, $staffMax, $window, 15];
        }

        // 7. Unauthenticated fallback bucket per IP
        return ['anon_api_' . md5($ip), 180, 60, 30];
    }

    /**
     * Lightweight O(1) fixed-window counter bucket on local temp filesystem.
     */
    private static function enforceBucket(
        string $scopeKey,
        int $maxRequests,
        int $windowSeconds,
        int $blockSeconds,
        string $errorMessage
    ): void {
        self::ensureStorageDir();
        $now = time();
        $windowSlot = (int) floor($now / max(1, $windowSeconds));
        $file = self::$storageDir . '/' . $scopeKey . '.json';

        $state = ['slot' => $windowSlot, 'count' => 0, 'blocked_until' => 0];

        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            return; // Fail-open if temp dir is temporarily unwritable
        }

        if (@flock($fp, LOCK_EX)) {
            $raw = stream_get_contents($fp);
            if ($raw !== false && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $state = array_merge($state, $decoded);
                }
            }

            if (($state['blocked_until'] ?? 0) > $now) {
                $retryAfter = max(1, (int) $state['blocked_until'] - $now);
                @flock($fp, LOCK_UN);
                @fclose($fp);
                header("Retry-After: {$retryAfter}");
                Response::tooManyRequests($errorMessage);
            }

            if ((int) ($state['slot'] ?? 0) !== $windowSlot) {
                $state['slot'] = $windowSlot;
                $state['count'] = 0;
                $state['blocked_until'] = 0;
            }

            $state['count'] = (int) $state['count'] + 1;

            if ($state['count'] > $maxRequests) {
                $state['blocked_until'] = $now + $blockSeconds;
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, (string) json_encode($state));
                fflush($fp);
                @flock($fp, LOCK_UN);
                @fclose($fp);
                header("Retry-After: {$blockSeconds}");
                Response::tooManyRequests($errorMessage);
            }

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($state));
            fflush($fp);
            @flock($fp, LOCK_UN);
        }

        @fclose($fp);
    }

    /**
     * Extract authenticated user ID from JWT cookie or Bearer header without DB hit.
     */
    private static function extractAuthenticatedUserId(): ?int
    {
        $token = null;
        if (!empty($_COOKIE[CookieHelper::ACCESS_COOKIE])) {
            $token = trim((string) $_COOKIE[CookieHelper::ACCESS_COOKIE]);
        } else {
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            if (is_string($authHeader) && str_starts_with($authHeader, 'Bearer ')) {
                $token = trim(substr($authHeader, 7));
            }
        }

        if (empty($token) || !class_exists(JWTService::class)) {
            return null;
        }

        try {
            $payload = (new JWTService())->verifyAccessToken($token);
            if (is_array($payload) && !empty($payload['sub'])) {
                return (int) $payload['sub'];
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    public static function getClientIp(): string
    {
        $keys = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_REAL_IP',
            'HTTP_X_FORWARDED_FOR',
            'REMOTE_ADDR',
        ];

        foreach ($keys as $key) {
            if (!empty($_SERVER[$key])) {
                $ips = explode(',', (string) $_SERVER[$key]);
                foreach ($ips as $candidate) {
                    $candidate = trim($candidate);
                    if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                        return $candidate;
                    }
                }
            }
        }

        return '127.0.0.1';
    }

    private static function ensureStorageDir(): void
    {
        if (self::$storageDir === '') {
            self::$storageDir = sys_get_temp_dir() . '/qep_rate_limit_v2';
        }
        if (!is_dir(self::$storageDir)) {
            @mkdir(self::$storageDir, 0755, true);
        }
    }

    private static function pruneStaleFiles(): void
    {
        self::ensureStorageDir();
        $cutoff = time() - 900;
        $files = @glob(self::$storageDir . '/*.json');
        if (!is_array($files)) {
            return;
        }
        $checked = 0;
        foreach ($files as $file) {
            if (++$checked > 50) {
                break;
            }
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }

    private static function getConfig(): array
    {
        try {
            $full = Database::getFullConfig();
            return $full['rate_limit'] ?? ['enabled' => true, 'max_requests' => 600, 'window_seconds' => 60];
        } catch (\Throwable $e) {
            return ['enabled' => true, 'max_requests' => 600, 'window_seconds' => 60];
        }
    }
}
