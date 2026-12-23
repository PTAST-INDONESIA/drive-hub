<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\Passenger;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkSession;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReturnDriveInTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string ENDPOINT = '/api/v1/portal/drive-in-return';

    private function selection(
        WorkSession $session,
        Driver $driver,
        ?Passenger $passenger = null,
        float $latitude = -7.2345678,
        float $longitude = 110.6543210,
        float $accuracy = 12.5,
    ): array {
        return [
            'work_session_id' => (string) $session->id,
            'destination_type' => $passenger ? 'MESS' : 'AST',
            'passenger_id' => $passenger ? (string) $passenger->id : null,
            'vehicle_id' => (string) $driver->default_vehicle_id,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'accuracy_meters' => $accuracy,
            'captured_at' => now('UTC')->subSecond()->format('Y-m-d\TH:i:s.v\Z'),
            'idempotency_key' => Str::uuid()->toString(),
        ];
    }

    public function test_options_require_an_open_session_and_list_active_users_without_a_location_setting(): void
    {
        $driver = Driver::factory()->withDefaultPassenger()->create();
        $defaultPassenger = $driver->defaultForPassengers()->sole();
        $otherPassenger = Passenger::factory()->create();
        Passenger::factory()->for(User::factory()->passenger()->inactive(), 'user')->create();
        $this->actingAs($driver->user)->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('data.session_id', null)->assertJsonCount(0, 'data.passengers');

        $session = WorkSession::factory()->for($driver)->create();
        User::factory()->security()->create();
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.session_id', (string) $session->id)
            ->assertJsonPath('data.security_available', true)->assertJsonPath('data.assignment', null)
            ->assertJsonCount(2, 'data.passengers')->assertJsonFragment(['id' => (string) $defaultPassenger->id, 'preferred' => true])
            ->assertJsonFragment(['id' => (string) $otherPassenger->id, 'preferred' => false])
            ->assertJsonPath('data.vehicles.0.id', (string) $driver->default_vehicle_id)
            ->assertJsonPath('data.vehicles.0.preferred', true)->assertJsonMissingPath('data.passengers.0.nik')
            ->assertJsonMissingPath('data.passengers.0.mess_name');
    }

    public function test_ast_uses_security_and_an_exact_retry_does_not_duplicate_or_close_the_session(): void
    {
        $this->freezeSecond();
        $driver = Driver::factory()->create();
        $session = WorkSession::factory()->for($driver)->create();
        User::factory()->security()->create();
        $payload = $this->selection($session, $driver);
        $this->actingAs($driver->user);

        $assignment = $this->postJson(self::ENDPOINT, $payload)->assertCreated()
            ->assertJsonPath('data.recipient_name', 'Security')->assertJsonPath('data.selected_at', now('UTC')->toISOString())
            ->json('data');
        $this->travel(5)->minutes();
        $this->postJson(self::ENDPOINT, $payload)->assertOk()->assertExactJson(['data' => $assignment]);
        $this->postJson(self::ENDPOINT, array_replace($payload, ['vehicle_id' => Vehicle::factory()->create()->id]))->assertConflict();
        $this->postJson(self::ENDPOINT, $this->selection($session, $driver))->assertConflict();
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.assignment', $assignment);
        $this->getJson('/api/v1/portal/clock-in')->assertOk()->assertJsonPath('data.session.return_started', true);
        $this->assertDatabaseCount('return_assignments', 1);
        $this->assertDatabaseCount('attendance_events', 0);
        $this->assertDatabaseHas('work_sessions', ['id' => $session->id, 'lock_version' => 1, 'recognized_end_at' => null]);
        $this->assertDatabaseHas('return_assignments', [
            'id' => $assignment['id'], 'destination_type' => 'AST', 'passenger_id' => null,
            'selected_by_user_id' => $driver->user_id, 'vehicle_id' => $driver->default_vehicle_id,
        ]);
    }

    public function test_driver_origin_selects_the_route_even_without_a_passenger_account(): void
    {
        $driver = Driver::factory()->create();
        WorkSession::factory()->for($driver)->create();
        $this->actingAs($driver->user)->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.default_destination', null);

        $driver->update(['default_vehicle_origin' => 'AST']);
        $this->actingAs($driver->user->fresh())->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.default_destination', 'AST')
            ->assertJsonPath('data.default_passenger_id', null)->assertJsonCount(0, 'data.passengers');

        Passenger::factory()->for(User::factory()->passenger()->inactive(), 'user')->create(['default_driver_id' => $driver->id]);
        $mess = Passenger::factory()->create(['default_driver_id' => $driver->id]);
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.default_destination', 'AST');

        $driver->update(['default_vehicle_origin' => 'MESS']);
        $this->actingAs($driver->user->fresh())->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.default_destination', 'MESS')
            ->assertJsonPath('data.default_passenger_id', (string) $mess->id);
    }

    public function test_multiple_mess_users_default_to_first_then_remember_last_default_even_after_non_default_trip(): void
    {
        $this->freezeSecond();
        $driver = Driver::factory()->create(['default_vehicle_origin' => 'MESS']);
        $first = Passenger::factory()->for(User::factory()->passenger()->state(['name' => 'Mr Alpha']), 'user')
            ->create(['default_driver_id' => $driver->id]);
        $second = Passenger::factory()->for(User::factory()->passenger()->state(['name' => 'Mr Bravo']), 'user')
            ->create(['default_driver_id' => $driver->id]);
        $third = Passenger::factory()->for(User::factory()->passenger()->state(['name' => 'Mr Charlie']), 'user')
            ->create(['default_driver_id' => $driver->id]);
        $other = Passenger::factory()->for(User::factory()->passenger()->state(['name' => 'Mr External']), 'user')
            ->create();

        // Belum ada perjalanan sebelumnya: langsung terpilih user default pertama.
        $session = WorkSession::factory()->for($driver)->create();
        $this->actingAs($driver->user)->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('data.default_destination', 'MESS')
            ->assertJsonPath('data.default_passenger_id', (string) $first->id);

        // Mengantar user non-default sebelum pernah mengantar default: besoknya tetap fallback ke default pertama.
        $this->postJson(self::ENDPOINT, $this->selection($session, $driver, $other))->assertCreated();
        $session->update(['recognized_end_at' => now('UTC'), 'recognized_duration_minutes' => 60]);
        $this->travel(1)->day();
        $session = WorkSession::factory()->for($driver)->create();
        $this->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('data.default_passenger_id', (string) $first->id);

        // Mengantar salah satu user default ($second): besoknya otomatis memilih $second.
        $this->postJson(self::ENDPOINT, $this->selection($session, $driver, $second))->assertCreated();
        $session->update(['recognized_end_at' => now('UTC'), 'recognized_duration_minutes' => 60]);
        $this->travel(1)->day();
        $session = WorkSession::factory()->for($driver)->create();
        $this->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('data.default_passenger_id', (string) $second->id);

        // Mengantar user bukan default ($other): besoknya tetap kembali ke default terakhir ($second).
        $this->postJson(self::ENDPOINT, $this->selection($session, $driver, $other))->assertCreated();
        $session->update(['recognized_end_at' => now('UTC'), 'recognized_duration_minutes' => 60]);
        $this->travel(1)->day();
        $session = WorkSession::factory()->for($driver)->create();
        $this->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('data.default_passenger_id', (string) $second->id);

        // Mengantar user default lain ($third): besoknya berpindah mengikuti default terakhir ($third).
        $this->postJson(self::ENDPOINT, $this->selection($session, $driver, $third))->assertCreated();
        $session->update(['recognized_end_at' => now('UTC'), 'recognized_duration_minutes' => 60]);
        $this->travel(1)->day();
        $session = WorkSession::factory()->for($driver)->create();
        $this->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('data.default_passenger_id', (string) $third->id);

        // Bila $third tidak lagi menjadi default driver, otomatis kembali ke default terakhir yang masih aktif ($second).
        $third->update(['default_driver_id' => null]);
        $this->getJson(self::ENDPOINT)->assertOk()
            ->assertJsonPath('data.default_passenger_id', (string) $second->id);
    }

    public function test_mess_can_use_another_active_mess_user_and_vehicle_and_preserves_a_snapshot(): void
    {
        $driver = Driver::factory()->withDefaultPassenger()->create();
        $session = WorkSession::factory()->for($driver)->create();
        $passenger = Passenger::factory()->create();
        $vehicle = Vehicle::factory()->create();
        $payload = array_replace($this->selection($session, $driver, $passenger), ['vehicle_id' => $vehicle->id]);

        $assignment = $this->actingAs($driver->user)->postJson(self::ENDPOINT, $payload)->assertCreated()
            ->assertJsonPath('data.recipient_name', $passenger->user->name)->assertJsonPath('data.plate_number', $vehicle->plate_number)
            ->assertJsonMissingPath('data.mess_name')->json('data');
        $this->assertDatabaseHas('return_assignments', ['id' => $assignment['id'], 'passenger_id' => $passenger->id, 'vehicle_id' => $vehicle->id]);
        $passenger->user->update(['name' => 'Nama baru']);
        $vehicle->update(['model' => 'Model baru']);
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.assignment', $assignment);
    }

    public function test_return_selection_validates_recipient_and_requires_the_drivers_own_open_session(): void
    {
        $driver = Driver::factory()->create();
        $current = WorkSession::factory()->for($driver)->create();
        $other = WorkSession::factory()->create();
        $wrongRole = Passenger::factory()->for(User::factory()->driver(), 'user')->create();
        $inactive = Passenger::factory()->for(User::factory()->passenger()->inactive(), 'user')->create();
        $this->getJson(self::ENDPOINT)->assertUnauthorized();
        $this->actingAs(User::factory()->security()->create())->postJson(self::ENDPOINT, $this->selection($current, $driver))->assertForbidden();
        $this->flushSession();
        $this->actingAs($driver->user);
        $payload = $this->selection($current, $driver);
        $this->postJson(self::ENDPOINT, $this->selection($other, $driver))->assertConflict();
        $this->postJson(self::ENDPOINT, array_replace($payload, ['passenger_id' => $wrongRole->id]))->assertUnprocessable()->assertJsonValidationErrors('passenger_id');
        $this->postJson(self::ENDPOINT, array_replace($payload, ['destination_type' => 'MESS']))->assertUnprocessable()->assertJsonValidationErrors('passenger_id');
        foreach ([$wrongRole, $inactive] as $passenger) {
            $this->postJson(self::ENDPOINT, $this->selection($current, $driver, $passenger))->assertUnprocessable()->assertJsonValidationErrors('passenger_id');
        }

        $current->update(['recognized_end_at' => $current->recognized_start_at, 'recognized_duration_minutes' => 0]);
        $this->postJson(self::ENDPOINT, $payload)->assertConflict();
        $this->assertDatabaseCount('return_assignments', 0);
    }

    public function test_ast_requires_active_security_and_a_vehicle_cannot_be_shared_between_open_returns(): void
    {
        $vehicle = Vehicle::factory()->create();
        $first = Driver::factory()->for($vehicle, 'defaultVehicle')->create();
        $second = Driver::factory()->for($vehicle, 'defaultVehicle')->create();
        $firstSession = WorkSession::factory()->for($first)->create();
        $secondSession = WorkSession::factory()->for($second)->create();
        $payload = $this->selection($firstSession, $first);

        User::factory()->security()->inactive()->create();
        $this->actingAs($first->user)->postJson(self::ENDPOINT, $payload)->assertUnprocessable()->assertJsonValidationErrors('destination_type');
        User::factory()->security()->create();
        $this->postJson(self::ENDPOINT, $payload)->assertCreated();

        $this->actingAs($second->user)->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.vehicles.0.available', false);
        $secondSelection = $this->selection($secondSession, $second);
        $this->postJson(self::ENDPOINT, $secondSelection)->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
        $firstSession->update(['recognized_end_at' => $firstSession->recognized_start_at, 'recognized_duration_minutes' => 0]);
        $this->postJson(self::ENDPOINT, $secondSelection)->assertCreated();
        $this->assertSame(2, DB::table('return_assignments')->where('vehicle_id', $vehicle->id)->count());
    }

    public function test_reassignment_keeps_the_original_drive_in_and_removes_the_previous_recipient_from_the_active_assignment(): void
    {
        $this->freezeSecond();
        $startedAt = now('UTC')->toISOString();
        $driver = Driver::factory()->withDefaultPassenger()->create();
        $session = WorkSession::factory()->for($driver)->create();
        $originalUser = $driver->defaultForPassengers()->sole();
        $newUser = Passenger::factory()->create();
        $this->actingAs($driver->user);
        $original = $this->postJson(self::ENDPOINT, $this->selection($session, $driver, $originalUser))
            ->assertCreated()->json('data');
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.vehicles.0.available', true);
        $this->travel(10)->minutes();

        $payload = $this->selection($session, $driver, $newUser) + ['expected_assignment_id' => $original['id']];
        $replacement = $this->patchJson(self::ENDPOINT, $payload)->assertOk()
            ->assertJsonPath('data.drive_in_at', $startedAt)->assertJsonPath('data.selected_at', now('UTC')->toISOString())
            ->assertJsonPath('data.recipient_name', $newUser->user->name)->json('data');
        $this->patchJson(self::ENDPOINT, $payload)->assertOk()->assertExactJson(['data' => $replacement]);
        $this->patchJson(self::ENDPOINT, array_replace($payload, ['expected_assignment_id' => $replacement['id']]))->assertConflict();
        $this->getJson(self::ENDPOINT)->assertOk()->assertJsonPath('data.assignment.id', $replacement['id']);
        $this->assertDatabaseCount('return_assignments', 2);
        $this->assertDatabaseHas('return_assignments', [
            'id' => $original['id'], 'passenger_id' => $originalUser->id, 'superseded_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertDatabaseHas('return_assignments', [
            'id' => $replacement['id'], 'passenger_id' => $newUser->id, 'superseded_at' => null,
        ]);
        $this->assertDatabaseHas('work_sessions', ['id' => $session->id, 'lock_version' => 2, 'recognized_end_at' => null]);
        $audit = AuditLog::where('action', 'attendance.return_reassigned')->sole();
        $this->assertSame($driver->user_id, $audit->actor_user_id);
        $this->assertSame($original['id'], $audit->before_values['id']);
        $this->assertSame($replacement['id'], $audit->after_values['id']);
    }

    public function test_switching_to_ast_with_a_new_vehicle_releases_the_previous_vehicle_and_rejects_stale_changes(): void
    {
        User::factory()->security()->create();
        $first = Driver::factory()->withDefaultPassenger()->create();
        $second = Driver::factory()->create(['default_vehicle_id' => $first->default_vehicle_id]);
        $firstSession = WorkSession::factory()->for($first)->create();
        $secondSession = WorkSession::factory()->for($second)->create();
        $passenger = $first->defaultForPassengers()->sole();
        $replacementVehicle = Vehicle::factory()->create();
        $this->actingAs($first->user);
        $firstAssignment = $this->postJson(self::ENDPOINT, $this->selection($firstSession, $first, $passenger))->assertCreated()->json('data.id');
        $payload = $this->selection($firstSession, $first) + ['expected_assignment_id' => $firstAssignment];
        $replacement = $this->patchJson(self::ENDPOINT, array_replace($payload, ['vehicle_id' => $replacementVehicle->id]))
            ->assertOk()->assertJsonPath('data.recipient_name', 'Security')->json('data.id');
        $this->patchJson(self::ENDPOINT, array_replace($payload, ['idempotency_key' => Str::uuid()->toString()]))->assertConflict();
        $this->assertDatabaseHas('return_assignments', ['id' => $replacement, 'passenger_id' => null, 'destination_type' => 'AST', 'superseded_at' => null]);

        $this->flushSession();
        $this->actingAs($second->user);
        $this->patchJson(self::ENDPOINT, $payload)->assertConflict();
        $this->postJson(self::ENDPOINT, $this->selection($secondSession, $second))->assertCreated();
    }

    public function test_reassignment_requires_the_current_assignment_and_an_open_session(): void
    {
        $driver = Driver::factory()->create();
        $session = WorkSession::factory()->for($driver)->create();
        User::factory()->security()->create();
        $this->actingAs($driver->user);
        $payload = $this->selection($session, $driver);
        $this->patchJson(self::ENDPOINT, $payload)->assertUnprocessable()->assertJsonValidationErrors('expected_assignment_id');
        $this->patchJson(self::ENDPOINT, $payload + ['expected_assignment_id' => '1'])->assertConflict();
        $current = $this->postJson(self::ENDPOINT, $payload)->assertCreated()->json('data.id');

        $same = array_replace($payload, ['idempotency_key' => Str::uuid()->toString()]) + ['expected_assignment_id' => $current];
        $this->patchJson(self::ENDPOINT, $same)->assertUnprocessable()->assertJsonValidationErrors('destination_type');
        $invalid = $this->selection($session, $driver, Passenger::factory()->for(User::factory()->passenger()->inactive(), 'user')->create()) + ['expected_assignment_id' => $current];
        $this->patchJson(self::ENDPOINT, $invalid)->assertUnprocessable()->assertJsonValidationErrors('passenger_id');

        $session->update(['recognized_end_at' => $session->recognized_start_at, 'recognized_duration_minutes' => 0]);
        $this->patchJson(self::ENDPOINT, $invalid)->assertConflict();
        $this->assertDatabaseHas('return_assignments', ['id' => $current, 'superseded_at' => null]);
        $this->assertDatabaseCount('return_assignments', 1);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.return_selected']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'attendance.return_reassigned']);
    }

    public function test_drive_in_and_reassignment_require_valid_gps_anywhere_and_record_distinct_coordinates(): void
    {
        $this->freezeSecond();
        $driver = Driver::factory()->withDefaultPassenger()->create();
        $session = WorkSession::factory()->for($driver)->create();
        $firstUser = $driver->defaultForPassengers()->sole();
        $secondUser = Passenger::factory()->create();
        $this->actingAs($driver->user);

        // Missing GPS on POST is rejected.
        $this->postJson(self::ENDPOINT, [
            'work_session_id' => (string) $session->id,
            'destination_type' => 'MESS',
            'passenger_id' => (string) $firstUser->id,
            'vehicle_id' => (string) $driver->default_vehicle_id,
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude', 'accuracy_meters', 'captured_at']);

        // Stale GPS (>120s) is rejected.
        $stalePayload = array_replace(
            $this->selection($session, $driver, $firstUser),
            ['captured_at' => now('UTC')->subMinutes(3)->format('Y-m-d\TH:i:s.v\Z')],
        );
        $this->postJson(self::ENDPOINT, $stalePayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['captured_at']);

        // Valid GPS works anywhere without any master location / geofence restriction.
        $firstPayload = $this->selection($session, $driver, $firstUser, -7.5432100, 110.9876500, 18.4);
        $first = $this->postJson(self::ENDPOINT, $firstPayload)
            ->assertCreated()
            ->assertJsonPath('data.location.latitude', -7.54321)
            ->assertJsonPath('data.location.longitude', 110.98765)
            ->assertJsonPath('data.location.accuracy_meters', 18.4)
            ->json('data');

        // Replaying same idempotency_key with altered GPS conflicts.
        $this->postJson(self::ENDPOINT, array_replace($firstPayload, ['latitude' => -7.0]))->assertConflict();

        // Missing GPS on PATCH (Ubah pilihan) is also rejected.
        $this->travel(5)->minutes();
        $this->patchJson(self::ENDPOINT, [
            'work_session_id' => (string) $session->id,
            'expected_assignment_id' => $first['id'],
            'destination_type' => 'MESS',
            'passenger_id' => (string) $secondUser->id,
            'vehicle_id' => (string) $driver->default_vehicle_id,
            'idempotency_key' => Str::uuid()->toString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude', 'accuracy_meters', 'captured_at']);

        // Valid GPS on PATCH records a second distinct GPS fix while keeping the original fix intact.
        $secondPayload = $this->selection($session, $driver, $secondUser, -7.1234567, 110.4567890, 9.25)
            + ['expected_assignment_id' => $first['id']];
        $second = $this->patchJson(self::ENDPOINT, $secondPayload)
            ->assertOk()
            ->assertJsonPath('data.location.latitude', -7.1234567)
            ->assertJsonPath('data.location.longitude', 110.456789)
            ->assertJsonPath('data.location.accuracy_meters', 9.25)
            ->json('data');

        $this->assertDatabaseHas('return_assignments', [
            'id' => $first['id'],
            'latitude' => -7.54321,
            'longitude' => 110.98765,
            'accuracy_meters' => 18.4,
        ]);
        $this->assertDatabaseHas('return_assignments', [
            'id' => $second['id'],
            'latitude' => -7.1234567,
            'longitude' => 110.456789,
            'accuracy_meters' => 9.25,
        ]);

        $selectedAudit = AuditLog::where('action', 'attendance.return_selected')->sole();
        $this->assertSame(-7.54321, $selectedAudit->after_values['latitude']);
        $this->assertSame(110.98765, $selectedAudit->after_values['longitude']);

        $reassignedAudit = AuditLog::where('action', 'attendance.return_reassigned')->sole();
        $this->assertSame(-7.1234567, $reassignedAudit->after_values['latitude']);
        $this->assertSame(110.456789, $reassignedAudit->after_values['longitude']);
    }
}
