<?php

declare(strict_types=1);

namespace KrushiKendra\Domain;

use KrushiKendra\AppException;
use KrushiKendra\ShopContext;
use PDO;

/**
 * Manual owner-triggered AES-256-GCM encrypted SQL dump export and restore.
 */
final class Backup
{
    private const string MAGIC = 'KKBAK1';
    private const string CIPHER = 'aes-256-gcm';
    private const int PBKDF2_ITERS = 50000;

    /**
     * Streams a full encrypted SQL dump through $streamOut without writing any server file.
     */
    public static function exportEncrypted(PDO $pdo, string $passphrase, callable $streamOut): void
    {
        if (mb_strlen($passphrase) < 6) {
            throw new AppException('invalid_passphrase', 'Backup passphrase must be at least 6 characters', 422);
        }

        $salt = random_bytes(16);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, self::PBKDF2_ITERS, 32, true);

        $streamOut(self::MAGIC . $salt);

        $emitEncryptedChunk = static function (string $plainChunk) use ($key, $streamOut): void {
            if ($plainChunk === '') {
                return;
            }
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($plainChunk, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
            if ($cipher === false || strlen($tag) !== 16) {
                throw new AppException('backup_encrypt_failed', 'OpenSSL AES-256-GCM encryption failed', 500);
            }
            $streamOut(pack('N', strlen($cipher)) . $iv . $tag . $cipher);
        };

        $emitEncryptedChunk("SET FOREIGN_KEY_CHECKS = 0;\n");

        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $tableName = str_replace('`', '', (string) $table);
            $createRow = $pdo->query("SHOW CREATE TABLE `{$tableName}`")->fetch(PDO::FETCH_ASSOC);
            $createSql = (string) ($createRow['Create Table'] ?? '');
            if ($createSql !== '') {
                $emitEncryptedChunk("DROP TABLE IF EXISTS `{$tableName}`;\n{$createSql};\n");
            }

            $rows = $pdo->query("SELECT * FROM `{$tableName}`")->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                continue;
            }

            $cols = array_map(static fn ($c): string => '`' . str_replace('`', '', (string) $c) . '`', array_keys($rows[0]));
            $colList = implode(', ', $cols);
            $batch = [];
            foreach ($rows as $row) {
                $vals = [];
                foreach ($row as $v) {
                    $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
                }
                $batch[] = '(' . implode(', ', $vals) . ')';
                if (count($batch) >= 100) {
                    $emitEncryptedChunk("INSERT INTO `{$tableName}` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $emitEncryptedChunk("INSERT INTO `{$tableName}` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
        }

        $emitEncryptedChunk("SET FOREIGN_KEY_CHECKS = 1;\n");

        $pdo->exec('UPDATE shops SET last_backup_at = NOW()');
    }

    /**
     * Decrypts a streamed KKBAK1 AES-256-GCM archive.
     */
    public static function decrypt(string $encrypted, string $passphrase): string
    {
        $headerLen = strlen(self::MAGIC) + 16;
        if (strlen($encrypted) <= $headerLen || !str_starts_with($encrypted, self::MAGIC)) {
            throw new AppException('invalid_backup_format', 'Unrecognized encrypted backup format', 422);
        }

        $salt = substr($encrypted, strlen(self::MAGIC), 16);
        $key = hash_pbkdf2('sha256', $passphrase, $salt, self::PBKDF2_ITERS, 32, true);

        $offset = $headerLen;
        $totalLen = strlen($encrypted);
        $plain = '';

        while ($offset < $totalLen) {
            if ($offset + 4 + 12 + 16 > $totalLen) {
                throw new AppException('invalid_backup_passphrase', 'Truncated backup chunk', 422);
            }
            $unpacked = unpack('Nlen', substr($encrypted, $offset, 4));
            $cipherLen = (int) ($unpacked['len'] ?? 0);
            $offset += 4;
            $iv = substr($encrypted, $offset, 12);
            $offset += 12;
            $tag = substr($encrypted, $offset, 16);
            $offset += 16;
            if ($cipherLen <= 0 || $offset + $cipherLen > $totalLen) {
                throw new AppException('invalid_backup_passphrase', 'Corrupt backup chunk length', 422);
            }
            $cipher = substr($encrypted, $offset, $cipherLen);
            $offset += $cipherLen;

            $chunk = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($chunk === false) {
                throw new AppException('invalid_backup_passphrase', 'Incorrect passphrase or tampered backup', 422);
            }
            $plain .= $chunk;
        }

        return $plain;
    }

    /**
     * Restores a plain SQL dump produced by Backup::exportEncrypted().
     */
    public static function restore(PDO $pdo, string $plainSql): void
    {
        foreach (self::splitSqlStatements($plainSql) as $stmt) {
            $pdo->exec($stmt);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function status(PDO $pdo, ShopContext $ctx): array
    {
        $shopStmt = $pdo->prepare('SELECT last_backup_at FROM shops WHERE shop_id = ? LIMIT 1');
        $shopStmt->execute([$ctx->shopId]);
        $lastBackupAt = $shopStmt->fetchColumn();

        $sizeStmt = $pdo->query(
            'SELECT COALESCE(SUM(data_length + index_length), 0)
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()'
        );
        $dbBytes = (int) ($sizeStmt !== false ? $sizeStmt->fetchColumn() : 0);

        return [
            'last_backup_at' => $lastBackupAt !== false ? $lastBackupAt : null,
            'db_bytes' => $dbBytes,
            'disk_limit_bytes' => 5 * 1024 * 1024 * 1024,
        ];
    }

    /**
     * Splits SQL statements respecting single-quoted and backtick-quoted strings.
     *
     * @return array<int, string>
     */
    private static function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $buf = '';
        $inSingle = false;
        $inBacktick = false;
        $len = strlen($sql);

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($ch === '\\' && $inSingle && $i + 1 < $len) {
                $buf .= $ch . $sql[$i + 1];
                $i++;
                continue;
            }
            if ($ch === "'" && !$inBacktick) {
                if ($inSingle && $i + 1 < $len && $sql[$i + 1] === "'") {
                    $buf .= "''";
                    $i++;
                    continue;
                }
                $inSingle = !$inSingle;
                $buf .= $ch;
                continue;
            }
            if ($ch === '`' && !$inSingle) {
                $inBacktick = !$inBacktick;
                $buf .= $ch;
                continue;
            }
            if ($ch === ';' && !$inSingle && !$inBacktick) {
                $trimmed = trim($buf);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $buf = '';
                continue;
            }
            $buf .= $ch;
        }

        $tail = trim($buf);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }
}
