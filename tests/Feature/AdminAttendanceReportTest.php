<?php

namespace Tests\Feature;

use App\Models\AttendanceRevision;
use App\Models\Driver;
use App\Models\User;
use App\Models\WorkSession;
use Carbon\CarbonImmutable;
use Database\Seeders\ScenarioSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use ZipArchive;

class AdminAttendanceReportTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->travelTo('2026-12-01 00:15:00 Asia/Jakarta');
        $this->withoutVite();
    }

    public function test_report_access_requires_its_own_permission_and_active_admin(): void
    {
        $url = '/api/v1/admin/reports/attendance/daily';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->driver()->create())->getJson($url)->assertForbidden();
        $this->flushSession();
        $ga = User::factory()->ga()->create();
        $this->actingAs($ga);
        DB::table('role_permissions')->insert(['role' => 'ga', 'ability' => 'attendance.view']);
        $this->getJson($url)->assertForbidden();
        $this->get('/admin/ga/reports')->assertNotFound();
        DB::table('role_permissions')->where('role', 'ga')->update(['ability' => 'reports.view']);
        $this->get('/admin/ga/reports')->assertOk()
            ->assertSee('Rekap harian')->assertDontSee('id="report-monthly"', false)
            ->assertSee('/admin/ga/reports/attendance/__id__', false);
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.date_from', '2026-12-01')->assertJsonPath('meta.date_to', '2026-12-01')
            ->assertJsonPath('meta.duration_minutes', null)->assertJsonCount(0, 'data');
        $ga->forceFill(['is_active' => false])->save();
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_daily_report_shows_recognized_times_across_midnight_and_excludes_open_hours(): void
    {
        $driver = Driver::factory()->for(User::factory()->driver()->create(['nik' => 'DRV-REP01']))->create();
        WorkSession::factory()->for($driver)->create([
            'service_date' => '2026-11-30',
            'recognized_start_at' => '2026-11-30T08:30:00Z', 'recognized_end_at' => '2026-11-30T18:00:00Z',
            'recognized_duration_minutes' => 570,
        ]);
        WorkSession::factory()->for($driver)->create([
            'service_date' => '2026-11-29',
        ]);
        WorkSession::factory()->create(['service_date' => '2026-11-30']);

        $this->actingAs(User::factory()->it()->create())
            ->getJson('/api/v1/admin/reports/attendance/daily?date_from=2026-11-28&date_to=2026-11-30&q=DRV-REP01')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPaths([
                'data.0.service_date' => '2026-11-30',
                'data.0.start_at' => '2026-11-30T08:30:00.000000Z',
                'data.0.end_at' => '2026-11-30T18:00:00.000000Z',
                'data.0.duration_minutes' => 570,
                'data.1.duration_minutes' => null,
                'data.1.status' => 'open',
                'meta.duration_minutes' => 570,
                'meta.work_days' => 1,
                'meta.open_days' => 1,
            ])->assertJsonMissingPaths(['data.0.latitude', 'data.0.calculated_start_at']);
    }

    public function test_monthly_report_groups_matching_driver_hours_and_retains_totals_across_pages(): void
    {
        $driver = Driver::factory()->create();
        foreach (['11' => 720, '22' => 825] as $day => $minutes) {
            $this->completedSession($driver, '2026-11-'.$day, $minutes);
        }
        $this->completedSession($driver, '2026-12-01', 400);
        WorkSession::factory()->for($driver)->create(['service_date' => '2026-11-23']);
        Driver::factory()->count(10)->create()->each(fn (Driver $driver) => $this->completedSession($driver, '2026-11-30', 60));
        $this->actingAs(User::factory()->it()->create());
        $this->getJson('/api/v1/admin/reports/attendance/monthly')->assertOk()
            ->assertJsonPath('meta.date_from', '2026-12-01')->assertJsonPath('meta.date_to', '2026-12-31');
        $url = '/api/v1/admin/reports/attendance/monthly?month=2026-11&sort=duration_minutes&direction=desc';
        $this->getJson($url)->assertOk()->assertJsonCount(10, 'data')
            ->assertJsonPaths([
                'data.0.driver.id' => (string) $driver->id,
                'data.0.work_days' => 2,
                'data.0.duration_minutes' => 1545,
                'meta.duration_minutes' => 2145,
                'meta.total' => 11,
                'meta.date_from' => '2026-11-01',
                'meta.date_to' => '2026-11-30',
            ]);
        $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.duration_minutes', 2145);
        $this->getJson($url.'&driver_id='.$driver->id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.duration_minutes', 1545);
    }

    public function test_report_rejects_invalid_dates_and_unlisted_sort_columns(): void
    {
        $this->actingAs(User::factory()->it()->create());
        $this->getJson('/api/v1/admin/reports/attendance/daily?date_from=2026-12-02&date_to=2026-12-01&sort=salary')
            ->assertUnprocessable()->assertJsonValidationErrors(['date_to', 'sort']);
        $this->getJson('/api/v1/admin/reports/attendance/monthly?month=2026-13')
            ->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->getJson('/api/v1/admin/reports/attendance/monthly?date_from=2026-12-03&date_to=2026-12-01')
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
        $this->getJson('/api/v1/admin/reports/attendance/weekly')->assertNotFound();
    }

    public function test_monthly_detail_and_list_share_the_same_cross_month_range(): void
    {
        $driver = Driver::factory()->create();
        foreach (['2026-11-28' => 100, '2026-11-29' => 480, '2026-12-02' => 420, '2026-12-03' => 200] as $date => $minutes) {
            $this->completedSession($driver, $date, $minutes);
        }
        $corrected = $this->completedSession($driver, '2026-11-29', 30, '12:00:00');
        AttendanceRevision::factory()->for($corrected)->create();
        $open = WorkSession::factory()->for($driver)->create(['service_date' => '2026-12-01']);
        $otherDriver = Driver::factory()->create();
        $otherSession = $this->completedSession($otherDriver, '2026-12-01', 360);
        $ga = User::factory()->ga()->create();
        $this->actingAs($ga);
        $range = 'date_from=2026-11-29&date_to=2026-12-02';
        $detailUrl = '/admin/ga/reports/monthly/'.$driver->id.'?'.$range;
        $monthlyApi = '/api/v1/admin/reports/attendance/monthly';
        $driverApi = $monthlyApi.'/drivers/'.$driver->id;

        $this->get($detailUrl)->assertForbidden();
        $this->getJson($driverApi.'?'.$range)->assertForbidden();
        DB::table('role_permissions')->insert(['role' => 'ga', 'ability' => 'reports.monthly.view']);

        $this->get('/admin/ga/reports-monthly')->assertOk()->assertSee('Rekap per Driver')
            ->assertDontSee('id="report-daily"', false)->assertDontSee('Unduh Excel');
        $this->get($detailUrl)->assertOk()
            ->assertSee('Detail rekap bulanan')->assertSee('Rincian per hari')
            ->assertSee('Total per bulan')->assertDontSee('id="admin-attendance-detail"', false)
            ->assertSee($driver->user->nik);
        $this->getJson($monthlyApi.'?'.$range.'&sort=duration_minutes&direction=desc')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPaths([
                'data.0.driver.id' => (string) $driver->id,
                'data.0.duration_minutes' => 930,
                'data.0.work_days' => 2,
                'data.0.open_days' => 1,
                'meta.duration_minutes' => 1290,
            ]);
        $this->getJson($driverApi.'?'.$range.'&sort=service_date&direction=desc')
            ->assertOk()->assertJsonCount(4, 'data')->assertJsonPaths([
                'data.0.service_date' => '2026-12-02',
                'data.1.status' => 'open',
                'data.2.service_date' => '2026-11-29',
                'data.2.corrected' => true,
                'meta.duration_minutes' => 930,
                'meta.work_days' => 2,
                'meta.completed_sessions' => 3,
                'meta.open_days' => 1,
                'meta.months.0.month' => '2026-11',
                'meta.months.0.work_days' => 1,
                'meta.months.0.duration_minutes' => 510,
                'meta.months.1.month' => '2026-12',
                'meta.months.1.duration_minutes' => 420,
                'meta.months.1.open_days' => 1,
            ]);
        $this->getJson($driverApi.'?'.$range.'&driver_id='.$otherDriver->id)->assertUnprocessable()
            ->assertJsonValidationErrors('driver_id');
        $this->getJson('/api/v1/admin/reports/attendance/daily?'.$range)->assertForbidden();
        $this->getJson('/api/v1/admin/reports/attendance/detail/'.$open->id)->assertForbidden();
        $this->get('/admin/ga/reports/monthly/'.$driver->id.'/sessions/'.$open->id)
            ->assertOk()->assertSee('Rincian sesi kerja')->assertSee('Kembali ke Rekap Driver')
            ->assertDontSee('id="admin-attendance-detail"', false);
        $this->getJson($driverApi.'/sessions/'.$open->id)->assertOk()->assertJsonPath('data.status', 'open');
        $this->getJson($driverApi.'/sessions/'.$otherSession->id)->assertNotFound();
        $this->get('/admin/ga/reports/monthly/'.$driver->id.'/sessions/'.$otherSession->id)->assertNotFound();
    }

    private function completedSession(Driver $driver, string $date, int $minutes, string $time = '01:00:00'): WorkSession
    {
        $start = CarbonImmutable::parse("$date $time", 'UTC');

        return WorkSession::factory()->for($driver)->create([
            'service_date' => $date,
            'recognized_start_at' => $start,
            'recognized_end_at' => $start->addMinutes($minutes),
            'recognized_duration_minutes' => $minutes,
        ]);
    }

    public function test_report_only_ga_can_open_daily_detail_with_recorded_and_recognized_times(): void
    {
        $this->seed(ScenarioSeeder::class);
        DB::table('role_permissions')->where('ability', 'attendance.view')->delete();
        $this->actingAs(User::query()->where('nik', 'GA001')->sole());
        $driver = User::query()->where('nik', 'DRV001')->sole()->driver;
        $session = WorkSession::query()->where('driver_id', $driver->id)->sole();
        DB::table('return_assignments')
            ->where('work_session_id', $session->id)
            ->update([
                'latitude' => -6.9712345,
                'longitude' => 110.3312345,
                'accuracy_meters' => 13.5,
                'location_captured_at' => '2026-11-29 09:59:58.000000',
            ]);

        $this->get('/admin/ga/reports/attendance/'.$session->id)->assertOk()
            ->assertSee('Detail laporan harian')->assertSee('Kembali ke Laporan')
            ->assertSee('id="admin-attendance-report-detail"', false)
            ->assertDontSee('id="admin-attendance-detail"', false);
        $this->get('/admin/ga/attendance/'.$session->id)->assertForbidden();
        $this->getJson('/api/v1/admin/reports/attendance/detail/'.$session->id)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPaths([
                'data.id' => (string) $session->id,
                'data.driver.nik' => 'DRV001',
                'data.recorded.start_at' => '2026-11-29T00:12:00.000000Z',
                'data.start_at' => '2026-11-29T00:12:00.000000Z',
                'data.duration_minutes' => 615,
                'data.events.clock_in.location' => 'AST 1',
                'data.events.clock_out.location' => 'AST 2',
                'data.events.clock_out.actor.role' => 'security',
                'data.assignments.0.recipient' => 'Security',
            ])->assertJsonMissingPaths([
                'data.events.clock_in.evidence',
                'data.events.clock_out.evidence',
                'data.assignments.0.evidence',
                'data.correction_actions',
            ]);
        DB::table('role_permissions')->insert(['role' => 'ga', 'ability' => 'attendance.view']);
        $this->getJson('/api/v1/admin/reports/attendance/detail/'.$session->id)->assertOk()
            ->assertJsonPath('data.events.clock_in.evidence.accuracy_meters', 8)
            ->assertJsonPath('data.assignments.0.evidence.latitude', -6.9712345)
            ->assertJsonPath('data.assignments.0.evidence.longitude', 110.3312345)
            ->assertJsonPath('data.assignments.0.evidence.accuracy_meters', 13.5)
            ->assertJsonPath('data.events.clock_out.evidence.accuracy_meters', null)
            ->assertJsonMissingPath('data.correction_actions');
        $this->getJson('/api/v1/admin/reports/attendance/detail/999999')->assertNotFound();
        $this->get('/admin/ga/reports/attendance/999999')->assertNotFound();
        DB::table('role_permissions')->where('ability', 'reports.view')->delete();
        $this->getJson('/api/v1/admin/reports/attendance/detail/'.$session->id)->assertForbidden();
        $this->get('/admin/ga/reports/attendance/'.$session->id)->assertForbidden();
    }

    public function test_daily_report_includes_open_sessions_and_distinguishes_mess_and_admin_closure(): void
    {
        $this->seed(ScenarioSeeder::class);
        $this->actingAs(User::where('nik', 'IT001')->sole());
        $url = '/api/v1/admin/reports/attendance';
        $daily = $this->getJson($url.'/daily?date_from=2026-11-01&date_to=2026-12-01&per_page=25')->assertOk();
        $rows = collect($daily->json('data'))->keyBy('driver.nik');

        $this->assertSame('open', $rows['DRV004']['status']);
        $this->assertNull($rows['DRV004']['end_at']);
        $this->assertNull($rows['DRV004']['clock_out_by']);
        $this->assertSame('Mr Tan', $rows['DRV005']['clock_out_by']);
        $this->assertSame('user', $rows['DRV005']['clock_out_role']);

        $this->getJson($url.'/detail/'.$rows['DRV005']['id'])->assertOk()
            ->assertJsonPath('data.events.clock_out.source', 'gps')
            ->assertJsonPath('data.assignments.0.recipient', 'Mr Khoo')
            ->assertJsonPath('data.assignments.1.recipient', 'Mr Tan');
        $this->getJson($url.'/detail/'.$rows['DRV006']['id'])->assertOk()
            ->assertJsonPath('data.events.clock_out', null)
            ->assertJsonPath('data.recorded.end_at', null)
            ->assertJsonPath('data.end_at', '2026-11-28T11:10:00.000000Z')
            ->assertJsonPath('data.revisions.0.before.end_at', null)
            ->assertJsonPath('data.revisions.0.after.end_at', '2026-11-28T11:10:00.000000Z');
    }

    public function test_excel_export_requires_the_export_permission_and_matches_the_filtered_report(): void
    {
        $this->seed(ScenarioSeeder::class);
        $this->actingAs(User::query()->where('nik', 'GA001')->sole());
        DB::table('role_permissions')->whereIn('ability', ['reports.export', 'reports.monthly.export', 'attendance.view'])->delete();
        $filter = 'date_from=2026-11-01&date_to=2026-12-01&q=DRV010';
        $dailyUrl = '/api/v1/admin/reports/attendance/daily/export?'.$filter;
        $monthlyUrl = '/api/v1/admin/reports/attendance/monthly/export?'.$filter;
        $driver = User::where('nik', 'DRV010')->sole()->driver;
        $driverUrl = '/api/v1/admin/reports/attendance/monthly/drivers/'.$driver->id.'/export?'.$filter;

        $this->get('/admin/ga/reports')->assertOk()->assertDontSee('Unduh Excel');
        $this->getJson($monthlyUrl)->assertForbidden();
        $this->getJson($dailyUrl)->assertForbidden();
        $this->getJson($driverUrl)->assertForbidden();
        DB::table('role_permissions')->insert(['role' => 'ga', 'ability' => 'reports.export']);
        DB::table('users')->where('nik', 'DRV010')->update(['name' => '=1+1']);
        $this->get('/admin/ga/reports')->assertOk()->assertSee('Unduh Excel');
        $this->get('/admin/ga/reports-monthly')->assertOk()->assertDontSee('Unduh Excel');
        $this->getJson($monthlyUrl)->assertForbidden();

        $daily = $this->get($dailyUrl)->assertOk()->assertDownload('AST-DriveHub-harian-2026-11-01-2026-12-01.xlsx');
        $dailyParts = $this->excelParts($daily, 'xl/worksheets/sheet1.xml', 'xl/styles.xml');
        $sheet = $dailyParts[0];
        $expectedHeaders = ['Tanggal kerja', 'NIK', 'Nama driver', 'Jam masuk (WIB)', 'Lokasi masuk',
            'Jam pulang (WIB)', 'Lokasi pulang', 'Durasi kerja', 'Status', 'Ditutup oleh', 'Kendaraan'];
        $this->assertSame($expectedHeaders, $this->excelHeaders($sheet));
        $this->assertStringContainsString('DRV010', $sheet);
        $this->assertStringNotContainsString('DRV005', $sheet);
        $this->assertStringContainsString('t="inlineStr"><is><t xml:space="preserve">=1+1</t>', $sheet);
        $this->assertStringContainsString('2026-11-27 15:00:00', $sheet);
        $this->assertStringContainsString('2026-11-28 00:30:00', $sheet);
        $this->assertStringContainsString('formatCode="[h]:mm"', $dailyParts[1]);

        DB::table('role_permissions')->insert([
            ['role' => 'ga', 'ability' => 'reports.monthly.export'],
            ['role' => 'ga', 'ability' => 'attendance.view'],
        ]);
        $this->get('/admin/ga/reports/monthly/'.$driver->id)->assertOk()->assertSee('Unduh Excel');
        $this->getJson($driverUrl.'&driver_id='.$driver->id)->assertUnprocessable()->assertJsonValidationErrors('driver_id');
        foreach ([$monthlyUrl, $driverUrl.'&sort=start_at&direction=desc'] as $url) {
            $monthly = $this->get($url)->assertOk()->assertDownload('AST-DriveHub-bulanan-2026-11-01-2026-12-01.xlsx');
            [$index, $detail, $workbook] = $this->excelParts($monthly, 'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/workbook.xml');
            $this->assertSame(2, substr_count($workbook, '<sheet name='));
            $this->assertStringContainsString('DRV010', $index);
            $this->assertStringContainsString('<c r="E3" s="2"><v>0.39583333333333</v></c>', $index);
            $this->assertSame($expectedHeaders, $this->excelHeaders($detail));
            $this->assertStringContainsString('<c r="H3" s="2"><v>0.39583333333333</v></c>', $detail);
            $this->assertStringContainsString('Total 2026-11', $detail);
            $this->assertStringNotContainsString('Total periode', $detail);
            $this->assertStringContainsString('<autoFilter ref="A2:K4"', $detail);
        }

        $corrected = $this->get('/api/v1/admin/reports/attendance/daily/export?'.str_replace('DRV010', 'DRV006', $filter))->assertOk();
        [$detail] = $this->excelParts($corrected, 'xl/worksheets/sheet1.xml');
        $this->assertSame($expectedHeaders, $this->excelHeaders($detail));
        $this->assertStringContainsString('Selesai (dikoreksi)', $detail);
        $this->assertStringContainsString('2026-11-28 08:05:00', $detail);
        $this->assertStringNotContainsString('2026-11-28 08:16:00', $detail);
    }

    public function test_monthly_excel_preserves_totals_over_24_hours_and_omits_unfinished_duration(): void
    {
        $driver = Driver::factory()->create();
        $secondDriver = Driver::factory()->create();
        $this->completedSession($driver, '2026-11-29', 840);
        $this->completedSession($driver, '2026-12-01', 840);
        WorkSession::factory()->for($driver)->create(['service_date' => '2026-12-02']);
        $this->completedSession($secondDriver, '2026-12-02', 60);

        $this->actingAs(User::factory()->it()->create());
        $url = '/api/v1/admin/reports/attendance/monthly?date_from=2026-11-29&date_to=2026-12-02&sort=duration_minutes&direction=desc';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.duration_minutes', 1680)->assertJsonPath('data.0.open_days', 1);
        $response = $this->get(str_replace('monthly?', 'monthly/export?', $url))->assertOk()->assertDownload();
        [$overview, $detail, $workbook] = $this->excelParts($response, 'xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/workbook.xml');

        $this->assertSame(3, substr_count($workbook, '<sheet name='));
        $this->assertStringContainsString('<c r="E3" s="2"><v>1.1666666666667</v></c>', $overview);
        $this->assertStringContainsString('Total 2026-11', $detail);
        $this->assertStringContainsString('Total 2026-12', $detail);
        $this->assertStringContainsString('Sedang bekerja', $detail);
        $this->assertStringContainsString('<c r="H6" s="2"/>', $detail);
        $this->assertStringContainsString('<c r="H8" s="2"><v>1.1666666666667</v></c>', $detail);
    }

    /** @return list<string> */
    private function excelHeaders(string $sheet): array
    {
        $xml = simplexml_load_string($sheet);

        return array_map(static fn (\SimpleXMLElement $header): string => (string) $header, $xml->xpath('//*[local-name()="row"][@r="2"]//*[local-name()="t"]'));
    }

    /** @return list<string> */
    private function excelParts(TestResponse $response, string ...$parts): array
    {
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        try {
            return array_map(function (string $part) use ($zip): string {
                $xml = $zip->getFromName($part);
                $this->assertIsString($xml);
                $this->assertNotFalse(simplexml_load_string($xml));

                return $xml;
            }, $parts);
        } finally {
            $zip->close();
            unlink($path);
        }
    }
}
