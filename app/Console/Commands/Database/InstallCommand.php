<?php

declare(strict_types=1);

namespace App\Console\Commands\Database;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class InstallCommand extends Command
{
    protected $signature = 'ehadis:install
        {--from= : Path to a .sql or .sql.gz export file (defaults to storage/app/exports/ehadis-latest.sql.gz if present)}
        {--fresh : Drop all tables before installing}
        {--skip-cache : Skip Redis projection reconciliation after install}';

    protected $description = 'Install e-hadis.net: auto-import latest SQL export if present, otherwise migrate and seed core dictionaries';

    public function handle(): int
    {
        $fromOption = $this->option('from');
        $defaultGz = storage_path('app/exports/ehadis-latest.sql.gz');
        $defaultSql = storage_path('app/exports/ehadis-latest.sql');

        $importPath = null;
        if (is_string($fromOption) && $fromOption !== '') {
            if (str_contains($fromOption, '..') || str_contains($fromOption, "\0")) {
                $this->error("Invalid --from path: [{$fromOption}].");

                return self::FAILURE;
            }
            if (! is_file($fromOption) || ! is_readable($fromOption)) {
                $this->error("Export file not found or not readable: [{$fromOption}].");

                return self::FAILURE;
            }
            $importPath = $fromOption;
        } elseif (is_file($defaultGz) && is_readable($defaultGz)) {
            $importPath = $defaultGz;
        } elseif (is_file($defaultSql) && is_readable($defaultSql)) {
            $importPath = $defaultSql;
        }

        if ((bool) $this->option('fresh')) {
            $this->info('Dropping existing tables on pgsql_direct...');
            $this->call('db:wipe', ['--database' => 'pgsql_direct', '--force' => true]);
            DB::purge('pgsql_direct');
            DB::reconnect('pgsql_direct');
        }

        if ($importPath !== null) {
            try {
                $this->verifyOptionalSha256($importPath);
                $this->info("Importing SQL snapshot from [{$importPath}]...");
                $this->importSqlFile($importPath);
                $this->info('SQL snapshot imported successfully.');
            } catch (Throwable $e) {
                $this->error('SQL import failed: '.$e->getMessage());

                return self::FAILURE;
            }

            $this->info('Running any pending migrations on pgsql_direct...');
            if ($this->call('migrate', ['--database' => 'pgsql_direct', '--force' => true]) !== self::SUCCESS) {
                return self::FAILURE;
            }
        } else {
            $this->info('No SQL export found in storage/app/exports/; running migrations and core seeders...');
            if ($this->call('migrate', ['--database' => 'pgsql_direct', '--force' => true]) !== self::SUCCESS) {
                return self::FAILURE;
            }

            foreach ([
                'Database\\Seeders\\LocaleSeeder',
                'Database\\Seeders\\LicenseSeeder',
                'Database\\Seeders\\RoleSeeder',
                'Database\\Seeders\\ContributorRoleSeeder',
                'Database\\Seeders\\LocalizedRouteSegmentSeeder',
            ] as $seederClass) {
                if (class_exists($seederClass)) {
                    $this->call('db:seed', ['--class' => $seederClass, '--force' => true]);
                }
            }
        }

        if (! (bool) $this->option('skip-cache')) {
            $this->info('Reconciling Redis read models...');
            $this->call('ehadis:reconcile');
        }

        $this->info('e-hadis.net installation completed.');

        return self::SUCCESS;
    }

    private function verifyOptionalSha256(string $path): void
    {
        $checksumFile = $path.'.sha256';
        if (! is_file($checksumFile)) {
            return;
        }

        $raw = trim((string) file_get_contents($checksumFile));
        $parts = preg_split('/\s+/', $raw) ?: [];
        $expected = strtolower($parts[0] ?? '');
        $actual = hash_file('sha256', $path);

        if ($actual === false || $expected === '' || ! hash_equals($expected, strtolower($actual))) {
            throw new RuntimeException("SHA-256 checksum mismatch for [{$path}] against [{$checksumFile}].");
        }
    }

    private function importSqlFile(string $path): void
    {
        $isGzip = str_ends_with(strtolower($path), '.gz');
        $psqlBinary = trim((string) shell_exec('which psql 2>/dev/null'));

        if ($psqlBinary !== '') {
            $this->importViaPsql($psqlBinary, $path, $isGzip);

            return;
        }

        $this->importViaPdo($path, $isGzip);
    }

    private function importViaPsql(string $psqlBinary, string $path, bool $isGzip): void
    {
        /** @var array<string, mixed> $cfg */
        $cfg = config('database.connections.pgsql_direct', []);
        $env = array_merge($_ENV, [
            'PGPASSWORD' => (string) ($cfg['password'] ?? ''),
        ]);

        $cmd = sprintf(
            '%s -v ON_ERROR_STOP=1 -h %s -p %s -U %s -d %s',
            escapeshellcmd($psqlBinary),
            escapeshellarg((string) ($cfg['host'] ?? 'postgres')),
            escapeshellarg((string) ($cfg['port'] ?? '5432')),
            escapeshellarg((string) ($cfg['username'] ?? 'ehadis')),
            escapeshellarg((string) ($cfg['database'] ?? 'ehadis')),
        );

        $shellCmd = $isGzip
            ? sprintf('gzip -dc %s | %s', escapeshellarg($path), $cmd)
            : sprintf('%s < %s', $cmd, escapeshellarg($path));

        $process = Process::fromShellCommandline($shellCmd, null, $env, null, null);
        $process->mustRun();
    }

    private function importViaPdo(string $path, bool $isGzip): void
    {
        $sql = $this->readSqlContent($path, $isGzip);
        if (trim($sql) === '') {
            return;
        }

        /** @var PDO $pdo */
        $pdo = DB::connection('pgsql_direct')->getPdo();
        $pdo->exec($sql);
    }

    private function readSqlContent(string $path, bool $isGzip): string
    {
        if (! $isGzip) {
            $content = file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException("Unable to read SQL file [{$path}].");
            }

            return $content;
        }

        $handle = gzopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open gzipped SQL file [{$path}].");
        }

        $buffer = '';
        try {
            while (! gzeof($handle)) {
                $chunk = gzread($handle, 65536);
                if ($chunk === false) {
                    throw new RuntimeException("Error while decompressing [{$path}].");
                }
                $buffer .= $chunk;
            }
        } finally {
            gzclose($handle);
        }

        return $buffer;
    }
}
