<?php

namespace App\Services\System;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Vuelca la base de datos a un archivo. MySQL/MariaDB con mysqldump (sin
 * bloquear tablas) y SQLite con VACUUM INTO. La contraseña va en un archivo
 * temporal, nunca en la línea de comandos (se vería con `ps`).
 */
class DatabaseDumper
{
    /** @return string nombre del archivo creado dentro de $dir */
    public function dump(string $dir): string
    {
        $config = $this->config();

        return match ($config['driver']) {
            'mysql', 'mariadb' => $this->mysql($config, $dir),
            'sqlite' => $this->sqlite($config, $dir),
            default => throw new RuntimeException("La copia automática no admite la base {$config['driver']}."),
        };
    }

    /** Restaura un volcado de MySQL en otra base (prueba de restauración). */
    public function restoreMysql(string $file, string $database): void
    {
        $config = $this->config();
        $this->withDefaultsFile($config, function (string $defaults) use ($file, $database) {
            $result = Process::timeout((int) config('backup.timeout'))
                ->input(fopen($file, 'r'))
                ->run([config('backup.mysql'), "--defaults-extra-file={$defaults}", $database]);
            if ($result->failed()) {
                throw new RuntimeException('No se pudo restaurar: '.trim($result->errorOutput()));
            }
        });
    }

    /** Número de tablas de una base MySQL (para comparar tras restaurar). */
    public function countTables(string $database): int
    {
        $config = $this->config();

        return $this->withDefaultsFile($config, function (string $defaults) use ($database) {
            $result = Process::run([
                config('backup.mysql'), "--defaults-extra-file={$defaults}", '-N', '-B', '-e',
                "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '".addslashes($database)."'",
            ]);
            if ($result->failed()) {
                throw new RuntimeException(trim($result->errorOutput()));
            }

            return (int) trim($result->output());
        });
    }

    public function driver(): string
    {
        return $this->config()['driver'];
    }

    private function config(): array
    {
        return config('database.connections.'.config('database.default'));
    }

    private function mysql(array $config, string $dir): string
    {
        $file = 'database.sql';
        $this->withDefaultsFile($config, function (string $defaults) use ($config, $dir, $file) {
            $result = Process::timeout((int) config('backup.timeout'))->run([
                config('backup.mysqldump'), "--defaults-extra-file={$defaults}",
                '--single-transaction', '--quick', '--routines', '--triggers', '--no-tablespaces',
                '--default-character-set=utf8mb4', '--result-file='.$dir.'/'.$file, $config['database'],
            ]);
            if ($result->failed()) {
                throw new RuntimeException('mysqldump falló: '.trim($result->errorOutput()));
            }
        });

        if (! is_file("{$dir}/{$file}") || filesize("{$dir}/{$file}") === 0) {
            throw new RuntimeException('mysqldump no generó el archivo de la base.');
        }

        return $file;
    }

    private function sqlite(array $config, string $dir): string
    {
        if (($config['database'] ?? '') === ':memory:') {
            throw new RuntimeException('Una base SQLite en memoria no se puede respaldar.');
        }
        $file = 'database.sqlite';
        DB::statement('VACUUM INTO ?', ["{$dir}/{$file}"]);

        return $file;
    }

    private function withDefaultsFile(array $config, callable $callback): mixed
    {
        $quote = fn ($v) => '"'.addcslashes((string) $v, "\\\"").'"';
        $lines = ['[client]', 'user='.$quote($config['username'] ?? ''), 'password='.$quote($config['password'] ?? '')];
        if (! empty($config['unix_socket'])) {
            $lines[] = 'socket='.$quote($config['unix_socket']);
        } else {
            $lines[] = 'host='.$quote($config['host'] ?? '127.0.0.1');
            $lines[] = 'port='.(int) ($config['port'] ?? 3306);
        }

        $path = tempnam(sys_get_temp_dir(), 'crm-db-');
        chmod($path, 0600);
        file_put_contents($path, implode("\n", $lines)."\n");

        try {
            return $callback($path);
        } finally {
            @unlink($path);
        }
    }
}
