<?php

namespace App\Http\Requests\Api\V1;

class StoreReturnDriveInRequest extends AttendanceGpsRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'driver';
    }

    /** @return array<string, list<string>> */
    protected function attendanceRules(): array
    {
        return [
            'work_session_id' => ['required', 'integer', 'min:1'],
            'expected_assignment_id' => $this->isMethod('PATCH') ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'destination_type' => ['required', 'in:AST,MESS'],
            'passenger_id' => ['required_if:destination_type,MESS', 'prohibited_if:destination_type,AST', 'nullable', 'integer', 'min:1'],
            'vehicle_id' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
