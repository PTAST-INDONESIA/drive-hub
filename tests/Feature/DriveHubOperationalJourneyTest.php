<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Location;
use App\Models\Passenger;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class DriveHubOperationalJourneyTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith(['AST'])]
    #[TestWith(['MESS'])]
    public function test_clock_in_to_overnight_clock_out_and_corrected_reports(string $origin): void
    {
        $this->seed(RolePermissionSeeder::class);
        $driver = Driver::factory()->create(['default_vehicle_origin' => $origin]);
        $security = User::factory()->security()->create();
        $clockIn = Location::factory()->create(['name' => $origin.' Awal', 'type' => $origin]);
        $clockOut = Location::factory()->create(['name' => 'AST 2', 'latitude' => -6.91, 'longitude' => 110.41]);
        $originalUser = $origin === 'MESS' ? Passenger::factory()->for($driver, 'defaultDriver')->create() : null;
        $this->travelTo(now('UTC')->setDate(2026, 12, 5)->setTime(16, 30));
        $this->actingAs($driver->user);

        $outside = [...$this->gps($clockIn), 'latitude' => -7.5];
        $this->postJson('/api/v1/portal/clock-in', $outside)->assertUnprocessable()
            ->assertJsonPath('data.nearest_location_name', $clockOut->name);

        $sessionId = $this->postJson('/api/v1/portal/clock-in', $this->gps($clockIn))
            ->assertCreated()->json('data.id');
        $this->travel(10)->minutes();
        $driveIn = '/api/v1/portal/drive-in-return';
        $payload = [
            'work_session_id' => $sessionId, 'destination_type' => $origin,
            'vehicle_id' => (string) $driver->default_vehicle_id,
            'passenger_id' => $originalUser ? (string) $originalUser->id : null,
            'latitude' => -7.3100000, 'longitude' => 110.5100000, 'accuracy_meters' => 14.5,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ];
        $assignment = $this->postJson($driveIn, $payload)->assertCreated()->json('data.id');

        $closer = $security;
        if ($originalUser) {
            $this->travel(5)->minutes();
            $replacement = Passenger::factory()->create();
            $assignment = $this->patchJson($driveIn, [
                ...$payload, 'expected_assignment_id' => $assignment, 'passenger_id' => (string) $replacement->id,
                'latitude' => -7.2200000, 'longitude' => 110.4800000, 'accuracy_meters' => 11.2,
                'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
                'idempotency_key' => Str::uuid()->toString(),
            ])->assertOk()->json('data.id');
            $this->flushSession();
            $this->actingAs($originalUser->user)->getJson('/api/v1/portal/mess-clock-out')
                ->assertOk()->assertJsonPath('data.assignments', []);
            $closer = $replacement->user;
        }

        $this->travel($originalUser ? 20 : 25)->minutes();
        $this->flushSession();
        $this->actingAs($closer);
        $closePath = $originalUser ? '/api/v1/portal/mess-clock-out' : '/api/v1/admin/security/clock-out';
        $closeData = ['assignment_id' => $assignment, ...($originalUser ? $this->gps($clockOut) : [
            'location_id' => (string) $clockOut->id, 'idempotency_key' => Str::uuid()->toString(),
        ])];
        $receipt = $this->postJson($closePath, $closeData)->assertCreated()
            ->assertJsonPath('data.location_name', $clockOut->name)->json();
        $this->postJson($closePath, $closeData)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseCount('attendance_events', 2);
        $this->assertDatabaseHas('attendance_events', [
            'work_session_id' => $sessionId, 'event_type' => 'clock_out',
            'actor_role' => $originalUser ? 'user' : 'security', 'location_source' => $originalUser ? 'gps' : 'master',
        ]);

        $this->flushSession();
        $this->actingAs(User::factory()->ga()->create());
        $detail = '/api/v1/admin/attendance/'.$sessionId;
        $detailResponse = $this->getJson($detail)->assertOk()->assertJsonPath('data.service_date', '2026-12-05')
            ->assertJsonPath('data.times.recognized.duration_minutes', 35)
            ->assertJsonPath('data.timeline.1.type', 'drive_in')
            ->assertJsonPath('data.timeline.1.location.source', 'gps')
            ->assertJsonPath('data.timeline.1.location.latitude', -7.31)
            ->assertJsonPath('data.timeline.1.location.longitude', 110.51);
        if ($originalUser) {
            $detailResponse
                ->assertJsonPath('data.timeline.2.type', 'return_reassigned')
                ->assertJsonPath('data.timeline.2.location.latitude', -7.22)
                ->assertJsonPath('data.timeline.2.location.longitude', 110.48)
                ->assertJsonPath('data.timeline.3.type', 'clock_out');
        } else {
            $detailResponse->assertJsonPath('data.timeline.2.type', 'clock_out');
        }
        $revision = $detailResponse->json('data.correction_actions.revision');

        $reportDetail = $this->getJson('/api/v1/admin/reports/attendance/detail/'.$sessionId)
            ->assertOk()
            ->assertJsonPath('data.assignments.0.evidence.latitude', -7.31)
            ->assertJsonPath('data.assignments.0.evidence.longitude', 110.51)
            ->assertJsonPath('data.assignments.0.evidence.distance_meters', null)
            ->assertJsonPath('data.assignments.0.evidence.radius_meters', null);
        if ($originalUser) {
            $reportDetail
                ->assertJsonPath('data.assignments.1.evidence.latitude', -7.22)
                ->assertJsonPath('data.assignments.1.evidence.longitude', 110.48);
        }
        $this->postJson($detail.'/corrections', [
            'revision' => $revision, 'end_at' => '2026-12-05T17:03:00Z', 'reason' => 'Waktu diperiksa GA.',
        ])->assertCreated()->assertJsonPath('data.recognized.duration_minutes', 33);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.times.actual.end_at', '2026-12-05T17:05:00.000000Z');
        $this->getJson('/api/v1/admin/reports/attendance/daily?date_from=2026-12-05&date_to=2026-12-05')
            ->assertOk()->assertJsonPath('data.0.duration_minutes', 33)->assertJsonPath('data.0.corrected', true);
        $this->getJson('/api/v1/admin/reports/attendance/monthly?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()->assertJsonPath('data.0.duration_minutes', 33)->assertJsonPath('data.0.work_days', 1);

        $this->flushSession();
        $this->actingAs(User::factory()->it()->create());
        $this->getJson('/api/v1/admin/audit?category=attendance')
            ->assertOk()->assertJsonPath('data.0.actor_role', 'ga')->assertJsonPath('data.0.action', 'Mengoreksi jam absensi');
        $this->getJson('/api/v1/admin/audit?category=clock-out')
            ->assertOk()->assertJsonCount($originalUser ? 1 : 0, 'data');
    }

    /** @return array{latitude:float,longitude:float,accuracy_meters:int,captured_at:string,idempotency_key:string} */
    private function gps(Location $location): array
    {
        return [
            'latitude' => (float) $location->latitude, 'longitude' => (float) $location->longitude, 'accuracy_meters' => 8,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'), 'idempotency_key' => Str::uuid()->toString(),
        ];
    }
}
