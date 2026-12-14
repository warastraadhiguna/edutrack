<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use PDO;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class DatabaseBackupService
{
    public function download(): BinaryFileResponse
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $extension = match ($driver) {
            'sqlite' => 'sqlite',
            'mysql', 'mariadb' => 'sql',
            default => throw new RuntimeException("Database backup is unavailable for the {$driver} driver."),
        };

        $path = $this->temporaryFile();

        try {
            match ($driver) {
                'sqlite' => $connection->statement('VACUUM INTO ?', [$path]),
                'mysql', 'mariadb' => $this->dumpMysql($connection, $path),
            };

            clearstatcache(true, $path);

            if (! filesize($path)) {
                throw new RuntimeException('The database backup file is empty.');
            }

            $filename = 'edutrack-backup-'.now()->format('Y-m-d_His').'.'.$extension;

            $response = response()->download($path, $filename, ['Content-Type' => 'application/octet-stream']);
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');

            return $response->deleteFileAfterSend(true);
        } catch (Throwable $exception) {
            unlink($path);

            throw $exception;
        }
    }

    private function dumpMysql(Connection $connection, string $path): void
    {
        $settings = array_filter([
            'host' => $connection->getConfig('host'),
            'port' => $connection->getConfig('port'),
            'user' => $connection->getConfig('username'),
            'password' => $connection->getConfig('password'),
            'socket' => $connection->getConfig('unix_socket'),
            'default-character-set' => $connection->getConfig('charset'),
            'ssl-ca' => $connection->getConfig('options')[PDO::MYSQL_ATTR_SSL_CA] ?? null,
        ], fn ($value): bool => $value !== null && $value !== '');

        // Keep credentials out of the process arguments and backup output.
        $options = "[client]\n";
        foreach ($settings as $name => $value) {
            $escaped = strtr((string) $value, [
                '\\' => '\\\\',
                '"' => '\\"',
                "\n" => '\\n',
                "\r" => '\\r',
                "\t" => '\\t',
            ]);
            $options .= "{$name}=\"{$escaped}\"\n";
        }

        $defaults = $this->temporaryFile();

        try {
            if (file_put_contents($defaults, $options) !== strlen($options)) {
                throw new RuntimeException('Could not write the database client options.');
            }

            $binary = config('database.backup_binary')
                ?: ($connection->getDriverName() === 'mariadb' ? 'mariadb-dump' : 'mysqldump');

            $result = Process::timeout(120)->run([
                $binary,
                '--defaults-file='.$defaults,
                '--single-transaction',
                '--quick',
                '--no-tablespaces',
                '--hex-blob',
                '--result-file='.$path,
                '--',
                $connection->getDatabaseName(),
            ]);

            if ($result->failed()) {
                throw new RuntimeException('The database dump command failed with exit code '.$result->exitCode().'.');
            }
        } finally {
            unlink($defaults);
        }
    }

    private function temporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'edutrack-backup-');

        if ($path === false) {
            throw new RuntimeException('Could not create a temporary database backup file.');
        }

        return $path;
    }
}
