<?php
/**
 * Queen's Palace Eatery & Event Hall - V2 File Upload Service
 *
 * Secure image upload service with automatic GD resizing (max 1200px),
 * WebP compression (quality 82), 400px thumbnail generation (`thumb_...`),
 * original backup preservation, and graceful fallback when GD/WebP is unavailable.
 */

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;

class FileUploadService
{
    private string $basePath;
    private string $baseUrl;
    private int $maxSize;
    private array $allowedTypes;
    private array $allowedExtensions;
    private bool $preserveOriginals;

    public function __construct()
    {
        $config = $this->loadConfig();
        $this->basePath          = $config['base_path'];
        $this->baseUrl           = $config['base_url'];
        $this->maxSize           = $config['max_size'];
        $this->allowedTypes      = $config['allowed_types'];
        $this->allowedExtensions = $config['allowed_extensions'];
        $this->preserveOriginals = (bool) ($config['preserve_originals'] ?? true);
    }

    /**
     * Upload and optimise an image file in the specified subfolder.
     *
     * @param array  $file       The $_FILES element (e.g., $_FILES['image'])
     * @param string $subfolder  Target subfolder (e.g., 'menu', 'profile', 'cms')
     * @return array             ['success' => bool, 'path' => string, 'url' => string, ...]
     */
    public function upload(array $file, string $subfolder): array
    {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['success' => false, 'error' => $this->getUploadError($file['error'])];
        }

        if ($file['size'] > $this->maxSize) {
            $maxMB = round($this->maxSize / (1024 * 1024), 1);
            return ['success' => false, 'error' => "File size exceeds {$maxMB}MB limit"];
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);

        if (!in_array($mimeType, $this->allowedTypes, true)) {
            return ['success' => false, 'error' => 'Invalid file type. Allowed: ' . implode(', ', $this->allowedExtensions)];
        }

