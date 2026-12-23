<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Middleware\EnsureApplicationNotInstalled;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class CompleteSetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['nik', 'name'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }

        if ($this->input('password') === '') {
            $this->merge(['password' => null, 'password_confirmation' => null]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $reopenMode = EnsureApplicationNotInstalled::hasValidReopenSession($this);

        return [
            'nik' => ['required', 'string', 'max:50', 'not_regex:/[\x00-\x1F\x7F]/'],
            'name' => ['required', 'string', 'max:255', 'not_regex:/[\x00-\x1F\x7F]/'],
            'password' => ['bail', $reopenMode ? 'nullable' : 'required', 'string', 'min:8', 'max:72', 'confirmed', function (string $attribute, string $value, Closure $fail): void {
                if (strlen($value) > 72) {
                    $fail('Kata sandi maksimal 72 byte.');
                }
                if (str_contains($value, "\0")) {
                    $fail('Kata sandi mengandung karakter yang tidak didukung.');
                }
            }],
            'auto_login' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'nik.required' => 'NIK akun IT wajib diisi.',
            'nik.max' => 'NIK maksimal 50 karakter.',
            'name.required' => 'Nama lengkap wajib diisi.',
            'name.max' => 'Nama lengkap maksimal 255 karakter.',
            'password.required' => 'Kata sandi wajib diisi.',
            'password.min' => 'Kata sandi minimal 8 karakter.',
            'password.max' => 'Kata sandi maksimal 72 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak sesuai.',
        ];
    }
}
