<?php

namespace Tests\Feature;

use App\AuditRecorder;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\Location;
use App\Models\Passenger;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkSession;
use App\ReportEmailSender;
use App\ScheduledAttendanceReport;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminAuditLogTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_filters_combine_wib_date_category_and_actor_search(): void
    {
        $actor = User::factory()->driver()->create(['name' => 'Budi', 'nik' => 'DRV100']);
        $entry = AuditLog::create([
            'actor_user_id' => $actor->id, 'actor_role' => 'driver',
            'action' => 'attendance.return_reassigned', 'occurred_at' => '2026-12-06T17:00:00Z',
        ]);
        foreach ([
            ['attendance.return_reassigned', '2026-12-06T16:59:59.999999Z'],
            ['attendance.return_reassigned', '2026-12-07T17:00:00Z'],
            ['auth.login', '2026-12-07T10:00:00Z'],
        ] as [$action, $occurredAt]) {
            AuditLog::create(['actor_user_id' => $actor->id, 'action' => $action, 'occurred_at' => $occurredAt]);
        }
        AuditLog::create(['action' => 'attendance.return_reassigned', 'occurred_at' => '2026-12-07T04:00:00Z']);

        $this->actingAs(User::factory()->it()->create())
            ->getJson('/api/v1/admin/audit?date_from=2026-12-07&date_to=2026-12-07&category=clock-out&q=DRV100')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $entry->id)
            ->assertJsonPath('data.0.actor_name', 'Budi')
            ->assertJsonPath('data.0.action', 'Mengganti pihak Clock Out')
            ->assertJsonPath('data.0.group_key', 'attendance')
            ->assertJsonPath('meta.unfiltered_total', 5)
            ->assertJsonMissingPath('data.0.changes');
        $this->getJson('/api/v1/admin/audit?q=Mengganti%20pihak')->assertJsonPath('meta.total', 4);
        $this->getJson('/api/v1/admin/audit?q=%25')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/admin/audit?date_from=2026-12-08&date_to=2026-12-07')->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_detail_returns_changed_fields_ip_and_device_without_disclosing_secrets(): void
    {
        $entry = AuditLog::create([
            'action' => 'attendance.return_reassigned',
            'subject_type' => WorkSession::class,
            'subject_id' => 9,
            'before_values' => ['recipient_name' => 'Security', 'plate_number' => 'H 123', 'password' => 'secret-old'],
            'after_values' => ['recipient_name' => 'User MESS', 'plate_number' => 'H 123', 'password' => 'secret-new'],
            'ip_address' => '192.0.2.1',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36',
            'occurred_at' => now(),
        ]);

        $this->actingAs(User::factory()->it()->create())
            ->getJson('/api/v1/admin/audit/'.$entry->id)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.actor_name', 'Sistem')
            ->assertJsonPath('data.target', 'Sesi kerja #9')
            ->assertJsonPath('data.summary', 'Security → User MESS · H 123')
            ->assertJsonPath('data.ip_address', '192.0.2.1')
            ->assertJsonPath('data.device', 'Chrome · Windows')
            ->assertJsonPath('data.changes', [[
                'field' => 'recipient_name', 'label' => 'Pihak Clock Out', 'before' => 'Security', 'after' => 'User MESS',
            ]])
            ->assertDontSee('secret-new')->assertDontSee('secret-old');
    }

    public function test_group_actor_role_action_and_ip_filters_work_together(): void
    {
        $driver = User::factory()->driver()->create(['name' => 'Anang', 'nik' => 'DRV001']);
        $it = User::factory()->it()->create(['name' => 'Admin IT', 'nik' => 'IT001']);

        $login = AuditLog::create([
            'actor_user_id' => $driver->id,
            'actor_role' => 'driver',
            'action' => 'auth.login',
            'after_values' => ['portal' => 'Portal Driver'],
            'ip_address' => '198.51.100.7',
            'user_agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8; wv) AppleWebKit/537.36 Chrome/130.0.0.0 Mobile Safari/537.36',
            'occurred_at' => '2026-12-08T01:00:00Z',
        ]);
        AuditLog::create([
            'actor_user_id' => null,
            'actor_role' => 'guest',
            'action' => 'auth.login_failed',
            'after_values' => ['attempted_nik' => 'UNKNOWN9', 'failure_reason' => 'NIK tidak terdaftar'],
            'ip_address' => '198.51.100.8',
            'occurred_at' => '2026-12-08T02:00:00Z',
        ]);
        AuditLog::create([
            'actor_user_id' => $it->id,
            'actor_role' => 'it',
            'action' => 'master.vehicles.created',
            'after_values' => ['plate_number' => 'H 1699 PQ', 'model' => 'Innova'],
            'ip_address' => '198.51.100.9',
            'occurred_at' => '2026-12-08T03:00:00Z',
        ]);
        AuditLog::create([
            'actor_user_id' => null,
            'actor_role' => null,
            'action' => 'report_schedule.dispatched',
            'occurred_at' => '2026-12-08T04:00:00Z',
        ]);

        $this->actingAs($it)
            ->getJson('/api/v1/admin/audit?group=access')
            ->assertOk()
            ->assertJsonPath('meta.unfiltered_total', 2)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.actor_name', 'Tamu (UNKNOWN9)')
            ->assertJsonPath('data.0.summary', 'NIK UNKNOWN9 · NIK tidak terdaftar');

        $this->getJson('/api/v1/admin/audit?group=access&actor_role=driver&q=198.51.100.7')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $login->id)
            ->assertJsonPath('data.0.device', 'Android WebView · Android')
            ->assertJsonPath('data.0.summary', 'Portal Driver');

        $this->getJson('/api/v1/admin/audit?group=master&action=master.vehicles.created')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.summary', 'H 1699 PQ · Innova');

        $this->getJson('/api/v1/admin/audit?actor_role=system')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action_key', 'report_schedule.dispatched');

        $this->assertSame(
            'Safari · iOS',
            AuditRecorder::summarizeUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Safari/604.1'),
        );
    }

    public function test_ga_requires_the_audit_permission_for_the_page_and_both_endpoints(): void
    {
        $entry = AuditLog::create(['action' => 'auth.login', 'occurred_at' => now()]);
        $index = '/api/v1/admin/audit';
        $detail = $index.'/'.$entry->id;
        $this->getJson($index)->assertUnauthorized();
        $this->actingAs(User::factory()->ga()->create());
        foreach (['audit', 'audit-access', 'audit-attendance', 'audit-master', 'audit-reports', 'audit-emails'] as $section) {
            $this->get('/admin/ga/'.$section)->assertNotFound();
        }
        $this->getJson($index)->assertForbidden();
        $this->getJson($detail)->assertForbidden();
        $this->getJson($index.'/99999')->assertForbidden();

        DB::table('role_permissions')->insert(['role' => 'ga', 'ability' => 'audit.view', 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutVite()->get('/admin/ga/audit')
            ->assertOk()
            ->assertSee('id="admin-audit-log"', false)
            ->assertSee('<span class="menu-header-text">Sistem</span>', false)
            ->assertSee('Audit Log');
        foreach (['audit-access', 'audit-attendance', 'audit-master', 'audit-reports'] as $section) {
            $this->withoutVite()->get('/admin/ga/'.$section)->assertOk()->assertSee('id="admin-audit-log"', false);
        }
        $this->withoutVite()->get('/admin/ga/audit-emails')->assertOk()->assertSee('id="admin-audit-emails"', false);
        $this->getJson($index)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($detail)->assertOk()->assertJsonPath('data.changes', []);
        $this->getJson($index.'/99999')->assertNotFound();
    }

    public function test_security_cannot_read_the_audit_log(): void
    {
        $this->actingAs(User::factory()->security()->create())
            ->getJson('/api/v1/admin/audit')->assertForbidden();
    }

    public function test_full_attendance_lifecycle_and_geofence_rejections_are_audited_without_replay_duplicates(): void
    {
        $this->travelTo('2026-12-08 08:00:00 Asia/Jakarta');
        $astLoc = Location::factory()->create(['type' => 'AST', 'name' => 'AST 1', 'latitude' => -6.2000000, 'longitude' => 107.1000000, 'radius_meters' => 100]);
        $messLoc = Location::factory()->create(['type' => 'MESS', 'name' => 'Mess Delta', 'latitude' => -6.3000000, 'longitude' => 107.2000000, 'radius_meters' => 100]);
        $vehicle = Vehicle::factory()->create(['plate_number' => 'H 1699 PQ', 'brand' => 'Toyota', 'model' => 'Innova']);
        $driver = Driver::factory()->for(User::factory()->driver()->create(['name' => 'Anang', 'nik' => 'DRV001']), 'user')->create(['default_vehicle_id' => $vehicle->id]);
        $passenger = Passenger::factory()->for(User::factory()->passenger()->create(['name' => 'Mr Harada', 'nik' => 'USR005']), 'user')->create(['default_driver_id' => $driver->id]);
        $security = User::factory()->security()->create(['name' => 'Security AST', 'nik' => 'SEC001']);

        $this->actingAs($driver->user);
        $this->postJson('/api/v1/portal/clock-in', [
            'latitude' => -6.2500000,
            'longitude' => 107.1500000,
            'accuracy_meters' => 12,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['location']);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'attendance.clock_in_rejected',
            'actor_user_id' => $driver->user_id,
            'actor_role' => 'driver',
        ]);

        $clockInPayload = [
            'latitude' => (float) $astLoc->latitude,
            'longitude' => (float) $astLoc->longitude,
            'accuracy_meters' => 8,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $sessionId = $this->postJson('/api/v1/portal/clock-in', $clockInPayload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/portal/clock-in', $clockInPayload)->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'attendance.clock_in')->count());

        $this->travelTo('2026-12-08 17:00:00 Asia/Jakarta');
        $driveInPayload = [
            'work_session_id' => $sessionId,
            'destination_type' => 'MESS',
            'passenger_id' => (string) $passenger->id,
            'vehicle_id' => (string) $vehicle->id,
            'latitude' => -6.2450000,
            'longitude' => 107.1450000,
            'accuracy_meters' => 11.5,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $assignmentId = $this->postJson('/api/v1/portal/drive-in-return', $driveInPayload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/portal/drive-in-return', $driveInPayload)->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'attendance.return_selected')->count());

        $this->flushSession();
        $this->actingAs($passenger->user);
        $this->postJson('/api/v1/portal/mess-clock-out', [
            'assignment_id' => $assignmentId,
            'latitude' => -6.2500000,
            'longitude' => 107.1500000,
            'accuracy_meters' => 10,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['location']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'attendance.clock_out_rejected',
            'actor_user_id' => $passenger->user_id,
            'actor_role' => 'user',
            'subject_id' => (int) $sessionId,
        ]);

        $messClosePayload = [
            'assignment_id' => $assignmentId,
            'latitude' => (float) $messLoc->latitude,
            'longitude' => (float) $messLoc->longitude,
            'accuracy_meters' => 9,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $this->postJson('/api/v1/portal/mess-clock-out', $messClosePayload)->assertCreated();
        $this->postJson('/api/v1/portal/mess-clock-out', $messClosePayload)->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'attendance.clock_out_user')->count());

        $this->travelTo('2026-12-09 08:00:00 Asia/Jakarta');
        $this->flushSession();
        $this->actingAs($driver->user);
        $astSessionId = $this->postJson('/api/v1/portal/clock-in', [
            'latitude' => (float) $astLoc->latitude,
            'longitude' => (float) $astLoc->longitude,
            'accuracy_meters' => 6,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertCreated()->json('data.id');

        $this->travelTo('2026-12-09 16:30:00 Asia/Jakarta');
        $astAssignmentId = $this->postJson('/api/v1/portal/drive-in-return', [
            'work_session_id' => $astSessionId,
            'destination_type' => 'AST',
            'vehicle_id' => (string) $vehicle->id,
            'latitude' => -6.2410000,
            'longitude' => 107.1410000,
            'accuracy_meters' => 9.0,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertCreated()->json('data.id');

        $this->flushSession();
        $this->actingAs($security);
        $secClosePayload = [
            'assignment_id' => $astAssignmentId,
            'location_id' => (string) $astLoc->id,
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $this->postJson('/api/v1/admin/security/clock-out', $secClosePayload)->assertCreated();
        $this->postJson('/api/v1/admin/security/clock-out', $secClosePayload)->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'attendance.clock_out_security')->count());

        $this->flushSession();
        $it = User::factory()->it()->create();
        $this->actingAs($it)
            ->getJson('/api/v1/admin/audit?group=attendance&per_page=25')
            ->assertOk()
            ->assertJsonPath('meta.total', 8)
            ->assertJsonPath('data.0.action_key', 'attendance.clock_out_security')
            ->assertJsonPath('data.0.summary', 'Anang · AST 1 · H 1699 PQ');
    }

    public function test_excel_exports_are_audited_for_daily_monthly_driver_and_email_workbook(): void
    {
        $this->travelTo('2026-12-09 10:00:00 Asia/Jakarta');
        $it = User::factory()->it()->create(['name' => 'Admin IT', 'nik' => 'IT009']);
        $driver = Driver::factory()->for(User::factory()->driver()->create(['name' => 'Anang', 'nik' => 'DRV009']), 'user')->create();

        $this->actingAs($it);

        $daily = $this->get('/api/v1/admin/reports/attendance/daily/export?date_from=2026-12-08&date_to=2026-12-08');
        $daily->assertOk();
        $daily->sendContent();

        $monthly = $this->get('/api/v1/admin/reports/attendance/monthly/export?date_from=2026-11-01&date_to=2026-11-30');
        $monthly->assertOk();
        $monthly->sendContent();

        $driverMonthly = $this->get('/api/v1/admin/reports/attendance/monthly/drivers/'.$driver->id.'/export?date_from=2026-11-01&date_to=2026-11-30');
        $driverMonthly->assertOk();
        $driverMonthly->sendContent();

        $emailWorkbook = $this->get('/admin/it/report-schedules/monthly/workbook');
        $emailWorkbook->assertOk();
        $emailWorkbook->sendContent();

        $response = $this->getJson('/api/v1/admin/audit?group=reports&action=report.exported&per_page=10')
            ->assertOk()
            ->assertJsonPath('meta.total', 4);

        $summaries = collect($response->json('data'))->pluck('summary')->all();
        $this->assertTrue(collect($summaries)->contains(fn (?string $summary): bool => str_contains((string) $summary, 'Lampiran Email Bulanan')));
        $this->assertTrue(collect($summaries)->contains(fn (?string $summary): bool => str_contains((string) $summary, 'Rekap Bulanan per Driver · Anang')));
        $this->assertTrue(collect($summaries)->contains(fn (?string $summary): bool => str_contains((string) $summary, 'Rekap Bulanan · 2026-11-01 s/d 2026-11-30')));
        $this->assertTrue(collect($summaries)->contains(fn (?string $summary): bool => str_contains((string) $summary, 'Laporan Harian · 2026-12-08')));

        $driverExportLog = AuditLog::query()
            ->where('action', 'report.exported')
            ->where('subject_id', $driver->id)
            ->firstOrFail();

        $this->getJson('/api/v1/admin/audit/'.$driverExportLog->id)
            ->assertOk()
            ->assertJsonFragment(['field' => 'driver_name', 'label' => 'Nama Driver', 'before' => null, 'after' => 'Anang'])
            ->assertJsonFragment(['field' => 'driver_nik', 'label' => 'NIK Driver', 'before' => null, 'after' => 'DRV009'])
            ->assertJsonFragment(['field' => 'report_type', 'label' => 'Jenis laporan', 'before' => null, 'after' => 'Rekap Bulanan per Driver']);
    }

    public function test_report_schedule_test_and_scheduled_dispatch_are_audited_without_duplicates(): void
    {
        Storage::fake('local');
        $this->travelTo('2026-12-09 07:30:00 Asia/Jakarta');
        $it = User::factory()->it()->create(['name' => 'Admin IT', 'nik' => 'IT010']);
        $this->actingAs($it);

        $initial = $this->getJson('/api/v1/admin/settings/report-schedules')->assertOk();
        $this->putJson('/api/v1/admin/settings/report-schedules/daily', [
            'revision' => $initial->json('data.schedules.daily.revision'),
            'send_time' => '07:00',
            'is_enabled' => true,
            'recipients' => ['ops@example.test', 'ga@example.test'],
        ])->assertOk();

        $sender = $this->mock(ReportEmailSender::class);
        $sender->shouldReceive('configured')->twice()->andReturnTrue();
        $sender->shouldReceive('send')->once()->andReturn(['message_id' => '<test-1@example.test>', 'error' => null, 'retryable' => false]);

        $requestId = Str::uuid()->toString();
        $this->postJson('/api/v1/admin/settings/report-schedules/daily/test', [
            'email' => 'ops@example.test',
            'request_id' => $requestId,
        ])->assertOk()->assertJsonPath('data.status', 'sent');

        $this->postJson('/api/v1/admin/settings/report-schedules/daily/test', [
            'email' => 'ops@example.test',
            'request_id' => $requestId,
        ])->assertOk()->assertJsonPath('data.status', 'sent');

        $this->assertSame(1, AuditLog::query()->where('action', 'report_schedule.tested')->count());

        $scheduler = app(ScheduledAttendanceReport::class);
        $scheduler->prepareDue('daily');
        $scheduler->prepareDue('daily');

        $this->assertSame(1, AuditLog::query()->where('action', 'report_schedule.dispatched')->count());

        $this->getJson('/api/v1/admin/audit?group=reports&actor_role=system')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.action_key', 'report_schedule.dispatched')
            ->assertJsonPath('data.0.actor_name', 'Sistem')
            ->assertJsonPath('data.0.summary', 'Harian · 2026-12-08 · 2 penerima');

        $this->getJson('/api/v1/admin/audit?group=reports&action=report_schedule.tested')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.summary', 'Harian · ops@example.test · Terkirim');
    }

    public function test_email_history_endpoint_supports_authorization_filters_search_and_summary_counts(): void
    {
        $it = User::factory()->it()->create(['name' => 'Admin IT', 'nik' => 'IT011']);
        $ga = User::factory()->ga()->create(['name' => 'Admin GA', 'nik' => 'GA011']);

        $dailyScheduleId = (int) DB::table('report_schedules')->insertGetId([
            'code' => 'DAILY', 'name' => 'Laporan Harian', 'frequency' => 'daily',
            'send_time' => '07:00:00', 'timezone' => 'Asia/Jakarta', 'is_enabled' => true,
            'created_at' => '2026-12-07 00:00:00.000000', 'updated_at' => '2026-12-07 00:00:00.000000',
        ]);
        $monthlyScheduleId = (int) DB::table('report_schedules')->insertGetId([
            'code' => 'MONTHLY', 'name' => 'Laporan Bulanan', 'frequency' => 'monthly',
            'send_time' => '08:00:00', 'day_of_month' => 1, 'timezone' => 'Asia/Jakarta', 'is_enabled' => true,
            'created_at' => '2026-12-07 00:00:00.000000', 'updated_at' => '2026-12-07 00:00:00.000000',
        ]);

        $scheduledRunId = (int) DB::table('report_runs')->insertGetId([
            'report_schedule_id' => $dailyScheduleId, 'generation_key' => Str::uuid()->toString(),
            'send_time_version' => 0, 'report_type' => 'daily', 'period_start' => '2026-12-07', 'period_end' => '2026-12-07',
            'timezone' => 'Asia/Jakarta', 'snapshot_at' => '2026-12-08 00:00:00.000000', 'status' => 'generated',
            'file_disk' => 'local', 'file_path' => 'attendance-reports/run-1/AST-DriveHub-harian-2026-12-07-2026-12-07.xlsx',
            'row_count' => 14, 'parameters' => json_encode(['scheduled_time' => '07:00']),
            'requested_by_user_id' => null, 'generated_at' => '2026-12-08 00:00:05.000000',
            'created_at' => '2026-12-08 00:00:05.000000', 'updated_at' => '2026-12-08 00:00:05.000000',
        ]);
        $monthlyRunId = (int) DB::table('report_runs')->insertGetId([
            'report_schedule_id' => $monthlyScheduleId, 'generation_key' => Str::uuid()->toString(),
            'send_time_version' => 0, 'report_type' => 'monthly', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'timezone' => 'Asia/Jakarta', 'snapshot_at' => '2026-12-08 01:00:00.000000', 'status' => 'generated',
            'file_disk' => 'local', 'file_path' => 'attendance-reports/run-2/AST-DriveHub-bulanan-2026-11-01-2026-11-30.xlsx',
            'row_count' => 120, 'parameters' => json_encode(['scheduled_time' => '08:00']),
            'requested_by_user_id' => null, 'generated_at' => '2026-12-08 01:00:05.000000',
            'created_at' => '2026-12-08 01:00:05.000000', 'updated_at' => '2026-12-08 01:00:05.000000',
        ]);
        $testRunId = (int) DB::table('report_runs')->insertGetId([
            'report_schedule_id' => $dailyScheduleId, 'generation_key' => Str::uuid()->toString(),
            'send_time_version' => 0, 'report_type' => 'daily', 'period_start' => '2026-12-08', 'period_end' => '2026-12-08',
            'timezone' => 'Asia/Jakarta', 'snapshot_at' => '2026-12-09 02:00:00.000000', 'status' => 'generated',
            'file_disk' => 'local', 'file_path' => 'attendance-reports/run-3/AST-DriveHub-harian-2026-12-08-2026-12-08.xlsx',
            'row_count' => 9, 'parameters' => json_encode(['scheduled_time' => null]),
            'requested_by_user_id' => $it->id, 'generated_at' => '2026-12-09 02:00:05.000000',
            'created_at' => '2026-12-09 02:00:05.000000', 'updated_at' => '2026-12-09 02:00:05.000000',
        ]);

        DB::table('report_deliveries')->insert([
            [
                'report_run_id' => $scheduledRunId, 'email' => 'ops@example.test', 'recipient_name' => 'Tim Operasional',
                'status' => 'sent', 'attempts' => 1, 'queued_at' => '2026-12-08 00:00:06.000000',
                'sent_at' => '2026-12-08 00:00:10.000000', 'failed_at' => null, 'error_message' => null,
                'created_at' => '2026-12-08 00:00:06.000000', 'updated_at' => '2026-12-08 00:00:10.000000',
            ],
            [
                'report_run_id' => $monthlyRunId, 'email' => 'finance@example.test', 'recipient_name' => 'Tim Finance',
                'status' => 'failed', 'attempts' => 3, 'queued_at' => '2026-12-08 01:00:06.000000',
                'sent_at' => null, 'failed_at' => '2026-12-08 01:05:10.000000', 'error_message' => 'SMTP timeout',
                'created_at' => '2026-12-08 01:00:06.000000', 'updated_at' => '2026-12-08 01:05:10.000000',
            ],
            [
                'report_run_id' => $testRunId, 'email' => 'qa@example.test', 'recipient_name' => null,
                'status' => 'pending', 'attempts' => 0, 'queued_at' => '2026-12-09 02:00:06.000000',
                'sent_at' => null, 'failed_at' => null, 'error_message' => null,
                'created_at' => '2026-12-09 02:00:06.000000', 'updated_at' => '2026-12-09 02:00:06.000000',
            ],
        ]);

        $url = '/api/v1/admin/audit/emails';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->security()->create())->getJson($url)->assertForbidden();
        $this->flushSession();
        $this->actingAs(User::factory()->driver()->create())->getJson($url)->assertForbidden();
        $this->flushSession();
        $this->actingAs(User::factory()->passenger()->create())->getJson($url)->assertForbidden();

        $this->flushSession();
        $this->actingAs($ga)->getJson($url)->assertForbidden();
        DB::table('role_permissions')->insert(['role' => 'ga', 'ability' => 'audit.view', 'created_at' => now(), 'updated_at' => now()]);

        $this->getJson($url)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.unfiltered_total', 3)
            ->assertJsonPath('meta.sent_count', 1)
            ->assertJsonPath('meta.failed_count', 1)
            ->assertJsonPath('meta.pending_count', 1)
            ->assertJsonPath('data.0.email', 'qa@example.test')
            ->assertJsonPath('data.0.source', 'test')
            ->assertJsonPath('data.0.triggered_by_name', 'Admin IT')
            ->assertJsonPath('data.0.triggered_by_nik', 'IT011')
            ->assertJsonPath('data.0.filename', 'AST-DriveHub-harian-2026-12-08-2026-12-08.xlsx')
            ->assertDontSee('attendance-reports/run-3');

        $this->getJson($url.'?frequency=monthly&status=failed&source=scheduled')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'finance@example.test')
            ->assertJsonPath('data.0.triggered_by_name', 'Sistem')
            ->assertJsonPath('data.0.error_message', 'SMTP timeout')
            ->assertJsonPath('meta.failed_count', 1)
            ->assertJsonPath('meta.sent_count', 0);

        $this->getJson($url.'?date_from=2026-12-08&date_to=2026-12-08')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getJson($url.'?q=IT011')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'qa@example.test');

        $this->getJson($url.'?q=%25')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->getJson($url.'?date_from=2026-12-09&date_to=2026-12-08')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_to');
    }
}
