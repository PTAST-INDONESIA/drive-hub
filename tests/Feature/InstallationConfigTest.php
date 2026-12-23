<?php

namespace Tests\Feature;

use App\InstallationConfig;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class InstallationConfigTest extends TestCase
{
    private string $tempDir;

    private string $installationPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = storage_path('framework/testing/installation-'.bin2hex(random_bytes(6)));
        $this->installationPath = $this->tempDir.DIRECTORY_SEPARATOR.'installation.json';

        config([
            'drivehub.installation_path' => $this->installationPath,
            'drivehub.default_sqlite_path' => $this->tempDir.DIRECTORY_SEPARATOR.'drivehub.sqlite',
            'drivehub.allow_runtime_database_override' => false,
        ]);
    }

    protected function tearDown(): void
    {
        if (app()->resolved('db')) {
            DB::purge('sqlite');
        }

        parent::tearDown();

        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }
    }

    public function test_sqlsrv_configuration_encrypts_password_on_disk_and_masks_public_summary(): void
    {
        $config = app(InstallationConfig::class);

        $state = $config->saveDatabaseConfig([
            'driver' => 'sqlsrv',
            'host' => '192.168.10.25',
            'port' => '1433',
            'database' => 'DRIVER_HUB',
            'username' => 'drivehub_app',
            'password' => 'SuperSecret#2026',
            'encrypt' => true,
            'trust_server_certificate' => false,
            'login_timeout' => 99,
        ], installed: false);

        $this->assertTrue($config->hasInstallationFile());
        $this->assertFalse($state['installed']);
        $this->assertSame(60, $state['database']['login_timeout']);

        $rawFile = (string) file_get_contents($this->installationPath);
        $this->assertStringNotContainsString('SuperSecret#2026', $rawFile);
        $this->assertStringContainsString('encrypted_password', $rawFile);

        $built = $config->buildConnectionConfig($state['database']);
        $this->assertSame('sqlsrv', $built['driver']);
        $this->assertSame('192.168.10.25', $built['host']);
        $this->assertSame('1433', $built['port']);
        $this->assertSame('DRIVER_HUB', $built['database']);
        $this->assertSame('drivehub_app', $built['username']);
        $this->assertSame('SuperSecret#2026', $built['password']);
        $this->assertSame('yes', $built['encrypt']);
        $this->assertSame('no', $built['trust_server_certificate']);

        $updated = $config->saveDatabaseConfig([
            'driver' => 'sqlsrv',
            'host' => '192.168.10.30',
            'port' => '',
            'database' => 'DRIVER_HUB',
            'username' => 'drivehub_app',
            'encrypt' => false,
            'trust_server_certificate' => true,
            'login_timeout' => 2,
        ], keepExistingPassword: true);

        $updatedBuilt = $config->buildConnectionConfig($updated['database']);
        $this->assertSame('SuperSecret#2026', $updatedBuilt['password']);
        $this->assertNull($updatedBuilt['port']);
        $this->assertSame('no', $updatedBuilt['encrypt']);
        $this->assertSame('yes', $updatedBuilt['trust_server_certificate']);
        $this->assertSame(3, $updatedBuilt['login_timeout']);

        $summary = $config->publicDatabaseSummary();
        $this->assertSame('runtime', $summary['source']);
        $this->assertSame('sqlsrv', $summary['driver']);
        $this->assertTrue($summary['has_password']);
        $this->assertArrayNotHasKey('password', $summary);
        $this->assertArrayNotHasKey('encrypted_password', $summary);
    }

    public function test_sqlite_configuration_creates_file_and_applies_runtime_override_only_when_enabled(): void
    {
        $config = app(InstallationConfig::class);
        $sqlitePath = $this->tempDir.DIRECTORY_SEPARATOR.'runtime-demo.sqlite';

        $config->ensureSqliteFileExists($sqlitePath);
        $this->assertFileExists($sqlitePath);

        $config->saveDatabaseConfig([
            'driver' => 'sqlite',
            'database' => $sqlitePath,
            'foreign_key_constraints' => true,
        ], installed: true, setupAdminNik: 'IT001');

        $this->assertFalse($config->applyRuntimeDatabaseConfig());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        config(['drivehub.allow_runtime_database_override' => true]);
        $this->assertTrue($config->applyRuntimeDatabaseConfig());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame($sqlitePath, config('database.connections.sqlite.database'));
        $this->assertSame(1, (int) DB::selectOne('SELECT 1 AS ok')->ok);

        $this->assertSame(
            base_path('storage/app/private/custom.sqlite'),
            $config->resolveSqlitePath('storage/app/private/custom.sqlite'),
        );
    }

    public function test_invalid_database_driver_is_rejected(): void
    {
        $config = app(InstallationConfig::class);

        $this->expectException(InvalidArgumentException::class);
        $config->normalizeDatabaseInput(['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'app']);
    }

    public function test_missing_sqlsrv_host_and_null_byte_sqlite_path_are_rejected(): void
    {
        $config = app(InstallationConfig::class);

        try {
            $config->normalizeDatabaseInput(['driver' => 'sqlsrv', 'host' => '   ', 'database' => 'DRIVER_HUB']);
            $this->fail('Expected InvalidArgumentException for empty SQL Server host.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Host SQL Server', $e->getMessage());
        }

        try {
            $config->normalizeDatabaseInput(['driver' => 'sqlite', 'database' => "bad\0path.sqlite"]);
            $this->fail('Expected InvalidArgumentException for null-byte SQLite path.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('tidak valid', $e->getMessage());
        }
    }
}
