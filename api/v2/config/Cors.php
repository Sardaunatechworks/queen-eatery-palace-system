<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 CORS Configuration
 *
 * Supports Cloud origins (queenspalaceeatery.com, Vercel) and, when operating
 * as a Local LAN Continuity Server (`NODE_ROLE=local`), private RFC1918 / `.lan`
 * restaurant Wi-Fi origins + Chrome Private Network Access preflights.
 */

declare(strict_types=1);

namespace App\Config;

class Cors
{
    public static function handle(): void
    {
        $config = Database::getFullConfig();
        $allowedOrigins = $config['cors']['allowed_origins'] ?? [
            'https://queenspalaceeatery.com',
            'https://www.queenspalaceeatery.com',
            'http://localhost:3000',
            'http://localhost:5173',
            'http://127.0.0.1:5173',
        ];

        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $nodeRole = strtolower((string) (getenv('NODE_ROLE') ?: 'cloud'));

        $isAllowed = in_array($origin, $allowedOrigins, true)
            || in_array('*', $allowedOrigins, true)
            || (!empty($origin) && (bool) preg_match('/^https:\/\/[a-z0-9\-_.]+\.vercel\.app$/i', $origin));

        // When running on the dedicated restaurant LAN server, permit RFC1918 & .lan/.local origins + PWA shell
        if (!$isAllowed && $nodeRole === 'local' && !empty($origin)) {
            $isAllowed = (bool) preg_match(
                '/^https?:\/\/(192\.168\.\d{1,3}\.\d{1,3}|10\.\d{1,3}\.\d{1,3}\.\d{1,3}|172\.(1[6-9]|2\d|3[0-1])\.\d{1,3}\.\d{1,3}|[a-z0-9\-_.]+\.(lan|local))(:\d+)?$/i',
                $origin
            );
        }

        if ($isAllowed && !empty($origin)) {
            header("Access-Control-Allow-Origin: {$origin}");
        }

        if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_PRIVATE_NETWORK']) && $nodeRole === 'local') {
            header('Access-Control-Allow-Private-Network: true');
        }

        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-CSRF-Token, X-Idempotency-Key, X-Device-Id, If-None-Match, Last-Event-ID');
        header('Access-Control-Expose-Headers: Content-Disposition, ETag, Retry-After, X-Response-Time-Ms');
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Max-Age: 86400');
        header('Permissions-Policy: unload=*');

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }
}
