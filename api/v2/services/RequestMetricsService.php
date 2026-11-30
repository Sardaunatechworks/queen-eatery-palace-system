<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 Request & Bandwidth Metrics Service
 *
 * Captures privacy-safe, daily-aggregated API traffic metrics (request counts,
 * response bytes, latency, status classes, and module breakdown) compatible
 * with DirectAdmin shared MySQL hosting without per-request row bloat.
 */

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use PDO;

class RequestMetricsService
{
    private static bool $schemaEnsured = false;

    /**
     * Record a single completed HTTP response into daily aggregates.
     * Never throws — telemetry failures must never disrupt live restaurant traffic.
     */
    public static function record(int $statusCode, int $bytesOut, ?float $durationMs = null): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        try {
            $db = Database::getConnection();
            self::ensureSchema($db);

            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            if ($method === 'OPTIONS') {
                return;
            }

            $rawUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
            $endpointKey = self::normalizeEndpoint($rawUri);
            $category = self::categorizeEndpoint($endpointKey);
            $statusClass = ((int) floor($statusCode / 100)) . 'xx';
            $isError = $statusCode >= 400 ? 1 : 0;

            if ($durationMs === null) {
                $durationMs = defined('QEP_START_TIME')
                    ? round((microtime(true) - QEP_START_TIME) * 1000, 2)
                    : 0.0;
            }

            $stmt = $db->prepare('
                INSERT INTO request_metrics_daily
                    (metric_date, endpoint_key, http_method, module_category, status_class,
                     request_count, bytes_out, total_duration_ms, max_duration_ms, error_count)
                VALUES
                    (CURDATE(), :ep, :method, :cat, :sclass,
                     1, :bytes, :dur, :max_dur, :err)
                ON DUPLICATE KEY UPDATE
                    request_count     = request_count + 1,
                    bytes_out         = bytes_out + VALUES(bytes_out),
                    total_duration_ms = total_duration_ms + VALUES(total_duration_ms),
                    max_duration_ms   = GREATEST(max_duration_ms, VALUES(max_duration_ms)),
                    error_count       = error_count + VALUES(error_count)
            ');

            $stmt->execute([
                'ep'      => $endpointKey,
                'method'  => substr($method, 0, 10),
                'cat'     => $category,
                'sclass'  => $statusClass,
                'bytes'   => max(0, $bytesOut),
                'dur'     => max(0.0, $durationMs),
                'max_dur' => max(0.0, $durationMs),
                'err'     => $isError,
            ]);

            // Opportunistic 90-day retention cleanup (~0.5% of requests)
            if (mt_rand(1, 200) === 1) {
                $db->exec('DELETE FROM request_metrics_daily WHERE metric_date < DATE_SUB(CURDATE(), INTERVAL 90 DAY)');
            }
        } catch (\Throwable $e) {
            // Silently ignore telemetry write errors
        }
    }

    /**
     * Normalize dynamic path segments (numeric IDs, UUIDs, QR tokens) so
     * cardinality stays bounded (~40 distinct endpoint keys) and zero tokens/PII are stored.
     */
    public static function normalizeEndpoint(string $rawUri): string
    {
        $path = (string) strtok($rawUri, '?');
        foreach (['/api/v2', '/v2', '/api'] as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $path = substr($path, strlen($prefix));
                break;
            }
        }
        $path = '/' . trim($path, '/');
        if ($path === '//') {
            $path = '/';
        }

        // Redact QR tokens and tracking tokens
        $path = (string) preg_replace('#^/qr/(menu|order|track|cancel)/[^/]+#i', '/qr/$1/{token}', $path);
        // Redact UUIDs
        $path = (string) preg_replace('#/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}#i', '/{uuid}', $path);
        // Redact numeric IDs
        $path = (string) preg_replace('#/\d+(?=/|$)#', '/{id}', $path);

        return substr($path, 0, 120);
    }

    public static function categorizeEndpoint(string $endpoint): string
    {
        return match (true) {
            str_starts_with($endpoint, '/sse/')          => 'sse_realtime',
            str_starts_with($endpoint, '/sync/')         => 'lan_sync',
            str_starts_with($endpoint, '/orders')        => 'orders',
            str_starts_with($endpoint, '/menu'),
            str_starts_with($endpoint, '/categories')    => 'menu_catalog',
            str_starts_with($endpoint, '/inventory')     => 'inventory',
            str_starts_with($endpoint, '/qr/')           => 'qr_ordering',
            str_starts_with($endpoint, '/payments')      => 'payments',
            str_starts_with($endpoint, '/notifications') => 'notifications',
            str_starts_with($endpoint, '/auth')          => 'auth',
            str_starts_with($endpoint, '/reports'),
            str_contains($endpoint, '/dashboard')        => 'dashboards_reports',
            str_starts_with($endpoint, '/cms')           => 'cms',
            default                                      => 'general',
        };
    }

    /**
     * Ensure aggregated monitoring tables exist.
     */
    public static function ensureSchema(PDO $db): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        $markerFile = sys_get_temp_dir() . '/qep_metrics_schema_v2_' . md5((string) getenv('DB_NAME')) . '.ok';
        if (PHP_SAPI !== 'cli' && @file_exists($markerFile)) {
            return;
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS `request_metrics_daily` (
                `metric_date` DATE NOT NULL,
                `endpoint_key` VARCHAR(120) NOT NULL,
                `http_method` VARCHAR(10) NOT NULL,
                `module_category` VARCHAR(40) NOT NULL DEFAULT 'general',
                `status_class` VARCHAR(10) NOT NULL DEFAULT '2xx',
                `request_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `bytes_out` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `total_duration_ms` DOUBLE NOT NULL DEFAULT 0,
                `max_duration_ms` DOUBLE NOT NULL DEFAULT 0,
                `error_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`metric_date`, `endpoint_key`, `http_method`, `status_class`),
                INDEX `idx_metrics_date_bytes` (`metric_date`, `bytes_out`),
                INDEX `idx_metrics_category` (`metric_date`, `module_category`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            CREATE TABLE IF NOT EXISTS `bandwidth_settings` (
                `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
                `plan_allocation_gb` DECIMAL(8,2) NOT NULL DEFAULT 60.00,
                `target_budget_gb` DECIMAL(8,2) NOT NULL DEFAULT 30.00,
                `manual_hosting_used_gb` DECIMAL(10,4) DEFAULT NULL,
                `manual_updated_at` DATETIME DEFAULT NULL,
                `billing_cycle_day` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `notes` VARCHAR(255) DEFAULT NULL,
                `updated_by` INT UNSIGNED DEFAULT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $db->exec("
            INSERT IGNORE INTO `bandwidth_settings` (`id`, `plan_allocation_gb`, `target_budget_gb`, `billing_cycle_day`)
            VALUES (1, 60.00, 30.00, 1)
        ");

        if (PHP_SAPI !== 'cli') {
            @file_put_contents($markerFile, (string) time());
        }
    }
}
