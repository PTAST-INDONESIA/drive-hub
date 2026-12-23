<?php

namespace App\Http\Controllers\Api\V1;

use App\AuditRecorder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreReturnDriveInRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReturnDriveInController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $driver = $request->user()->driver;
        $session = $driver?->workSessions()->whereNull('recognized_end_at')->first();
        $assignment = $session ? $this->currentAssignment($session->id)->first() : null;
        $data = [
            'profile_configured' => $driver !== null,
            'session_id' => $session ? (string) $session->id : null,
            'assignment' => $assignment ? $this->assignmentData($assignment) : null,
            'default_destination' => null,
            'default_passenger_id' => null,
            'security_available' => false,
            'passengers' => [],
            'vehicles' => [],
        ];
        if ($session) {
            $busy = $this->activeReturns()->where('a.work_session_id', '<>', $session->id)->pluck('a.vehicle_id')->flip();
            $data['security_available'] = $this->securityAvailable();
            $passengers = $this->eligiblePassengers()->orderBy('p.id')->get(['p.id', 'p.default_driver_id', 'u.name']);
            $sortedPassengers = $passengers->sortBy(
                fn (object $passenger): array => [mb_strtolower((string) $passenger->name, 'UTF-8'), (int) $passenger->id],
            )->values();
            $defaultPassengerIds = $sortedPassengers
                ->where('default_driver_id', $driver->id)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->values();
            $data['default_destination'] = $driver->default_vehicle_origin;
            $data['default_passenger_id'] = match (true) {
                $defaultPassengerIds->count() === 1 => (string) $defaultPassengerIds->first(),
                $defaultPassengerIds->count() > 1 => $this->lastDefaultMessPassenger($driver->id, $defaultPassengerIds->all())
                    ?? (string) $defaultPassengerIds->first(),
                default => null,
            };
            $data['passengers'] = $sortedPassengers
                ->map(fn (object $passenger): array => [
                    'id' => (string) $passenger->id,
                    'name' => $passenger->name,
                    'preferred' => (int) $passenger->default_driver_id === $driver->id,
                ])->values();
            $data['vehicles'] = Vehicle::orderBy('plate_number')->get(['id', 'plate_number', 'brand', 'model'])
                ->map(fn (Vehicle $vehicle): array => [
                    'id' => (string) $vehicle->id,
                    'plate_number' => $vehicle->plate_number,
                    'brand' => $vehicle->brand,
                    'model' => $vehicle->model,
                    'available' => ! $busy->has($vehicle->id),
                    'preferred' => $vehicle->id === $driver->default_vehicle_id,
                ]);
        }

        return $this->response($data);
    }

    public function store(StoreReturnDriveInRequest $request): JsonResponse
    {
        return $this->saveSelection($request, null);
    }

    public function update(StoreReturnDriveInRequest $request): JsonResponse
    {
        return $this->saveSelection($request, (int) $request->validated('expected_assignment_id'));
    }

    private function saveSelection(StoreReturnDriveInRequest $request, ?int $expectedAssignmentId): JsonResponse
    {
        $data = $request->validated();
        $fix = $request->gpsFix();
        $receivedAt = CarbonImmutable::now('UTC');
        $key = strtolower($data['idempotency_key']);
        $passengerId = isset($data['passenger_id']) ? (int) $data['passenger_id'] : null;
        $destination = $data['destination_type'];
        $vehicleId = (int) $data['vehicle_id'];

        try {
            [$assignment, $status] = DB::transaction(function () use ($request, $data, $fix, $receivedAt, $key, $destination, $passengerId, $vehicleId, $expectedAssignmentId): array {
                $actor = User::lockForUpdate()->findOrFail($request->user()->id);
                abort_unless($actor->role === 'driver' && $actor->is_active, 403, 'Akses tidak diizinkan.');

                $driver = $actor->driver()->lockForUpdate()->first();
                abort_unless($driver, 422, 'Profil Driver belum diatur.');
                $session = $driver->workSessions()->whereNull('recognized_end_at')->lockForUpdate()->find($data['work_session_id']);
                abort_unless($session, 409, 'Sesi kerja sudah berubah. Periksa Beranda.');

                $previous = DB::table('return_assignments')->where('idempotency_key', $key)->first();
                if ($previous) {
                    $previousSnapshot = json_decode($previous->selection_snapshot, true, flags: JSON_THROW_ON_ERROR);
                    abort_unless(
                        (int) $previous->selected_by_user_id === $actor->id
                        && (int) $previous->work_session_id === $session->id
                        && $previous->superseded_at === null
                        && ($previousSnapshot['previous_assignment_id'] ?? null) === $expectedAssignmentId
                        && $this->matchesSelection($previous, $destination, $passengerId, $vehicleId)
                        && $fix->matches($previous),
                        409, 'Permintaan Drive In Pulang sudah berubah. Periksa status layanan.',
                    );

                    return [$this->assignmentData($previous), 200];
                }

                $fix->validFor($receivedAt);

                $current = $this->currentAssignment($session->id)->first();
                if ($expectedAssignmentId === null) {
                    abort_if($current, 409, 'Drive In Pulang sudah tercatat.');
                } else {
                    abort_unless($current && (int) $current->id === $expectedAssignmentId, 409, 'Pilihan pulang sudah berubah. Periksa pilihan terbaru.');
                    if ($this->matchesSelection($current, $destination, $passengerId, $vehicleId)) {
                        throw ValidationException::withMessages(['destination_type' => 'Ubah tujuan, User, atau kendaraan terlebih dahulu.']);
                    }
                }

                $vehicle = Vehicle::lockForUpdate()->find($vehicleId);
                $vehicleInUse = $this->activeReturns()->where('a.vehicle_id', $vehicleId)->where('a.work_session_id', '<>', $session->id);
                if (! $vehicle || $vehicleInUse->exists()) {
                    throw ValidationException::withMessages(['vehicle_id' => 'Kendaraan tidak tersedia. Pilih kendaraan lain.']);
                }

                $passenger = null;
                if ($destination === 'MESS') {
                    $passenger = $this->eligiblePassengers()->where('p.id', $passengerId)->sharedLock()->first(['u.name', 'u.nik']);
                    if (! $passenger) {
                        throw ValidationException::withMessages(['passenger_id' => 'Pilih User dengan akun aktif.']);
                    }
                } elseif (! $this->securityAvailable()) {
                    throw ValidationException::withMessages(['destination_type' => 'Akun Security belum tersedia. Hubungi admin.']);
                }

                $selectedAt = $receivedAt->format('Y-m-d H:i:s.u');
                if ($current) {
                    $this->currentAssignment($session->id)->where('id', $current->id)->update(['superseded_at' => $selectedAt]);
                }
                $id = DB::table('return_assignments')->insertGetId([
                    'work_session_id' => $session->id,
                    'destination_type' => $destination,
                    'passenger_id' => $passengerId,
                    'vehicle_id' => $vehicle->id,
                    'selected_by_user_id' => $actor->id,
                    'idempotency_key' => $key,
                    'selected_at' => $selectedAt,
                    'selection_snapshot' => json_encode([
                        'driver_name' => $actor->name,
                        'user_name' => $passenger?->name,
                        'user_nik' => $passenger?->nik,
                        'plate_number' => $vehicle->plate_number,
                        'brand' => $vehicle->brand,
                        'model' => $vehicle->model,
                        'previous_assignment_id' => $expectedAssignmentId,
                    ], JSON_THROW_ON_ERROR),
                ] + $fix->rawEvidence());
                $session->increment('lock_version');

                $newAssignment = $this->assignmentData(DB::table('return_assignments')->find($id));
                $auditAfter = $newAssignment + [
                    'driver_name' => $actor->name,
                    'driver_nik' => $actor->nik,
                    'service_date' => $session->service_date->toDateString(),
                    'latitude' => $fix->latitude,
                    'longitude' => $fix->longitude,
                    'accuracy_meters' => round($fix->accuracy, 1),
                ];

                if ($current) {
                    AuditRecorder::record(
                        action: 'attendance.return_reassigned',
                        request: $request,
                        actor: $actor,
                        actorRole: 'driver',
                        subjectType: WorkSession::class,
                        subjectId: $session->id,
                        beforeValues: $this->assignmentData($current, $newAssignment['drive_in_at']),
                        afterValues: $auditAfter,
                        occurredAt: $selectedAt,
                    );
                } else {
                    AuditRecorder::record(
                        action: 'attendance.return_selected',
                        request: $request,
                        actor: $actor,
                        actorRole: 'driver',
                        subjectType: WorkSession::class,
                        subjectId: $session->id,
                        afterValues: $auditAfter,
                        occurredAt: $selectedAt,
                    );
                }

                return [$newAssignment, $current ? 200 : 201];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'Status Drive In Pulang sudah berubah. Periksa status layanan.');
        }

        return $this->response($assignment, $status);
    }

    private function matchesSelection(object $assignment, string $destination, ?int $passengerId, int $vehicleId): bool
    {
        return $assignment->destination_type === $destination
            && ($assignment->passenger_id === null ? null : (int) $assignment->passenger_id) === $passengerId
            && (int) $assignment->vehicle_id === $vehicleId;
    }

    private function currentAssignment(int $sessionId): Builder
    {
        return DB::table('return_assignments')->where('work_session_id', $sessionId)->whereNull('superseded_at');
    }

    private function activeReturns(): Builder
    {
        return DB::table('return_assignments as a')->join('work_sessions as s', 's.id', '=', 'a.work_session_id')
            ->whereNull('a.superseded_at')->whereNull('s.recognized_end_at');
    }

    private function eligiblePassengers(): Builder
    {
        return DB::table('passengers as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('u.role', 'user')->where('u.is_active', true);
    }

    /** @param list<int> $defaultPassengerIds */
    private function lastDefaultMessPassenger(int $driverId, array $defaultPassengerIds): ?string
    {
        $lastPassenger = DB::table('return_assignments as a')
            ->join('work_sessions as s', 's.id', '=', 'a.work_session_id')
            ->where('s.driver_id', $driverId)
            ->whereNotNull('s.recognized_end_at')
            ->where('a.destination_type', 'MESS')
            ->whereNull('a.superseded_at')
            ->whereIn('a.passenger_id', $defaultPassengerIds)
            ->orderByDesc('s.recognized_end_at')
            ->orderByDesc('a.id')
            ->value('a.passenger_id');

        return $lastPassenger === null ? null : (string) $lastPassenger;
    }

    private function securityAvailable(): bool
    {
        return User::where('role', 'security')->where('is_active', true)->exists();
    }

    /** @return array<string, mixed> */
    private function assignmentData(object $assignment, ?string $driveInAt = null): array
    {
        $snapshot = json_decode($assignment->selection_snapshot, true, flags: JSON_THROW_ON_ERROR);
        $driveInAt ??= CarbonImmutable::parse(
            DB::table('return_assignments')->where('work_session_id', $assignment->work_session_id)->min('selected_at'),
            'UTC',
        )->toISOString();

        return [
            'id' => (string) $assignment->id,
            'destination_type' => $assignment->destination_type,
            'passenger_id' => $assignment->passenger_id === null ? null : (string) $assignment->passenger_id,
            'vehicle_id' => (string) $assignment->vehicle_id,
            'recipient_name' => $assignment->destination_type === 'AST' ? 'Security' : $snapshot['user_name'],
            'plate_number' => $snapshot['plate_number'],
            'vehicle_model' => $snapshot['model'],
            'drive_in_at' => $driveInAt,
            'selected_at' => CarbonImmutable::parse($assignment->selected_at, 'UTC')->toISOString(),
            ...($assignment->latitude !== null && $assignment->longitude !== null ? [
                'location' => [
                    'latitude' => (float) $assignment->latitude,
                    'longitude' => (float) $assignment->longitude,
                    'accuracy_meters' => $assignment->accuracy_meters === null ? null : (float) $assignment->accuracy_meters,
                    'captured_at' => $assignment->location_captured_at === null
                        ? null
                        : CarbonImmutable::parse($assignment->location_captured_at, 'UTC')->toISOString(),
                ],
            ] : []),
        ];
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'no-store, private');
    }
}
