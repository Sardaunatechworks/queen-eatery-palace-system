<?php
$zipFile = __DIR__ . '/api_production.zip';
if (file_exists($zipFile)) {
    unlink($zipFile);
}

$apiDir = __DIR__ . '/api';
$items = [
    'config', 'controllers', 'helpers', 'middleware', 'migrations',
    'private', 'services', 'uploads', 'v2', 'index.php', 'extract.php', '.htaccess', 'robots.txt', '.env', 'production_database_dump.sql'
];

if (class_exists('ZipArchive')) {
    $zip = new ZipArchive();
    if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        die("Failed to create zip\n");
    }

    foreach ($items as $item) {
        $fullPath = $apiDir . '/' . $item;
        if (is_file($fullPath)) {
            $zip->addFile($fullPath, $item);
        } elseif (is_dir($fullPath)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($fullPath, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($files as $file) {
                $filePath = $file->getRealPath();
                $relativePath = substr($filePath, strlen($apiDir) + 1);
                // Convert any Windows backslashes to Linux forward slashes
                $linuxPath = str_replace('\\', '/', $relativePath);
                $zip->addFile($filePath, $linuxPath);
            }
        }
    }
    $zip->close();
    echo "SUCCESS: api_production.zip created with ZipArchive.\n";
} else {
    // Fallback to python3 zipfile
    $itemsJson = json_encode($items);
    $pyCmd = "python3 -c " . escapeshellarg("
import os, zipfile, json
zip_path = '$zipFile'
api_dir = '$apiDir'
items = json.loads('$itemsJson')

with zipfile.ZipFile(zip_path, 'w', zipfile.ZIP_DEFLATED) as zf:
    for item in items:
        full_path = os.path.join(api_dir, item)
        if os.path.isfile(full_path):
            zf.write(full_path, item)
        elif os.path.isdir(full_path):
            for root, dirs, files in os.walk(full_path):
                for f in files:
                    file_full_path = os.path.join(root, f)
                    rel_path = os.path.relpath(file_full_path, api_dir).replace('\\\\', '/')
                    zf.write(file_full_path, rel_path)
print('SUCCESS: api_production.zip created with python3 fallback.')
");
    system($pyCmd, $ret);
    if ($ret !== 0) {
        die("Failed to create api_production.zip via python fallback.\n");
    }
}
