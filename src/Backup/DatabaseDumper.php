<?php

declare(strict_types=1);

namespace App\Backup;

use Doctrine\DBAL\Connection;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Writes a gzip-compressed SQL dump of the application database to a file.
 * Uses mariadb-dump (or mysqldump) with --single-transaction, so the site keeps working.
 * The password goes through the MYSQL_PWD environment variable, never the command line.
 */
class DatabaseDumper
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @throws \RuntimeException
     */
    public function dumpTo(string $gzipPath): int
    {
        $params = $this->connection->getParams();
        $binary = (new ExecutableFinder())->find('mariadb-dump') ?? (new ExecutableFinder())->find('mysqldump');
        if (null === $binary) {
            throw new \RuntimeException('mariadb-dump / mysqldump bulunamadı.');
        }
        $database = (string) ($params['dbname'] ?? '');
        if ('' === $database) {
            throw new \RuntimeException('Veritabanı adı okunamadı.');
        }
        $command = [$binary, '--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob', '--no-tablespaces', '--default-character-set=utf8mb4'];
        $version = new Process([$binary, '--version']);
        $version->run();
        if (!str_contains(strtolower($version->getOutput()), 'mariadb') && 1 === preg_match('/\b(?:Ver|Distrib) 8\./', $version->getOutput())) {
            // MySQL 8 client against MariaDB: skip the column statistics query MariaDB lacks.
            $command[] = '--column-statistics=0';
        }
        if (!empty($params['unix_socket'])) {
            $command[] = '--socket='.$params['unix_socket'];
        } else {
            $command[] = '--host='.($params['host'] ?? '127.0.0.1');
            $command[] = '--port='.(string) ($params['port'] ?? 3306);
        }
        $command[] = '--user='.($params['user'] ?? 'root');
        $command[] = $database;

        $gz = gzopen($gzipPath, 'wb6');
        if (false === $gz) {
            throw new \RuntimeException('Yedek dosyası açılamadı.');
        }
        $errors = '';
        $process = new Process($command, null, ['MYSQL_PWD' => (string) ($params['password'] ?? '')], null, 3600);
        try {
            $process->run(static function (string $type, string $buffer) use ($gz, &$errors): void {
                if (Process::OUT === $type) {
                    gzwrite($gz, $buffer);
                } else {
                    $errors .= $buffer;
                }
            });
        } finally {
            gzclose($gz);
        }
        if (!$process->isSuccessful()) {
            @unlink($gzipPath);
            throw new \RuntimeException('Veritabanı yedeği alınamadı: '.mb_substr(trim($errors), 0, 300));
        }
        $size = filesize($gzipPath);

        return false === $size ? 0 : $size;
    }
}
