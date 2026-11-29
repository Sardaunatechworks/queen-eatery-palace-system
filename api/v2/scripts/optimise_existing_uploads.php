<?php
/**
 * CLI Utility: Optimise Existing Uploaded Images (Dry-Run by Default)
 *
 * Scans api/uploads/{menu,cms,profile} for large unoptimised JPEG/PNG images,
 * generates resized WebP + 400px thumbnails alongside originals without deleting
 * any original files.
 *
 * Usage:
 *   php api/v2/scripts/optimise_existing_uploads.php            # Dry-run report only
 *   php api/v2/scripts/optimise_existing_uploads.php --apply    # Generate WebP + thumbnails (preserves originals)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

define('QEP_APP', true);
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/FileUploadService.php';

$apply = in_array('--apply', $argv ?? [], true);
$uploadsBase = dirname(__DIR__, 2) . '/uploads';

echo "=== Queen's Palace Upload Optimiser (" . ($apply ? 'APPLY MODE' : 'DRY-RUN MODE') . ") ===\n";
echo "Uploads directory: {$uploadsBase}\n";

if (!is_dir($uploadsBase)) {
    echo "No uploads directory found. Exiting.\n";
    exit(0);
}

$service = new \App\Services\FileUploadService();
$finfo = new \finfo(FILEINFO_MIME_TYPE);

$iterator = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($uploadsBase, \FilesystemIterator::SKIP_DOTS)
);

$scanned = 0;
$candidates = 0;
$bytesBefore = 0;
$bytesAfter = 0;

foreach ($iterator as $fileInfo) {
    if (!$fileInfo->isFile()) {
        continue;
    }
    $path = $fileInfo->getPathname();
    $filename = $fileInfo->getFilename();

    // Skip already-optimised files, thumbnails, and backed-up originals
    if (
        str_contains($path, '/originals/') ||
        str_starts_with($filename, 'opt_') ||
        str_starts_with($filename, 'thumb_')
    ) {
        continue;
    }

    $scanned++;
    $mime = (string) $finfo->file($path);
    if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
        continue;
    }

    $size = (int) $fileInfo->getSize();
    $candidates++;
    $bytesBefore += $size;

    echo sprintf(" - Candidate: %s (%s, %.1f KB)\n", $path, $mime, $size / 1024);

    if ($apply) {
        $dir = dirname($path);
        $stem = preg_replace('/[^a-zA-Z0-9_]/', '_', pathinfo($filename, PATHINFO_FILENAME));
        $res = $service->optimiseImageToWebp($path, $mime, $dir, (string) $stem);
        if ($res !== null) {
            $bytesAfter += $res['size'];
            echo sprintf("   -> Generated %s (%.1f KB) + %s (original preserved)\n", $res['filename'], $res['size'] / 1024, $res['thumb_filename']);
        } else {
            $bytesAfter += $size;
            echo "   -> Skipped (GD/WebP unavailable on this PHP runtime)\n";
        }
    }
}

echo "\nSummary:\n";
echo "  Files scanned: {$scanned}\n";
echo "  Optimisation candidates: {$candidates}\n";
echo sprintf("  Total candidate size: %.2f MB\n", $bytesBefore / 1048576);
if ($apply && $candidates > 0) {
    echo sprintf("  New WebP total size: %.2f MB\n", $bytesAfter / 1048576);
} elseif (!$apply && $candidates > 0) {
    echo "  Re-run with --apply to generate WebP + thumbnails (originals are preserved).\n";
}
