<?php

declare(strict_types=1);

namespace App\Console\Commands\Database;

use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;

class ExportDatabaseCommand extends Command
{
    protected $signature = 'ehadis:db:export
        {--output= : Output path (defaults to storage/app/exports/ehadis-latest.sql.gz)}';

    protected $description = 'Export the PostgreSQL database to a directly importable gzipped SQL dump with SHA-256 checksum';

    public function handle(): int
    {
        $outputOption = $this->option('output');
        $outputPath = is_string($outputOption) && $outputOption !== ''
            ? $outputOption
            : storage_path('app/exports/ehadis-latest.sql.gz');

        if (str_contains($outputPath, '..') || str_contains($outputPath, "\0")) {
            $this->error("Invalid output path: [{$outputPath}].");

            return self::FAILURE;
        }

        $pgDump = trim((string) shell_exec('which pg_dump 2>/dev/null'));
        if ($pgDump === '') {
            $this->warn('pg_dump is not installed in this container. Run the host helper script to dump using the postgres:16.6 container:');
            $this->line('  PowerShell: ./scripts/db-export.ps1');
            $this->line('  Bash:       ./scripts/db-export.sh');

            return self::FAILURE;
        }

        $dir = dirname($outputPath);
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create export directory [{$dir}].");
        }

        /** @var array<string, mixed> $cfg */
        $cfg = config('database.connections.pgsql_direct', []);
        $env = array_merge($_ENV, [
            'PGPASSWORD' => (string) ($cfg['password'] ?? ''),
        ]);

        $dumpCmd = sprintf(
            '%s --clean --if-exists --no-owner --no-privileges -h %s -p %s -U %s -d %s | gzip -c > %s',
            escapeshellcmd($pgDump),
            escapeshellarg((string) ($cfg['host'] ?? 'postgres')),
            escapeshellarg((string) ($cfg['port'] ?? '5432')),
            escapeshellarg((string) ($cfg['username'] ?? 'ehadis')),
            escapeshellarg((string) ($cfg['database'] ?? 'ehadis')),
            escapeshellarg($outputPath),
        );

        $process = Process::fromShellCommandline($dumpCmd, null, $env, null, null);
        $process->mustRun();

        $sha256 = hash_file('sha256', $outputPath);
        if ($sha256 === false) {
            throw new RuntimeException("Unable to compute SHA-256 for [{$outputPath}].");
        }

        file_put_contents($outputPath.'.sha256', $sha256.'  '.basename($outputPath)."\n");

        $this->info("Database exported to [{$outputPath}] (SHA-256: {$sha256}).");

        return self::SUCCESS;
    }
}
