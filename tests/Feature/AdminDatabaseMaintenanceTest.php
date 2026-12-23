<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminDatabaseMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_can_seed_master_demo_data_without_it001_or_attendance_history_even_in_production(): void
    {
        $setupAdmin = User::factory()->setupAdmin()->create([
            'nik' => 'SUPERIT',
            'name' => 'Super Admin IT',
            'password' => Hash::make('SecretIT#2026'),
        ]);

        $originalEnv = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            $csrfHeaders = ['X-CSRF-TOKEN' => 'test-csrf-token'];

            $this->actingAs($setupAdmin)->withSession(['_token' => 'test-csrf-token'])->postJson('/api/v1/admin/settings/database/demo', [
                'current_password' => 'WrongPass!',
            ], $csrfHeaders)->assertUnprocessable()->assertJsonValidationErrors(['current_password']);

            $first = $this->actingAs($setupAdmin)->withSession(['_token' => 'test-csrf-token'])->postJson('/api/v1/admin/settings/database/demo', [
                'current_password' => 'SecretIT#2026',
            ], $csrfHeaders);

            $first->assertOk()
                ->assertJsonPath('data.demo_result.created.locations', 7)
                ->assertJsonPath('data.demo_result.created.vehicles', 16)
                ->assertJsonPath('data.demo_result.created.drivers', 15)
                ->assertJsonPath('data.demo_result.created.passengers', 8)
                ->assertJsonPath('data.demo_result.created.staff', 2)
                ->assertJsonPath('data.demo_result.default_password', '123');

            $this->assertFalse(DB::table('users')->where('nik', 'IT001')->exists());
            $this->assertTrue(DB::table('users')->where('nik', 'GA001')->exists());
            $this->assertTrue(DB::table('users')->where('nik', 'SEC001')->exists());
            $this->assertSame(7, DB::table('locations')->count());
            $this->assertSame(16, DB::table('vehicles')->count());
            $this->assertSame(15, DB::table('drivers')->count());
            $this->assertSame(8, DB::table('passengers')->count());
            $this->assertSame(0, DB::table('work_sessions')->count());
            $this->assertSame(0, DB::table('attendance_events')->count());
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'database.demo_seeded')->count());

            // Idempotent when executed a second time.
            $second = $this->actingAs($setupAdmin)->withSession(['_token' => 'test-csrf-token'])->postJson('/api/v1/admin/settings/database/demo', [
                'current_password' => 'SecretIT#2026',
            ], $csrfHeaders);

            $second->assertOk()
                ->assertJsonPath('data.demo_result.created.locations', 0)
                ->assertJsonPath('data.demo_result.created.vehicles', 0)
                ->assertJsonPath('data.demo_result.created.drivers', 0)
                ->assertJsonPath('data.demo_result.created.passengers', 0)
                ->assertJsonPath('data.demo_result.created.staff', 0);
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_clear_database_wipes_all_data_and_smtp_while_preserving_only_primary_setup_admin(): void
    {
        $setupAdmin = User::factory()->setupAdmin()->create([
            'nik' => 'SUPERIT',
            'name' => 'Super Admin IT',
            'password' => Hash::make('SecretIT#2026'),
        ]);
        User::factory()->it()->create(['nik' => 'IT002', 'name' => 'Second IT']);

        $this->actingAs($setupAdmin)->postJson('/api/v1/admin/settings/database/demo', [
            'current_password' => 'SecretIT#2026',
        ])->assertOk();

        // Populate SMTP settings & a work session to confirm they are also wiped.
        DB::table('smtp_settings')->where('id', 1)->update([
            'host' => 'smtp.company.local',
            'port' => 587,
            'encryption' => 'starttls',
            'username' => 'mailer@company.local',
            'encrypted_password' => Crypt::encryptString('SmtpPass#2026'),
            'from_address' => 'drivehub@company.local',
            'from_name' => 'AST Mailer',
            'revision' => 3,
        ]);

        $driverId = (int) DB::table('drivers')->value('id');
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('work_sessions')->insert([
            'driver_id' => $driverId,
            'service_date' => '2026-12-23',
            'recognized_start_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Wrong confirmation word rejected.
        $this->actingAs($setupAdmin)->postJson('/api/v1/admin/settings/database/clear', [
            'confirmation' => 'bersihkan',
            'current_password' => 'SecretIT#2026',
        ])->assertUnprocessable()->assertJsonValidationErrors(['confirmation']);

        // Wrong password rejected.
        $this->actingAs($setupAdmin)->postJson('/api/v1/admin/settings/database/clear', [
            'confirmation' => 'BERSIHKAN',
            'current_password' => 'WrongPassword!',
        ])->assertUnprocessable()->assertJsonValidationErrors(['current_password']);

        $this->assertSame(7, DB::table('locations')->count());

        // Valid double confirmation wipes everything except primary setup admin & base defaults.
        $this->actingAs($setupAdmin)->postJson('/api/v1/admin/settings/database/clear', [
            'confirmation' => 'BERSIHKAN',
            'current_password' => 'SecretIT#2026',
        ])->assertOk()
            ->assertJsonPath('data.requires_relogin', false)
            ->assertJsonPath('data.setup_admin.nik', 'SUPERIT');

        $this->assertSame(1, DB::table('users')->count());
        $remaining = User::query()->sole();
        $this->assertSame('SUPERIT', $remaining->nik);
        $this->assertSame('it', $remaining->role);
        $this->assertTrue($remaining->is_active);
        $this->assertTrue($remaining->is_setup_admin);

        foreach (['locations', 'vehicles', 'drivers', 'passengers', 'work_sessions', 'attendance_events', 'report_recipients', 'report_runs', 'report_deliveries'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "Expected table {$table} to be empty.");
        }

        // SMTP settings must be reset to empty defaults.
        $smtp = DB::table('smtp_settings')->where('id', 1)->first();
        $this->assertNotNull($smtp);
        $this->assertNull($smtp->host);
        $this->assertNull($smtp->username);
        $this->assertNull($smtp->encrypted_password);
        $this->assertNull($smtp->from_address);

        // Base GA permissions & default disabled schedules remain ready.
        $this->assertGreaterThan(0, DB::table('role_permissions')->where('role', 'ga')->count());
        $this->assertSame(2, DB::table('report_schedules')->count());

        // Only the fresh database.cleared audit record remains.
        $this->assertSame(1, DB::table('audit_logs')->count());
        $this->assertSame('database.cleared', DB::table('audit_logs')->value('action'));
    }

    public function test_clear_database_by_secondary_it_preserves_primary_setup_admin_and_logs_out_secondary_it(): void
    {
        User::factory()->setupAdmin()->create([
            'nik' => 'SUPERIT',
            'name' => 'Primary Setup IT',
            'password' => Hash::make('PrimaryPass#2026'),
        ]);
        $secondIt = User::factory()->it()->create([
            'nik' => 'IT002',
            'name' => 'Secondary IT',
            'password' => Hash::make('SecondaryPass#2026'),
        ]);

        $this->actingAs($secondIt)->postJson('/api/v1/admin/settings/database/clear', [
            'confirmation' => 'BERSIHKAN',
            'current_password' => 'SecondaryPass#2026',
        ])->assertOk()
            ->assertJsonPath('data.requires_relogin', true)
            ->assertJsonPath('data.setup_admin.nik', 'SUPERIT');

        $this->assertFalse(Auth::guard('web')->check());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame('SUPERIT', DB::table('users')->value('nik'));
    }

    public function test_non_it_users_cannot_seed_demo_or_clear_database(): void
    {
        $ga = User::factory()->ga()->create(['nik' => 'GA001', 'password' => Hash::make('Secret123!')]);

        $this->actingAs($ga)->postJson('/api/v1/admin/settings/database/demo', ['current_password' => 'Secret123!'])->assertForbidden();
        $this->actingAs($ga)->postJson('/api/v1/admin/settings/database/clear', ['confirmation' => 'BERSIHKAN', 'current_password' => 'Secret123!'])->assertForbidden();
    }
}
