<?php
namespace App\Services;

use PDO;
use RuntimeException;

class BackupService
{
    public static function backupDir(): string
    {
        $dir = realpath(__DIR__ . '/../../') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }
        return $dir;
    }

    public static function encryptionKey(): string
    {
        $envKey = getenv('BACKUP_ENCRYPTION_KEY');
        if ($envKey && strlen($envKey) >= 16) {
            return hash('sha256', $envKey, true);
        }
        // Fallback deterministic app key (should be overridden via .env in production)
        return hash('sha256', APP_NAME . '::hardware-pos-backup-key-v1', true);
    }

    /**
     * Generates a pure-PHP SQL dump of all tables, optionally AES-256-CBC encrypted,
     * logs SHA-256 hash in backup_logs, and prunes old backups beyond $keepLast.
     */
    public static function createBackup(
        PDO $pdo,
        bool $encrypt = true,
        string $triggeredBy = 'manual',
        int $keepLast = 30
    ): array {
        $dir = self::backupDir();
        $sql = "-- Hardware Store POS Automated Database Backup\n";
        $sql .= "-- Generated: " . date('Y-m-d H:i:s T') . "\n";
        $sql .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $tRow) {
            $table = $tRow[0];
            $create = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
            $sql .= "DROP TABLE IF EXISTS `{$table}`;\n" . ($create[1] ?? '') . ";\n\n";

            $rows = $pdo->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $cols = array_map(fn($c) => '`' . str_replace('`', '``', $c) . '`', array_keys($row));
                $vals = array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), array_values($row));
                $sql .= "INSERT INTO `{$table}` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n";
            }
            $sql .= "\n";
        }
        $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";

        $stamp = date('Ymd_His');
        $canEncrypt = $encrypt && function_exists('openssl_encrypt');

        if ($canEncrypt) {
            $iv = random_bytes(16);
            $cipher = openssl_encrypt($sql, 'AES-256-CBC', self::encryptionKey(), OPENSSL_RAW_DATA, $iv);
            if ($cipher === false) {
                throw new RuntimeException('AES-256-CBC encryption failed.');
            }
            $payload  = "HWPOS_AES256_V1\n" . $iv . $cipher;
            $filename = "backup_{$stamp}.sql.enc";
        } else {
            $payload  = $sql;
            $filename = "backup_{$stamp}.sql";
        }

        $fullPath = $dir . DIRECTORY_SEPARATOR . $filename;
        if (file_put_contents($fullPath, $payload) === false) {
            throw new RuntimeException("Unable to write backup file to {$fullPath}");
        }

        $size = filesize($fullPath) ?: strlen($payload);
        $hash = hash('sha256', $payload);

        $pdo->prepare("
            INSERT INTO backup_logs (filename, file_size_bytes, encrypted, sha256_hash, status, triggered_by, notes)
            VALUES (?, ?, ?, ?, 'success', ?, ?)
        ")->execute([
            $filename,
            $size,
            $canEncrypt ? 1 : 0,
            $hash,
            $triggeredBy,
            count($tables) . ' tables backed up',
        ]);

        self::pruneOldBackups($dir, $keepLast);

        return [
            'filename'  => $filename,
            'size'      => $size,
            'encrypted' => $canEncrypt,
            'sha256'    => $hash,
            'tables'    => count($tables),
        ];
    }

    private static function pruneOldBackups(string $dir, int $keepLast): void
    {
        $files = glob($dir . DIRECTORY_SEPARATOR . 'backup_*.sql*') ?: [];
        rsort($files);
        foreach (array_slice($files, $keepLast) as $old) {
            @unlink($old);
        }
    }
}
