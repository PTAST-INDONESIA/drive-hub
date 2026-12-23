<?php

namespace Tests\Feature;

use App\InstallationConfig;
use App\Models\User;
use App\SmtpConnection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SetupWizardTest extends TestCase
{
    private string $tempDir;

    private string $installationPath;

    private string $sqlitePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = storage_path('framework/testing/setup-wizard-'.bin2hex(random_bytes(6)));
        $this->installationPath = $this->tempDir.DIRECTORY_SEPARATOR.'installation.json';
        $this->sqlitePath = $this->tempDir.DIRECTORY_SEPARATOR.'drivehub.sqlite';

        config([
            'drivehub.installation_path' => $this->installationPath,
            'drivehub.default_sqlite_path' => $this->sqlitePath,
            'drivehub.allow_runtime_database_override' => true,
            'drivehub.enforce_setup_gate' => true,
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

    public function test_uninstalled_application_gates_web_and_api_while_allowing_setup_and_healthcheck(): void
    {
        $this->get('/login')->assertRedirect('/setup');
        $this->get('/')->assertRedirect('/setup');

        $this->getJson('/api/v1/status')
            ->assertStatus(503)
            ->assertJsonPath('setup_required', true);

        $this->get('/up')->assertOk();
        $this->get('/api/v1/auth/csrf-cookie')->assertNoContent();
        $this->get('/setup')->assertOk()->assertSee('Setup Awal AST DriveHub');

        $this->getJson('/api/v1/setup/status')
            ->assertOk()
            ->assertJsonPath('data.installed', false)
            ->assertJsonPath('data.database_configured', false)
            ->assertJsonPath('data.database_ready', false)
            ->assertJsonPath('data.requirements.ready', true)
            ->assertJsonPath('data.requirements.drivers.sqlite.available', true);
    }

    public function test_complete_sqlite_setup_flow_with_smtp_and_permanent_lock(): void
    {
        $this->postJson('/api/v1/setup/database/test', [
            'driver' => 'sqlite',
            'database' => $this->sqlitePath,
        ])->assertOk()->assertJsonPath('data.ok', true);

        $this->postJson('/api/v1/setup/database/configure', [
            'driver' => 'sqlite',
            'database' => $this->sqlitePath,
        ])->assertOk()
            ->assertJsonPath('data.database_ready', true)
            ->assertJsonPath('data.database.driver', 'sqlite');

        $this->assertFileExists($this->sqlitePath);
        $this->assertGreaterThan(0, DB::table('role_permissions')->where('role', 'ga')->count());
        $this->assertSame(2, DB::table('report_schedules')->count());
        $this->assertSame(0, DB::table('users')->count());

        $this->app->instance(SmtpConnection::class, new class extends SmtpConnection
        {
            public function check(string $host, int $port, string $encryption, ?string $username, #[\SensitiveParameter] ?string $password): ?string
            {
                return null;
            }
        });

        $smtpPayload = [
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'starttls',
            'username' => 'mailer@example.com',
            'password' => 'SmtpSecret#2026',
            'from_address' => 'noreply@example.com',
            'from_name' => 'AST DriveHub',
        ];

        $this->postJson('/api/v1/setup/smtp/test', $smtpPayload)->assertOk();
        $this->postJson('/api/v1/setup/smtp', $smtpPayload)
            ->assertOk()
            ->assertJsonPath('data.smtp.host', 'smtp.example.com')
            ->assertJsonPath('data.smtp.has_password', true);

        $storedSmtp = DB::table('smtp_settings')->where('id', 1)->first();
        $this->assertNotNull($storedSmtp);
        $this->assertNotSame('SmtpSecret#2026', $storedSmtp->encrypted_password);

        $complete = $this->postJson('/api/v1/setup/complete', [
            'nik' => 'IT001',
            'name' => 'Budi Admin IT',
            'password' => 'SecurePass#2026',
            'password_confirmation' => 'SecurePass#2026',
            'auto_login' => true,
        ]);

        $complete->assertCreated()
            ->assertJsonPath('data.admin.nik', 'IT001')
            ->assertJsonPath('data.admin.name', 'Budi Admin IT')
            ->assertJsonPath('data.admin.role', 'it')
            ->assertJsonPath('data.auto_logged_in', true);

        $this->assertStringEndsWith('/admin/it', (string) $complete->json('data.redirect_url'));
        $this->assertTrue(Auth::guard('web')->check());

        $admin = User::query()->where('nik', 'IT001')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->is_setup_admin);
        $this->assertSame('IT001', app(InstallationConfig::class)->setupAdminNik());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'auth.initial_admin_created')->count());

        // Setup routes must now be permanently locked.
        $this->get('/setup')->assertRedirect('/login');
        $this->getJson('/api/v1/setup/status')->assertNotFound();
        $this->postJson('/api/v1/setup/database/test', ['driver' => 'sqlite'])->assertNotFound();
        $this->postJson('/api/v1/setup/complete', [])->assertNotFound();

        // Normal application routes are now unlocked.
        $this->getJson('/api/v1/status')->assertOk();
        $this->get('/admin/it')->assertOk();
    }

    public function test_setup_wizard_supports_skipping_smtp_and_validates_step_order(): void
    {
        $this->postJson('/api/v1/setup/complete', [
            'nik' => 'IT001',
            'name' => 'Admin IT',
            'password' => 'SecurePass#2026',
            'password_confirmation' => 'SecurePass#2026',
        ])->assertStatus(409);

        $this->postJson('/api/v1/setup/database/test', [
            'driver' => 'mysql',
        ])->assertUnprocessable()->assertJsonValidationErrors(['driver']);

        $this->postJson('/api/v1/setup/database/configure', [
            'driver' => 'sqlite',
            'database' => $this->sqlitePath,
        ])->assertOk();

        // Weak password rejected before locking setup.
        $this->postJson('/api/v1/setup/complete', [
            'nik' => 'IT001',
            'name' => 'Admin IT',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        // Complete without configuring SMTP (skip SMTP) and without auto_login.
        $response = $this->postJson('/api/v1/setup/complete', [
            'nik' => 'IT001',
            'name' => 'Admin IT',
            'password' => 'SecurePass#2026',
            'password_confirmation' => 'SecurePass#2026',
            'auto_login' => false,
        ]);

        $response->assertCreated()->assertJsonPath('data.auto_logged_in', false);
        $this->assertStringEndsWith('/login', (string) $response->json('data.redirect_url'));
        $this->assertFalse(Auth::guard('web')->check());
        $this->assertNull(DB::table('smtp_settings')->where('id', 1)->value('host'));
        $this->assertSame(1, DB::table('users')->count());
        $this->assertTrue(app(InstallationConfig::class)->isInstalled());
    }

    public function test_installed_setup_wizard_can_only_be_reopened_by_it_via_button_and_relocks_after_finish(): void
    {
        // Complete initial setup first.
        $this->postJson('/api/v1/setup/database/configure', [
            'driver' => 'sqlite',
            'database' => $this->sqlitePath,
        ])->assertOk();

        $this->postJson('/api/v1/setup/complete', [
            'nik' => 'IT001',
            'name' => 'Admin IT Awal',
            'password' => 'SecurePass#2026',
            'password_confirmation' => 'SecurePass#2026',
            'auto_login' => true,
        ])->assertCreated();

        $it = User::query()->where('nik', 'IT001')->firstOrFail();
        $ga = User::factory()->ga()->create(['nik' => 'GA001', 'name' => 'Admin GA']);

        // Direct access to /setup is STILL blocked even for logged-in IT until button is clicked.
        $this->actingAs($it)->get('/setup')->assertRedirect('/login');
        $this->actingAs($it)->getJson('/api/v1/setup/status')->assertNotFound();

        // GA cannot call open-wizard.
        $this->flushSession();
        $this->actingAs($ga)->postJson('/api/v1/admin/settings/database/open-wizard')->assertForbidden();
        $this->actingAs($ga)->get('/setup')->assertRedirect('/login');
        $this->flushSession();

        // IT clicks "Setup Wizard" button -> unlocks /setup ONLY for this IT session.
        $open = $this->actingAs($it)->postJson('/api/v1/admin/settings/database/open-wizard');
        $open->assertOk();
        $this->assertStringEndsWith('/setup', (string) $open->json('data.url'));

        $this->get('/setup')->assertOk()->assertSee('Setup Wizard');
        $this->getJson('/api/v1/setup/status')
            ->assertOk()
            ->assertJsonPath('data.reopen_mode', true)
            ->assertJsonPath('data.admin.nik', 'IT001')
            ->assertJsonPath('data.admin.name', 'Admin IT Awal');

        // Completing in reopen mode allows updating name without re-entering password and re-locks /setup.
        $this->postJson('/api/v1/setup/complete', [
            'nik' => 'IT001',
            'name' => 'Admin IT Diperbarui',
            'password' => '',
            'password_confirmation' => '',
        ])->assertOk()
            ->assertJsonPath('data.reopen_mode', true)
            ->assertJsonPath('data.admin.name', 'Admin IT Diperbarui');

        $this->assertSame('Admin IT Diperbarui', $it->fresh()->name);
        $this->assertTrue(app(InstallationConfig::class)->isInstalled());

        // Immediately locked again after finishing.
        $this->get('/setup')->assertRedirect('/login');
        $this->getJson('/api/v1/setup/status')->assertNotFound();

        // Reopen again and test explicit close button re-locks immediately.
        $this->actingAs($it->fresh())->postJson('/api/v1/admin/settings/database/open-wizard')->assertOk();
        $this->get('/setup')->assertOk();
        $this->postJson('/api/v1/setup/close')->assertOk();
        $this->get('/setup')->assertRedirect('/login');
    }
}
