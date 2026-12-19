<?php
namespace App\Core;

use RuntimeException;

/**
 * Secure file upload handler (MIME-validated, randomized filename, strict size cap).
 */
class Upload
{
    public static function saveProductImage(?array $file): ?string
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Image upload failed. Please try again.');
        }
        if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
            throw new RuntimeException('Product image must be 2 MB or smaller.');
        }

        $tmpPath = (string)($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            throw new RuntimeException('Invalid uploaded file.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime  = (string)$finfo->file($tmpPath);
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($extMap[$mime])) {
            throw new RuntimeException('Only JPG, PNG, and WebP images are allowed.');
        }

        $dir = dirname(__DIR__, 2) . '/assets/uploads/products';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $ht = $dir . '/.htaccess';
        if (!is_file($ht)) {
            file_put_contents($ht, "php_flag engine off\nOptions -ExecCGI\n");
        }

        $name = 'prod_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $extMap[$mime];
        $dest = $dir . '/' . $name;
        if (!move_uploaded_file($tmpPath, $dest)) {
            throw new RuntimeException('Could not save product image.');
        }

        return 'assets/uploads/products/' . $name;
    }
}
