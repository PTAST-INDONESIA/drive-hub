<?php

namespace App\Http\Resources\Api\V1;

use App\Models\AttendanceRevision;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminDailyAttendanceReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        ['session' => $session, 'events' => $events, 'assignments' => $assignments, 'revisions' => $revisions] = $this->resource;
        $clockIn = $events->get('clock_in');
        $clockOut = $events->get('clock_out');
        $elapsed = $clockIn && $clockOut
            ? CarbonImmutable::parse($clockIn->recorded_at, 'UTC')->diffInMinutes(CarbonImmutable::parse($clockOut->recorded_at, 'UTC'))
            : null;
        $includeEvidence = $request->user()->can('attendance.view');

        return (new AdminAttendanceReportResource($session))->resolve($request) + [
            'recorded' => [
                'start_at' => $this->timestamp($clockIn?->recorded_at),
                'end_at' => $this->timestamp($clockOut?->recorded_at),
                'duration_minutes' => $elapsed !== null && $elapsed >= 0 ? (int) floor($elapsed) : null,
            ],
            'can_view_location_evidence' => $includeEvidence,
            'events' => [
                'clock_in' => $this->event($clockIn, $includeEvidence),
                'clock_out' => $this->event($clockOut, $includeEvidence),
            ],
            'assignments' => $assignments->map(function (object $assignment) use ($includeEvidence): array {
                $snapshot = json_decode($assignment->selection_snapshot, true, flags: JSON_THROW_ON_ERROR);
                $hasLocation = $assignment->latitude !== null && $assignment->longitude !== null;

                return [
                    'id' => 'return-'.$assignment->id,
                    'destination' => $assignment->destination_type,
                    'recipient' => $assignment->destination_type === 'AST' ? 'Security' : ($snapshot['user_name'] ?? null),
                    'vehicle' => trim(($snapshot['brand'] ?? '').' '.($snapshot['model'] ?? '')),
                    'plate_number' => $snapshot['plate_number'] ?? null,
                    'selected_by' => $snapshot['driver_name'] ?? $assignment->actor_name,
                    'selected_at' => $this->timestamp($assignment->selected_at),
                    'superseded_at' => $this->timestamp($assignment->superseded_at),
                    ...($hasLocation ? ['source' => 'gps'] : []),
                    ...($includeEvidence && $hasLocation ? ['evidence' => [
                        'latitude' => (float) $assignment->latitude,
                        'longitude' => (float) $assignment->longitude,
                        'accuracy_meters' => $assignment->accuracy_meters === null ? null : (float) $assignment->accuracy_meters,
                        'distance_meters' => null,
                        'radius_meters' => null,
                        'captured_at' => $this->timestamp($assignment->location_captured_at),
                    ]] : []),
                ];
            })->all(),
            'revisions' => $revisions->map(fn (AttendanceRevision $revision): array => [
                'number' => $revision->revision_number,
                'actor' => $revision->revisedBy->name,
                'reason' => $revision->reason,
                'revised_at' => $revision->revised_at->toISOString(),
                'before' => ['start_at' => $revision->before_start_at->toISOString(), 'end_at' => $revision->before_end_at?->toISOString()],
                'after' => ['start_at' => $revision->after_start_at->toISOString(), 'end_at' => $revision->after_end_at?->toISOString()],
            ])->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function event(?object $event, bool $includeEvidence): ?array
    {
        if ($event === null) {
            return null;
        }

        return [
            'id' => (string) $event->id,
            'actor' => ['name' => $event->actor_name, 'role' => $event->actor_role],
            'location' => $event->location_name,
            'source' => $event->location_source,
            'recorded_at' => $this->timestamp($event->recorded_at),
            'received_at' => $this->timestamp($event->received_at),
            'offline' => (bool) $event->recorded_offline,
            ...($includeEvidence ? ['evidence' => [
                'latitude' => (float) $event->latitude,
                'longitude' => (float) $event->longitude,
                'accuracy_meters' => $event->accuracy_meters === null ? null : (float) $event->accuracy_meters,
                'distance_meters' => $event->distance_meters === null ? null : (float) $event->distance_meters,
                'radius_meters' => $event->radius_meters_snapshot === null ? null : (int) $event->radius_meters_snapshot,
                'captured_at' => $this->timestamp($event->location_captured_at),
            ]] : []),
        ];
    }

    private function timestamp(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toISOString();
    }
}
