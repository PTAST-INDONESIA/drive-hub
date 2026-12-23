<?php

namespace Tests\Feature;

use App\InstallationConfig;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminDatabaseSettingsTest extends TestCase
{
    private string $tempDir;

    private string $installationPath;

    private string $sourceSqlitePath;

    private string $targetSqlitePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = storage_path('framework/testing/admin-db-settings-'.bin2hex(random_bytes(6)));
        @mkdir($this->tempDir, 0755, true);
        $this->installationPath = $this->tempDir.DIRECTORY_SEPARATOR.'installation.json';
        $this->sourceSqlitePath = $this->tempDir.DIRECTORY_SEPARATOR.'source.sqlite';
        $this->targetSqlitePath = $this->tempDir.DIRECTORY_SEPARATOR.'target.sqlite';
        touch($this->sourceSqlitePath);

        config([
            'drivehub.installation_path' => $this->installationPath,
            'drivehub.default_sqlite_path' => $this->sourceSqlitePath,
            'drivehub.allow_runtime_database_override' => true,
            'drivehub.enforce_setup_gate' => false,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->sourceSqlitePath,
        ]);

        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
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

    public function test_only_it_role_can_access_database_settings_page_and_api(): void
    {
        $ga = User::factory()->ga()->create(['nik' => 'GA001', 'password' => Hash::make('Secret123!')]);
        $driver = User::factory()->driver()->create(['nik' => 'DRV001', 'password' => Hash::make('Secret123!')]);
        $it = User::factory()->setupAdmin()->create(['nik' => 'IT001', 'password' => Hash::make('Secret123!')]);

        $this->actingAs($ga)->get('/admin/ga/database')->assertNotFound();
        $this->actingAs($ga)->getJson('/api/v1/admin/settings/database')->assertForbidden();
        $this->flushSession();
        $this->actingAs($driver)->getJson('/api/v1/admin/settings/database')->assertForbidden();
        $this->flushSession();

        $this->actingAs($it)->get('/admin/it/database')->assertOk()->assertSee('Pengaturan Database');

        $this->actingAs($it)->getJson('/api/v1/admin/settings/database')
            ->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.summary.driver', 'sqlite')
            ->assertJsonPath('data.setup_admin.nik', 'IT001')
            ->assertJsonMissingPath('data.summary.password')
            ->assertJsonMissingPath('data.summary.encrypted_password');
    }

    public function test_it_can_test_and_switch_to_empty_sqlite_database_and_sync_setup_admin(): void
    {
        $it = User::factory()->setupAdmin()->create([
            'nik' => 'IT001',
            'name' => 'Admin IT Utama',
            'password' => Hash::make('SecretIT#2026'),
        ]);

        // Test connection against a new SQLite target succeeds without creating the file early.
        $this->actingAs($it)->postJson('/api/v1/admin/settings/database/test', [
            'driver' => 'sqlite',
            'database' => $this->targetSqlitePath,
        ])->assertOk()->assertJsonPath('data.ok', true);

        // Wrong IT confirmation password is rejected before changing connection.
        $this->actingAs($it)->putJson('/api/v1/admin/settings/database/connection', [
            'driver' => 'sqlite',
            'database' => $this->targetSqlitePath,
            'current_password' => 'WrongPassword!',
        ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']);

        $this->assertFileDoesNotExist($this->targetSqlitePath);

        // Valid IT confirmation password switches to new empty SQLite DB, migrates tables,
        // copies the protected setup admin, logs audit entry, and keeps session valid.
        $response = $this->actingAs($it)->putJson('/api/v1/admin/settings/database/connection', [
            'driver' => 'sqlite',
            'database' => $this->targetSqlitePath,
            'current_password' => 'SecretIT#2026',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.summary.source', 'runtime')
            ->assertJsonPath('data.summary.driver', 'sqlite')
            ->assertJsonPath('data.summary.database', $this->targetSqlitePath)
            ->assertJsonPath('data.requires_relogin', false)
            ->assertJsonPath('data.setup_admin.nik', 'IT001');

        $this->assertFileExists($this->targetSqlitePath);
        $this->assertTrue(app(InstallationConfig::class)->isInstalled());
        $this->assertSame('IT001', app(InstallationConfig::class)->setupAdminNik());

        $copiedAdmin = User::query()->where('nik', 'IT001')->first();
        $this->assertNotNull($copiedAdmin);
        $this->assertTrue($copiedAdmin->is_setup_admin);
        $this->assertTrue(Hash::check('SecretIT#2026', $copiedAdmin->password));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'database.connection_updated')->count());
    }
}