        $originalExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($originalExtension, $this->allowedExtensions, true)) {
            return ['success' => false, 'error' => 'Invalid file extension. Allowed: ' . implode(', ', $this->allowedExtensions)];
        }

        $extension = $this->mimeToExtension($mimeType);
        $tokenId = bin2hex(random_bytes(12)) . '_' . time();

        $targetDir = $this->basePath . '/' . $subfolder;
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        // First move the validated upload safely
        $rawFilename = 'raw_' . $tokenId . '.' . $extension;
        $rawTargetPath = $targetDir . '/' . $rawFilename;

        $saved = is_uploaded_file($file['tmp_name'])
            ? move_uploaded_file($file['tmp_name'], $rawTargetPath)
            : (PHP_SAPI === 'cli' ? copy($file['tmp_name'], $rawTargetPath) : false);

        if (!$saved) {
            return ['success' => false, 'error' => 'Failed to save uploaded file'];
        }

        // Attempt GD resize + WebP + 400px thumbnail optimisation
        $optimised = $this->optimiseImageToWebp($rawTargetPath, $mimeType, $targetDir, $tokenId);

        if ($optimised !== null) {
            if ($this->preserveOriginals) {
                $origDir = $targetDir . '/originals';
                if (!is_dir($origDir)) {
                    @mkdir($origDir, 0755, true);
                }
                @rename($rawTargetPath, $origDir . '/' . $rawFilename);
            } else {
                @unlink($rawTargetPath);
            }

            $relativePath = $subfolder . '/' . $optimised['filename'];
            $thumbRelPath = $subfolder . '/' . $optimised['thumb_filename'];

            return [
                'success'       => true,
                'path'          => $relativePath,
                'url'           => $this->baseUrl . '/' . $relativePath,
                'thumbnail_url' => $this->baseUrl . '/' . $thumbRelPath,
                'filename'      => $optimised['filename'],
                'original_name' => $file['name'],
                'mime_type'     => 'image/webp',
                'size'          => $optimised['size'],
                'optimised'     => true,
            ];
        }

        // Fallback if GD/WebP is unavailable on host: rename raw_<id> to standard <id>.<ext>
        $fallbackFilename = $tokenId . '.' . $extension;
        $fallbackPath = $targetDir . '/' . $fallbackFilename;
        @rename($rawTargetPath, $fallbackPath);

        $relativePath = $subfolder . '/' . $fallbackFilename;

        return [
            'success'       => true,
            'path'          => $relativePath,
            'url'           => $this->baseUrl . '/' . $relativePath,
            'filename'      => $fallbackFilename,
            'original_name' => $file['name'],
            'mime_type'     => $mimeType,
            'size'          => (int) (@filesize($fallbackPath) ?: $file['size']),
            'optimised'     => false,
        ];
    }

    /**
     * Resize to max 1200px & encode WebP (q=82) + 400px thumbnail using PHP GD.
     * Returns null if GD or WebP support is unavailable.
     */
    public function optimiseImageToWebp(
        string $sourcePath,
        string $mimeType,
        string $targetDir,
        string $tokenId
    ): ?array {
        if (!extension_loaded('gd') || !function_exists('imagewebp')) {
            return null;
        }

        $srcImg = match ($mimeType) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($sourcePath) : false,
            'image/png'  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($sourcePath) : false,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            default      => false,
        };

        if (!$srcImg) {
            return null;
        }

        $origW = imagesx($srcImg);
        $origH = imagesy($srcImg);
        if ($origW <= 0 || $origH <= 0) {
            imagedestroy($srcImg);
            return null;
        }

        $mainFilename = 'opt_' . $tokenId . '.webp';
        $thumbFilename = 'thumb_opt_' . $tokenId . '.webp';
        $mainPath = $targetDir . '/' . $mainFilename;
        $thumbPath = $targetDir . '/' . $thumbFilename;

        $mainOk = $this->writeResizedWebp($srcImg, $origW, $origH, 1200, 82, $mainPath);
        $thumbOk = $this->writeResizedWebp($srcImg, $origW, $origH, 400, 78, $thumbPath);

        imagedestroy($srcImg);

        if (!$mainOk || !file_exists($mainPath)) {
            @unlink($mainPath);
            @unlink($thumbPath);
            return null;
        }

        if (!$thumbOk) {
            @copy($mainPath, $thumbPath);
        }

        return [
            'filename'       => $mainFilename,
            'thumb_filename' => $thumbFilename,
            'size'           => (int) (@filesize($mainPath) ?: 0),
        ];
    }

    private function writeResizedWebp(
        \GdImage $srcImg,
        int $origW,
        int $origH,
        int $maxDim,
        int $quality,
        string $destPath
    ): bool {
        $scale = min(1.0, $maxDim / max($origW, $origH));
        $dstW = max(1, (int) round($origW * $scale));
        $dstH = max(1, (int) round($origH * $scale));

        $canvas = imagecreatetruecolor($dstW, $dstH);
        if (!$canvas) {
            return false;
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
        imagefilledrectangle($canvas, 0, 0, $dstW, $dstH, $transparent);

        $resampled = imagecopyresampled($canvas, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $origW, $origH);
        $written = $resampled ? @imagewebp($canvas, $destPath, $quality) : false;

        imagedestroy($canvas);
        return (bool) $written;
    }

    /**
     * Delete a previously uploaded file (and its companion thumbnail if present).
     */
    public function delete(string $relativePath): bool
    {
        if (empty($relativePath)) {
            return false;
        }

        $fullPath = $this->basePath . '/' . $relativePath;
        $realBase = realpath($this->basePath);
        $realPath = realpath($fullPath);

        if ($realBase === false || $realPath === false || !str_starts_with($realPath, $realBase)) {
            return false;
        }

        if (file_exists($fullPath)) {
            $deleted = unlink($fullPath);
            $dir = dirname($realPath);
            $base = basename($realPath);
            $thumbCandidate = $dir . '/thumb_' . $base;
            if (file_exists($thumbCandidate) && str_starts_with($thumbCandidate, $realBase)) {
                @unlink($thumbCandidate);
            }
            return $deleted;
        }

        return false;
    }

    private function mimeToExtension(string $mimeType): string
    {
        return match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'bin',
        };
    }

    private function getUploadError(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE   => 'File exceeds server upload size limit',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds form upload size limit',
            UPLOAD_ERR_PARTIAL    => 'File was only partially uploaded',
            UPLOAD_ERR_NO_FILE    => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Server temporary directory missing',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
            UPLOAD_ERR_EXTENSION  => 'Upload blocked by server extension',
            default               => 'Unknown upload error',
        };
    }

    private function loadConfig(): array
    {
        try {
            $fullConfig = Database::getFullConfig();
            if (isset($fullConfig['uploads'])) {
                return $fullConfig['uploads'];
            }
        } catch (\Throwable $e) {
            // Fallback below
        }

        $configPath = dirname(__DIR__) . '/private/config.php';
        if (file_exists($configPath)) {
            $cfg = require $configPath;
            return $cfg['uploads'];
        }

        return [
            'base_path'          => dirname(__DIR__, 2) . '/uploads',
            'base_url'           => '/uploads',
            'max_size'           => 5 * 1024 * 1024,
            'allowed_types'      => ['image/jpeg', 'image/png', 'image/webp'],
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp'],
            'preserve_originals' => true,
        ];
    }
}
