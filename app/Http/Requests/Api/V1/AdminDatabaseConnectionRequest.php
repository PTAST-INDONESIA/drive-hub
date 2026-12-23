<?php

namespace App\Http\Requests\Api\V1;

use App\InstallationConfig;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminDatabaseConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'it';
    }

    protected function prepareForValidation(): void
    {
        $driver = is_string($this->input('driver')) ? strtolower(trim($this->input('driver'))) : $this->input('driver');
        $merge = ['driver' => $driver];

        foreach (['host', 'port', 'database', 'username'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $merge[$field] = $trimmed === '' ? null : $trimmed;
            }
        }

        if ($this->input('password') === '') {
            $merge['password'] = null;
        }

        $this->merge($merge);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $requiresPasswordConfirm = $this->routeIs('api.v1.admin.database.connection.update');
        $driver = (string) $this->input('driver');

        $common = [
            'driver' => ['required', Rule::in(InstallationConfig::SUPPORTED_DRIVERS)],
            'keep_existing_password' => ['nullable', 'boolean'],
        ];

        if ($requiresPasswordConfirm) {
            $common['current_password'] = ['required', 'string', 'max:72'];
        }

        if ($driver === 'sqlsrv') {
            return [
                ...$common,
                'host' => ['required', 'string', 'max:255', 'not_regex:/[\x00-\x1F\x7F]/'],
                'port' => ['nullable', 'integer', 'between:1,65535'],
                'database' => ['required', 'string', 'max:128', 'not_regex:/[\x00-\x1F\x7F]/'],
                'username' => ['nullable', 'string', 'max:128', 'not_regex:/[\x00-\x1F\x7F]/'],
                'password' => ['nullable', 'string', 'max:1024'],
                'encrypt' => ['nullable', 'boolean'],
                'trust_server_certificate' => ['nullable', 'boolean'],
                'login_timeout' => ['nullable', 'integer', 'between:3,60'],
            ];
        }

        return [
            ...$common,
            'database' => ['nullable', 'string', 'max:512', 'not_regex:/[\x00-\x1F\x7F]/'],
            'foreign_key_constraints' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'driver.required' => 'Pilih jenis database terlebih dahulu.',
            'driver.in' => 'Pilih jenis database SQLite atau SQL Server.',
            'host.required' => 'Host SQL Server wajib diisi.',
            'port.integer' => 'Port SQL Server harus berupa angka bulat.',
            'port.between' => 'Port SQL Server harus antara 1 dan 65535.',
            'database.required' => 'Nama database SQL Server wajib diisi.',
            'login_timeout.between' => 'Timeout koneksi harus antara 3 dan 60 detik.',
            'current_password.required' => 'Masukkan kata sandi akun IT Anda untuk konfirmasi.',
        ];
    }
}
