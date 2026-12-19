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
        $envKey = getenv('BACKUP_KEY') ?: getenv('BACKUP_ENCRYPTION_KEY');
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

    /**
     * Verifies a backup snapshot on disk without modifying the live database:
     * 1. Confirms file exists and matches the recorded SHA-256 digest (tamper detection).
     * 2. If AES-256-CBC encrypted, decrypts in memory and verifies valid SQL dump markers.
     * 3. Records verified_at & verification_status on backup_logs.
     */
    public static function verifyBackup(PDO $pdo, string $filename): array
    {
        $fname = basename($filename);
        if (!preg_match('/^backup_\d{8}_\d{6}\.sql(\.enc)?$/', $fname)) {
            throw new RuntimeException('Invalid backup filename.');
        }

        $path = self::backupDir() . DIRECTORY_SEPARATOR . $fname;
        if (!is_file($path)) {
            throw new RuntimeException("Backup file '{$fname}' does not exist on disk.");
        }

        $st = $pdo->prepare("SELECT * FROM backup_logs WHERE filename = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$fname]);
        $logRow = $st->fetch();

        $payload = file_get_contents($path);
        if ($payload === false || $payload === '') {
            throw new RuntimeException('Backup file could not be read or is empty.');
        }

        $actualHash = hash('sha256', $payload);
        if ($logRow && !empty($logRow['sha256_hash']) && !hash_equals((string)$logRow['sha256_hash'], $actualHash)) {
            $pdo->prepare("UPDATE backup_logs SET verified_at = NOW(), verification_status = 'tampered_hash_mismatch' WHERE id = ?")
                ->execute([(int)$logRow['id']]);
            throw new RuntimeException('Integrity verification FAILED: SHA-256 checksum mismatch (file may be corrupted or tampered).');
        }

        $sql = $payload;
        $isEnc = str_ends_with($fname, '.enc') || str_starts_with($payload, "HWPOS_AES256_V1\n");
        if ($isEnc) {
            $header = "HWPOS_AES256_V1\n";
            if (!str_starts_with($payload, $header) || strlen($payload) <= strlen($header) + 16) {
                throw new RuntimeException('Encrypted backup header is malformed.');
            }
            $rest = substr($payload, strlen($header));
            $iv = substr($rest, 0, 16);
            $cipher = substr($rest, 16);
            $decrypted = openssl_decrypt($cipher, 'AES-256-CBC', self::encryptionKey(), OPENSSL_RAW_DATA, $iv);
            if ($decrypted === false) {
                if ($logRow) {
                    $pdo->prepare("UPDATE backup_logs SET verified_at = NOW(), verification_status = 'decrypt_failed' WHERE id = ?")
                        ->execute([(int)$logRow['id']]);
                }
                throw new RuntimeException('AES-256-CBC decryption FAILED. Check BACKUP_KEY / BACKUP_ENCRYPTION_KEY.');
            }
            $sql = $decrypted;
        }

        if (!str_contains($sql, 'SET FOREIGN_KEY_CHECKS=0;') || !str_contains($sql, 'SET FOREIGN_KEY_CHECKS=1;')) {
            throw new RuntimeException('Decrypted SQL payload is missing expected dump boundary markers.');
        }

        $tableCreates = substr_count($sql, 'DROP TABLE IF EXISTS ');
        if ($logRow) {
            $pdo->prepare("UPDATE backup_logs SET verified_at = NOW(), verification_status = 'verified_ok' WHERE id = ?")
                ->execute([(int)$logRow['id']]);
        }

        return [
            'filename'      => $fname,
            'verified'      => true,
            'encrypted'     => $isEnc,
            'sha256'        => $actualHash,
            'table_creates' => $tableCreates,
            'sql_bytes'     => strlen($sql),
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
