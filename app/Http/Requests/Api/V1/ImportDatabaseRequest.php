<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ImportDatabaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'it';
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:102400'],
            'current_password' => ['required', 'string', 'max:72'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'file.required' => 'Pilih file backup terlebih dahulu.',
            'file.file' => 'Berkas backup tidak valid.',
            'file.max' => 'Ukuran file backup maksimal 100 MB.',
            'current_password.required' => 'Masukkan kata sandi akun IT Anda untuk konfirmasi.',
        ];
    }
}
