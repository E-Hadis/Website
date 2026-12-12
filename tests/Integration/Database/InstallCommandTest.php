<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use App\Models\Locale;
use Tests\Integration\IntegrationTestCase;
use Tests\Integration\UsesCommittedDatabase;

class InstallCommandTest extends IntegrationTestCase
{
    use UsesCommittedDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir().'/ehadis-install-'.bin2hex(random_bytes(4));
        if (! is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (scandir($this->tempDir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                @unlink($this->tempDir.'/'.$entry);
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_install_imports_gzipped_sql_snapshot_and_verifies_sha256(): void
    {
        $sql = "INSERT INTO locales (code, name, direction, enabled) VALUES ('az', 'Azerbaijani', 'ltr', true) ON CONFLICT (code) DO NOTHING;\n";
        $gzPath = $this->tempDir.'/snapshot.sql.gz';
        $gz = gzopen($gzPath, 'wb9');
        $this->assertNotFalse($gz);
        gzwrite($gz, $sql);
        gzclose($gz);

        $sha = (string) hash_file('sha256', $gzPath);
        file_put_contents($gzPath.'.sha256', $sha."  snapshot.sql.gz\n");

        $this->artisan('ehadis:install', [
            '--from' => $gzPath,
            '--skip-cache' => true,
        ])->assertExitCode(0);

        $this->assertTrue(Locale::query()->where('code', 'az')->exists());
    }

    public function test_install_rejects_corrupted_sha256_checksum(): void
    {
        $gzPath = $this->tempDir.'/bad.sql.gz';
        $gz = gzopen($gzPath, 'wb9');
        $this->assertNotFalse($gz);
        gzwrite($gz, "SELECT 1;\n");
        gzclose($gz);

        file_put_contents($gzPath.'.sha256', str_repeat('0', 64)."  bad.sql.gz\n");

        $this->artisan('ehadis:install', [
            '--from' => $gzPath,
            '--skip-cache' => true,
        ])->assertExitCode(1);
    }
}
