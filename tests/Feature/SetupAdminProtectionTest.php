<?php

namespace Tests\Feature;

use App\Http\Resources\Api\V1\AdminAccountResource;
use App\InstallationConfig;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SetupAdminProtectionTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    private string $installationPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = storage_path('framework/testing/setup-admin-'.bin2hex(random_bytes(6)));
        $this->installationPath = $this->tempDir.DIRECTORY_SEPARATOR.'installation.json';

        config([
            'drivehub.installation_path' => $this->installationPath,
            'drivehub.default_sqlite_path' => $this->tempDir.DIRECTORY_SEPARATOR.'drivehub.sqlite',
            'drivehub.allow_runtime_database_override' => false,
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }
    }

    public function test_is_installed_respects_installation_file_and_legacy_database_fallback(): void
    {
        $config = app(InstallationConfig::class);

        $this->assertFalse($config->isInstalled());

        User::factory()->it()->create(['nik' => 'IT999']);
        $this->assertTrue($config->isInstalled());

        $config->saveDatabaseConfig(['driver' => 'sqlite', 'database' => ':memory:'], installed: false);
        $this->assertFalse($config->isInstalled());

        $config->markInstalled('IT001');
        $this->assertTrue($config->isInstalled());
        $this->assertSame('IT001', $config->setupAdminNik());
    }

    public function test_setup_admin_account_is_protected_from_mass_assignment_and_modification_by_other_it(): void
    {
        $massAssigned = User::create([
            'nik' => 'IT777',
            'name' => 'Regular Account',
            'password' => 'secret123',
            'is_setup_admin' => true,
        ]);
        $this->assertFalse((bool) $massAssigned->fresh()->is_setup_admin);

        $setupAdmin = User::factory()->setupAdmin()->create([
            'nik' => 'IT001',
            'name' => 'Primary IT',
        ]);
        $secondIt = User::factory()->it()->create([
            'nik' => 'IT002',
            'name' => 'Second IT',
        ]);

        $revision = AdminAccountResource::revision($setupAdmin);

        $this->actingAs($secondIt)->putJson('/api/v1/master/accounts/'.$setupAdmin->id, [
            'nik' => $setupAdmin->nik,
            'name' => $setupAdmin->name,
            'role' => 'it',
            'is_active' => false,
            'revision' => $revision,
        ])->assertUnprocessable()->assertJsonValidationErrors(['role']);

        $this->actingAs($secondIt)->putJson('/api/v1/master/accounts/'.$setupAdmin->id, [
            'nik' => $setupAdmin->nik,
            'name' => $setupAdmin->name,
            'role' => 'ga',
            'is_active' => true,
            'revision' => $revision,
        ])->assertUnprocessable()->assertJsonValidationErrors(['role']);

        $this->actingAs($secondIt)->deleteJson('/api/v1/master/accounts/'.$setupAdmin->id, [
            'revision' => $revision,
        ])->assertUnprocessable()->assertJsonValidationErrors(['role']);

        $fresh = $setupAdmin->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame('it', $fresh->role);
        $this->assertTrue($fresh->is_active);
        $this->assertTrue($fresh->is_setup_admin);
    }
}
