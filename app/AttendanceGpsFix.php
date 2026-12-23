<?php

namespace App;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final readonly class AttendanceGpsFix
{
    private const int MAX_AGE_SECONDS = 120;

    private const int CLOCK_SKEW_SECONDS = 30;

    public function __construct(
        public float $latitude,
        public float $longitude,
        public float $accuracy,
        public CarbonImmutable $capturedAt,
    ) {}

    public function validFor(CarbonImmutable $receivedAt): int
    {
        $age = $this->capturedAt->diffInSeconds($receivedAt);
        if ($age >= self::MAX_AGE_SECONDS || $age < -self::CLOCK_SKEW_SECONDS) {
            throw ValidationException::withMessages(['captured_at' => 'Waktu GPS sudah tidak berlaku. Periksa lokasi kembali.']);
        }

        return (int) floor(self::MAX_AGE_SECONDS - max($age, 0));
    }

    public function matches(object $event): bool
    {
        return $event->latitude !== null
            && $event->longitude !== null
            && $event->accuracy_meters !== null
            && $event->location_captured_at !== null
            && (float) $event->latitude === $this->latitude
            && (float) $event->longitude === $this->longitude
            && (float) $event->accuracy_meters === $this->accuracy
            && CarbonImmutable::parse($event->location_captured_at, 'UTC')->equalTo($this->capturedAt);
    }

    /** @return array{latitude: float, longitude: float, accuracy_meters: float, location_captured_at: string} */
    public function rawEvidence(): array
    {
        return [
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'accuracy_meters' => $this->accuracy,
            'location_captured_at' => $this->capturedAt->format('Y-m-d H:i:s.u'),
        ];
    }

    /** @param array{id: string, name: string, type: string, distance_meters: float, radius_meters: int} $location */
    public function evidence(array $location): array
    {
        return [
            'location_source' => 'gps',
            'location_id' => $location['id'],
            'location_name' => $location['name'],
            'location_type' => $location['type'],
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'accuracy_meters' => $this->accuracy,
            'distance_meters' => $location['distance_meters'],
            'radius_meters_snapshot' => $location['radius_meters'],
            'location_captured_at' => $this->capturedAt->format('Y-m-d H:i:s.u'),
        ];
    }
}
