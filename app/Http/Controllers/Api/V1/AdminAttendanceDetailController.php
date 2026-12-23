<?php

namespace App\Http\Controllers\Api\V1;

use App\AttendanceCorrection;
use App\Http\Controllers\Controller;
use App\Models\AttendanceRevision;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminAttendanceDetailController extends Controller
{
    public function __invoke(Request $request, string $attendance, AttendanceCorrection $correction): JsonResponse
    {
        abort_unless($request->user()->can('attendance.view'), 403, 'Akses tidak diizinkan.');
        $session = DB::table('work_sessions as w')->join('drivers as d', 'd.id', '=', 'w.driver_id')
            ->join('users as u', 'u.id', '=', 'd.user_id')->where('w.id', $attendance)
            ->select(['w.*', 'u.name as driver_name', 'u.nik as driver_nik'])->first();
        abort_unless($session, 404, 'Absensi tidak ditemukan.');

        $events = DB::table('attendance_events as e')->join('users as u', 'u.id', '=', 'e.recorded_by_user_id')
            ->where('e.work_session_id', $session->id)->get([
                'e.id', 'e.event_type', 'e.recorded_at', 'e.actor_role', 'u.name as actor_name',
                'e.location_name', 'e.location_source', 'e.latitude', 'e.longitude',
                'e.accuracy_meters', 'e.location_captured_at',
            ])->keyBy('event_type');
        $clockIn = $events->get('clock_in');
        $clockOut = $events->get('clock_out');
        $revisions = AttendanceRevision::where('work_session_id', $session->id)
            ->with('revisedBy:id,name')->orderByDesc('revision_number')->get();
        $revisionDetails = $revisions->map(fn (AttendanceRevision $revision): array => [
            'actor' => $revision->revisedBy->name,
            'reason' => $revision->reason,
            'revised_at' => $revision->revised_at->toISOString(),
            'before' => ['start_at' => $revision->before_start_at->toISOString(), 'end_at' => $revision->before_end_at?->toISOString()],
            'after' => ['start_at' => $revision->after_start_at->toISOString(), 'end_at' => $revision->after_end_at?->toISOString()],
        ]);
        $returns = DB::table('return_assignments as a')->join('users as u', 'u.id', '=', 'a.selected_by_user_id')
            ->where('a.work_session_id', $session->id)->orderBy('a.selected_at')->orderBy('a.id')
            ->get([
                'a.id', 'a.selected_at', 'a.destination_type', 'a.selection_snapshot',
                'a.latitude', 'a.longitude', 'a.accuracy_meters', 'a.location_captured_at',
                'u.name as actor_name',
            ]);
        $lastSelection = null;
        $returnTimeline = $returns->map(function (object $assignment) use (&$lastSelection): array {
            $snapshot = json_decode($assignment->selection_snapshot, true, flags: JSON_THROW_ON_ERROR);
            $selection = [
                'destination' => $assignment->destination_type,
                'clock_out_by' => $assignment->destination_type === 'AST' ? 'Security' : ($snapshot['user_name'] ?? null),
                'vehicle' => trim(($snapshot['brand'] ?? '').' '.($snapshot['model'] ?? '')),
                'plate_number' => $snapshot['plate_number'] ?? null,
            ];
            $entry = [
                'id' => 'return-'.$assignment->id,
                'type' => $lastSelection === null ? 'drive_in' : 'return_reassigned',
                'recorded_at' => CarbonImmutable::parse($assignment->selected_at, 'UTC')->toISOString(),
                'actor' => ['name' => $snapshot['driver_name'] ?? $assignment->actor_name, 'role' => 'driver'],
                'selection' => $selection,
                'previous_selection' => $lastSelection,
                ...($assignment->latitude !== null && $assignment->longitude !== null ? [
                    'location' => [
                        'name' => null,
                        'source' => 'gps',
                        'latitude' => (float) $assignment->latitude,
                        'longitude' => (float) $assignment->longitude,
                        'accuracy_meters' => $assignment->accuracy_meters === null ? null : (float) $assignment->accuracy_meters,
                        'captured_at' => $assignment->location_captured_at === null
                            ? null
                            : CarbonImmutable::parse($assignment->location_captured_at, 'UTC')->toISOString(),
                    ],
                ] : []),
            ];
            $lastSelection = $selection;

            return $entry;
        });
        $timeline = collect([
            $clockIn ? $this->attendanceEvent($clockIn) : null,
            ...$returnTimeline,
            $clockOut ? $this->attendanceEvent($clockOut) : null,
            ...$revisionDetails->reverse()->values()->map(fn (array $revision): array => [
                'type' => 'correction',
                'recorded_at' => $revision['revised_at'],
                'actor' => ['name' => $revision['actor']],
                'correction' => ['reason' => $revision['reason'], 'before' => $revision['before'], 'after' => $revision['after']],
            ]),
        ])->filter()->sortBy('recorded_at', SORT_STRING)->values()->all();
        $canEdit = $request->user()->can('attendance.edit');

        return response()->json(['data' => [
            'service_date' => substr($session->service_date, 0, 10),
            'driver' => ['name' => $session->driver_name, 'nik' => $session->driver_nik],
            'status' => $session->recognized_end_at === null ? 'open' : 'completed',
            'times' => [
                'actual' => [
                    'start_at' => $clockIn ? CarbonImmutable::parse($clockIn->recorded_at, 'UTC')->toISOString() : null,
                    'end_at' => $clockOut ? CarbonImmutable::parse($clockOut->recorded_at, 'UTC')->toISOString() : null,
                ],
                'recognized' => $correction->times($session),
            ],
            'locations' => ['clock_in' => $clockIn?->location_name, 'clock_out' => $clockOut?->location_name],
            'correction_actions' => [
                'can_edit' => $canEdit,
                'revision' => $canEdit ? $correction->revision($session, $revisions->first()?->revision_number ?? 0) : null,
            ],
            'revisions' => $revisionDetails,
            'timeline' => $timeline,
        ]])->header('Cache-Control', 'no-store, private');
    }

    /** @return array<string, mixed> */
    private function attendanceEvent(object $event): array
    {
        return [
            'id' => (string) $event->id,
            'type' => $event->event_type,
            'recorded_at' => CarbonImmutable::parse($event->recorded_at, 'UTC')->toISOString(),
            'actor' => ['name' => $event->actor_name, 'role' => $event->actor_role],
            'location' => [
                'name' => $event->location_name,
                'source' => $event->location_source,
                'latitude' => (float) $event->latitude,
                'longitude' => (float) $event->longitude,
                'accuracy_meters' => $event->accuracy_meters === null ? null : (float) $event->accuracy_meters,
                'captured_at' => $event->location_captured_at === null ? null : CarbonImmutable::parse($event->location_captured_at, 'UTC')->toISOString(),
            ],
        ];
    }
}
