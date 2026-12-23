<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Location;
use App\Models\User;
use App\Models\WorkSession;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ClockInTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string CLOCK_IN = '/api/v1/portal/clock-in';

    private const string CHECK_LOCATION = '/api/v1/portal/location-check';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    private function fix(array $overrides = []): array
    {
        return array_replace([
            'latitude' => -6.9,
            'longitude' => 110.4,
            'accuracy_meters' => 8.25,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
        ], $overrides);
    }

    #[TestWith(['AST'])]
    #[TestWith(['MESS'])]
    public function test_actual_clock_in_records_server_time_and_gps_at_either_type_of_location(string $type): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 3)->setTime(17, 0, 1));
        $driver = Driver::factory()->create();
        $location = Location::factory()->create(['type' => $type]);
        $this->actingAs($driver->user);
        $this->getJson(self::CLOCK_IN)->assertOk()->assertJsonPath('data.session', null);
        $fix = $this->fix();
        $this->postJson(self::CHECK_LOCATION, $fix)->assertOk()->assertJsonPath('data.status', 'inside');
        $this->assertDatabaseCount('work_sessions', 0);
        $this->assertDatabaseCount('attendance_events', 0);

        $key = Str::uuid()->toString();
        $logged = $this->postJson(self::CLOCK_IN, $fix + ['idempotency_key' => $key])
            ->assertCreated()->assertJsonPath('data.location_name', $location->name)
            ->assertJsonPath('data.clock_in_at', '2026-12-03T17:00:01.000000Z')->assertJsonMissingPath('data.latitude');
        $sessionId = $logged->json('data.id');
        $this->assertDatabaseHas('work_sessions', ['id' => $sessionId, 'driver_id' => $driver->id, 'service_date' => '2026-12-04', 'recognized_end_at' => null]);
        $this->assertDatabaseHas('attendance_events', [
            'work_session_id' => $sessionId, 'event_type' => 'clock_in', 'location_source' => 'gps',
            'recorded_by_user_id' => $driver->user_id, 'location_id' => $location->id,
            'location_name' => $location->name, 'location_type' => $type,
            'latitude' => -6.9, 'longitude' => 110.4, 'accuracy_meters' => 8.25,
            'distance_meters' => 0, 'radius_meters_snapshot' => $location->radius_meters,
            'recorded_at' => '2026-12-03 17:00:01.000000', 'received_at' => '2026-12-03 17:00:01.000000',
            'location_captured_at' => '2026-12-03 17:00:00.000000', 'idempotency_key' => $key,
        ]);
        $this->getJson(self::CLOCK_IN)->assertOk()->assertJsonPath('data.session.id', $sessionId);
    }

    public function test_clock_in_recalculates_radius_after_location_check_and_rejects_low_accuracy(): void
    {
        $driver = Driver::factory()->create();
        $location = Location::factory()->create();
        $this->actingAs($driver->user);
        $fix = $this->fix();
        $this->postJson(self::CHECK_LOCATION, $fix)->assertOk()->assertJsonPath('data.status', 'inside');
        $location->update(['latitude' => -6.91]);
        $this->postJson(self::CHECK_LOCATION, $fix)->assertOk()->assertJsonPath('data.status', 'outside')
            ->assertJsonPath('data.location_name', null)->assertJsonPath('data.nearest_location_name', $location->name);
        $this->postJson(self::CLOCK_IN, $fix + ['idempotency_key' => Str::uuid()->toString()])
            ->assertUnprocessable()->assertJsonPath('errors.location.0', 'Di luar radius lokasi absensi.')
            ->assertJsonPath('data.nearest_location_name', $location->name);

        $uncertain = $this->fix(['latitude' => -6.91, 'accuracy_meters' => 175]);
        $this->postJson(self::CHECK_LOCATION, $uncertain)->assertOk()->assertJsonPath('data.status', 'uncertain');
        $this->postJson(self::CLOCK_IN, $uncertain + ['idempotency_key' => Str::uuid()->toString()])
            ->assertUnprocessable()->assertJsonValidationErrors('location');
        $this->assertDatabaseCount('work_sessions', 0);
        $this->assertDatabaseCount('attendance_events', 0);
    }

    public function test_invalid_or_stale_fix_cannot_be_clocked_in(): void
    {
        $this->actingAs(Driver::factory()->create()->user);
        Location::factory()->create();
        $key = Str::uuid()->toString();
        $this->postJson(self::CLOCK_IN, $this->fix(['captured_at' => now('UTC')->subMinutes(5)->format('Y-m-d\TH:i:s.v\Z')]) + ['idempotency_key' => $key])
            ->assertUnprocessable()->assertJsonValidationErrors('captured_at');
        $this->postJson(self::CLOCK_IN, $this->fix(['latitude' => 91, 'accuracy_meters' => -1]) + ['idempotency_key' => $key, 'recorded_at' => '2000-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'accuracy_meters', 'recorded_at']);
        $this->assertDatabaseCount('work_sessions', 0);
    }

    public function test_clock_in_rejects_a_shared_pin_until_only_one_location_matches(): void
    {
        $this->actingAs(Driver::factory()->create()->user);
        $ast = Location::factory()->create(['name' => 'AST 1']);
        $duplicate = Location::factory()->create(['name' => 'Titik uji']);
        $fix = $this->fix();
        $payload = $fix + ['idempotency_key' => Str::uuid()->toString()];

        $this->postJson(self::CHECK_LOCATION, $fix)->assertOk()
            ->assertJsonPath('data.status', 'ambiguous')->assertJsonPath('data.location_name', null);
        $this->postJson(self::CLOCK_IN, $payload)->assertUnprocessable()->assertJsonValidationErrors('location');
        $this->assertDatabaseCount('attendance_events', 0);

        $duplicate->update(['latitude' => -6.901]);
        $this->postJson(self::CHECK_LOCATION, $fix)->assertOk()->assertJsonPath('data.location_name', $ast->name);
        $this->postJson(self::CLOCK_IN, $payload)->assertCreated()->assertJsonPath('data.location_name', $ast->name);
    }

    public function test_retry_is_idempotent_and_an_open_session_blocks_the_next_clock_in(): void
    {
        $driver = Driver::factory()->create();
        $this->actingAs($driver->user);
        Location::factory()->create();
        $payload = $this->fix() + ['idempotency_key' => Str::uuid()->toString()];
        $first = $this->postJson(self::CLOCK_IN, $payload)->assertCreated()->json('data');
        $this->travel(3)->minutes();
        $this->postJson(self::CLOCK_IN, $payload)->assertOk()->assertExactJson(['data' => $first]);
        $this->postJson(self::CLOCK_IN, array_replace($payload, ['latitude' => -6.9001]))->assertConflict();
        $this->postJson(self::CLOCK_IN, $this->fix() + ['idempotency_key' => Str::uuid()->toString()])->assertConflict();
        $this->assertDatabaseCount('work_sessions', 1);
        $this->assertDatabaseCount('attendance_events', 1);

        $other = Driver::factory()->create();
        $this->actingAs($other->user)->getJson(self::CLOCK_IN)->assertOk()->assertJsonPath('data.session', null);
        $this->postJson(self::CLOCK_IN, $payload)->assertConflict();
    }

    public function test_queued_clock_in_cannot_be_sent_by_a_different_driver_account(): void
    {
        $driver = Driver::factory()->create();
        $other = Driver::factory()->create();
        Location::factory()->create();
        $payload = $this->fix() + ['idempotency_key' => Str::uuid()->toString()];
        $headers = ['X-DriveHub-Actor' => (string) $driver->user_id];

        $this->actingAs($other->user)->postJson(self::CLOCK_IN, $payload, $headers)->assertStatus(412);
        $this->actingAs(User::factory()->passenger()->create())->withSession(['drivehub.auth_role' => 'user'])
            ->postJson(self::CLOCK_IN, $payload, $headers)->assertStatus(412);
        $this->assertDatabaseCount('attendance_events', 0);
        $this->actingAs($driver->user)->withSession(['drivehub.auth_role' => 'driver'])
            ->postJson(self::CLOCK_IN, $payload, $headers)->assertCreated();
        $this->postJson(self::CLOCK_IN, $payload, $headers)->assertOk();
        $this->assertDatabaseCount('attendance_events', 1);
    }

    public function test_previous_session_must_be_closed_even_on_a_different_work_date(): void
    {
        $driver = Driver::factory()->create();
        $old = WorkSession::factory()->for($driver)->create(['service_date' => '2020-01-01', 'recognized_start_at' => '2020-01-01 12:00:00']);
        $this->actingAs($driver->user);
        Location::factory()->create();
        $payload = $this->fix() + ['idempotency_key' => Str::uuid()->toString()];
        $this->postJson(self::CLOCK_IN, $payload)->assertConflict();
        DB::table('work_sessions')->where('id', $old->id)->update(['recognized_end_at' => '2020-01-01 12:01:00', 'recognized_duration_minutes' => 1]);
        $this->postJson(self::CLOCK_IN, $payload)->assertCreated();
    }

    public function test_open_session_keeps_recorded_clock_in_and_counts_work_since_the_corrected_start_across_midnight(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 3)->setTime(16, 45, 0));
        $this->actingAs(Driver::factory()->create()->user);
        $location = Location::factory()->create();
        $sessionId = $this->postJson(self::CLOCK_IN, $this->fix() + ['idempotency_key' => Str::uuid()->toString()])
            ->assertCreated()->json('data.id');
        WorkSession::findOrFail($sessionId)->update(['recognized_start_at' => '2026-12-03 16:40:00']);

        $this->travel(20)->minutes();
        $this->getJson(self::CLOCK_IN)->assertOk()->assertExactJson(['data' => [
            'profile_configured' => true,
            'completed_session' => null,
            'session' => [
                'id' => $sessionId,
                'clock_in_at' => '2026-12-03T16:45:00.000000Z',
                'location_name' => $location->name,
                'active' => true,
                'elapsed_seconds' => 1500,
                'return_started' => false,
            ],
        ]]);

        WorkSession::findOrFail($sessionId)->update([
            'recognized_end_at' => now('UTC'),
            'recognized_duration_minutes' => 25,
        ]);
        $this->getJson(self::CLOCK_IN)->assertOk()->assertJsonPath('data.session', null);
    }

    public function test_driver_sees_completed_duration_on_the_clock_in_date_after_an_overnight_clock_out(): void
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 31)->setTime(16, 50, 0));
        $driver = Driver::factory()->create();
        $security = User::factory()->security()->create();
        $ast = Location::factory()->create();
        $this->actingAs($driver->user);
        $session = $this->postJson(self::CLOCK_IN, $this->fix() + ['idempotency_key' => Str::uuid()->toString()])
            ->assertCreated()->json('data.id');
        $this->travel(5)->minutes();
        $assignment = $this->postJson('/api/v1/portal/drive-in-return', [
            'work_session_id' => $session, 'destination_type' => 'AST', 'vehicle_id' => (string) $driver->default_vehicle_id,
            ...$this->fix(),
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertCreated()->json('data.id');

        $this->travelTo(now('UTC')->setTime(17, 54, 59));
        $this->flushSession();
        $this->actingAs($security)->postJson('/api/v1/admin/security/clock-out', [
            'assignment_id' => $assignment, 'location_id' => (string) $ast->id, 'idempotency_key' => Str::uuid()->toString(),
        ])->assertCreated();

        $this->flushSession();
        $this->actingAs($driver->user)->getJson(self::CLOCK_IN)->assertOk()->assertJsonPath('data.session', null)
            ->assertJsonPath('data.completed_session', [
                'id' => $session, 'service_date' => '2026-12-31',
                'clock_in_at' => '2026-12-31T16:50:00.000000Z', 'clock_out_at' => '2026-12-31T17:54:59.000000Z',
                'duration_minutes' => 64,
            ]);

        $nextSession = $this->postJson(self::CLOCK_IN, $this->fix() + ['idempotency_key' => Str::uuid()->toString()])
            ->assertCreated()->json('data.id');
        $this->assertNotSame($session, $nextSession);
        $this->getJson(self::CLOCK_IN)->assertOk()->assertJsonPath('data.session.id', $nextSession)
            ->assertJsonPath('data.completed_session', null);
        $this->assertDatabaseHas('work_sessions', ['id' => $session, 'service_date' => '2026-12-31', 'recognized_duration_minutes' => 64]);
        $this->assertDatabaseHas('work_sessions', ['id' => $nextSession, 'service_date' => '2027-01-01', 'recognized_end_at' => null]);
    }

    public function test_only_the_drivers_latest_completed_session_is_returned_even_when_duration_is_zero(): void
    {
        $driver = Driver::factory()->create();
        $closedTimes = ['service_date' => '2026-12-04', 'recognized_start_at' => '2026-12-04 08:01:00', 'recognized_end_at' => '2026-12-04 08:01:40', 'recognized_duration_minutes' => 0];
        WorkSession::factory()->for($driver)->create(array_replace($closedTimes, ['recognized_start_at' => '2026-12-04 07:00:00', 'recognized_end_at' => '2026-12-04 07:00:30']));
        $latest = WorkSession::factory()->for($driver)->create($closedTimes);
        WorkSession::factory()->create(array_replace($closedTimes, ['recognized_start_at' => '2026-12-04 10:00:00', 'recognized_end_at' => '2026-12-04 10:00:10']));

        $this->actingAs($driver->user)->getJson(self::CLOCK_IN)->assertOk()
            ->assertJsonPath('data.completed_session.id', (string) $latest->id)->assertJsonPath('data.completed_session.duration_minutes', 0);
    }

    public function test_guests_and_non_driver_roles_cannot_clock_in_and_profile_is_required(): void
    {
        $this->getJson(self::CLOCK_IN)->assertUnauthorized();
        $this->postJson(self::CLOCK_IN)->assertUnauthorized();
        $this->actingAs(User::factory()->passenger()->create())->postJson(self::CLOCK_IN)->assertForbidden();
        $this->flushSession();
        $this->actingAs(User::factory()->driver()->create())->getJson(self::CLOCK_IN)
            ->assertOk()->assertJsonPath('data.profile_configured', false);
        $this->postJson(self::CLOCK_IN, $this->fix() + ['idempotency_key' => Str::uuid()->toString()])->assertUnprocessable();
        $this->assertDatabaseCount('attendance_events', 0);
    }
}
