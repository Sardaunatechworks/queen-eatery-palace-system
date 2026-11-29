<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 JSON Response Helper
 *
 * Standardized JSON response format with ETag / 304 conditional caching support,
 * explicit Cache-Control policies, and automatic bandwidth telemetry hooks.
 */

declare(strict_types=1);

namespace App\Helpers;

use App\Services\RequestMetricsService;

class Response
{
    /**
     * Send a standard private/non-cached success response.
     */
    public static function success(mixed $data = null, string $message = 'Success', int $code = 200): void
    {
        self::send($code, [
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ]);
    }

    /**
     * Send a publicly cacheable reference response with weak ETag + 304 Not Modified support.
     * ONLY use for non-sensitive public catalog/CMS data — never for orders, auth, or PII.
     */
    public static function publicCached(
        mixed $data = null,
        string $message = 'Success',
        int $maxAge = 60,
        int $staleWhileRevalidate = 300
    ): void {
        self::sendPublicCached([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $maxAge, $staleWhileRevalidate);
    }

    /**
     * Send a publicly cacheable paginated response with ETag + 304 support.
     */
    public static function paginatedPublicCached(
        array $data,
        int $total,
        int $page,
        int $perPage,
        int $maxAge = 60,
        int $staleWhileRevalidate = 300
    ): void {
        self::sendPublicCached([
            'success'    => true,
            'data'       => $data,
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => (int) ceil($total / max($perPage, 1)),
            ],
        ], $maxAge, $staleWhileRevalidate);
    }

    /**
     * Send a created response (201).
     */
    public static function created(mixed $data = null, string $message = 'Created successfully'): void
    {
        self::success($data, $message, 201);
    }

    /**
     * Send an error response.
     */
    public static function error(string $message = 'An error occurred', int $code = 400, mixed $errors = null): void
    {
        $response = [
            'success' => false,
            'message' => $message,
        ];

        if ($errors !== null) {
            $response['errors'] = $errors;
        }

        self::send($code, $response);
    }

    public static function badRequest(string $message = 'Bad request', mixed $errors = null): void
    {
        self::error($message, 400, $errors);
    }

    public static function validationError(mixed $errors = null, string $message = 'Validation failed'): void
    {
        self::error($message, 422, $errors);
    }

    public static function unauthorized(string $message = 'Unauthorized'): void
    {
        self::error($message, 401);
    }

    public static function forbidden(string $message = 'Forbidden'): void
    {
        self::error($message, 403);
    }

    public static function notFound(string $message = 'Resource not found'): void
    {
        self::error($message, 404);
    }

    public static function tooManyRequests(string $message = 'Too many requests. Please try again later.'): void
    {
        self::error($message, 429);
    }

    public static function serverError(string $message = 'Internal server error'): void
    {
        self::error($message, 500);
    }

    /**
     * Paginated response (private / non-cached by default).
     */
    public static function paginated(array $data, int $total, int $page, int $perPage): void
    {
        self::send(200, [
            'success'    => true,
            'data'       => $data,
            'pagination' => [
                'total'       => $total,
                'page'        => $page,
                'per_page'    => $perPage,
                'total_pages' => (int) ceil($total / max($perPage, 1)),
            ],
        ]);
    }

    private static function sendPublicCached(array $body, int $maxAge, int $swr): void
    {
        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $etag = 'W/"' . sha1($json) . '"';

        header("Cache-Control: public, max-age={$maxAge}, stale-while-revalidate={$swr}");
        header("ETag: {$etag}");
        header('Vary: Accept-Encoding, Origin');

        $duration = null;
        if (defined('QEP_START_TIME')) {
            $duration = round((microtime(true) - QEP_START_TIME) * 1000, 2);
            header("X-Response-Time-Ms: {$duration}");
        }

        $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || str_contains($ifNoneMatch, sha1($json)))) {
            http_response_code(304);
            if (class_exists(RequestMetricsService::class)) {
                RequestMetricsService::record(304, 0, $duration);
            }
            exit;
        }

        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        if (class_exists(RequestMetricsService::class)) {
            RequestMetricsService::record(200, strlen($json), $duration);
        }
        echo $json;
        exit;
    }

    /**
     * Send the actual JSON response with private no-store cache headers and exit.
     */
    private static function send(int $code, array $body): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store, no-cache, must-revalidate');

        $duration = null;
        if (defined('QEP_START_TIME')) {
            $duration = round((microtime(true) - QEP_START_TIME) * 1000, 2);
            header("X-Response-Time-Ms: {$duration}");
            header('X-Memory-Peak-Kb: ' . round(memory_get_peak_usage() / 1024, 2));
        }

        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (class_exists(RequestMetricsService::class)) {
            RequestMetricsService::record($code, strlen($json), $duration);
        }

        echo $json;
        exit;
    }
}
