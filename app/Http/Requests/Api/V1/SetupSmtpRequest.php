<?php

namespace App\Http\Requests\Api\V1;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SetupSmtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (['host', 'username', 'from_address', 'from_name'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $merge[$field] = $trimmed === '' ? null : $trimmed;
            }
        }

        if ($this->input('password') === '') {
            $merge['password'] = null;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $senderRequired = $this->routeIs('api.v1.setup.smtp.test') ? 'nullable' : 'required';

        return [
            'host' => ['bail', 'required', 'string', 'max:253', function (string $attribute, mixed $value, Closure $fail): void {
                if (filter_var($value, FILTER_VALIDATE_IP) === false && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                    $fail('Isi host SMTP dengan nama server atau alamat IP.');
                }
            }],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', 'in:starttls,tls,none'],
            'username' => ['nullable', 'string', 'max:254', 'not_regex:/[\x00-\x1F\x7F]/', 'prohibited_if:encryption,none'],
            'password' => ['nullable', 'string', 'max:1024', 'prohibited_if:encryption,none'],
            'from_address' => [$senderRequired, 'email:rfc', 'max:254'],
            'from_name' => [$senderRequired, 'string', 'max:150', 'not_regex:/[\x00-\x1F\x7F]/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'host.required' => 'Isi host SMTP.',
            'port.required' => 'Isi port SMTP.',
            'port.integer' => 'Port harus berupa angka bulat.',
            'port.between' => 'Port harus antara 1 dan 65535.',
            'encryption.in' => 'Pilih mode enkripsi SMTP.',
            'username.prohibited_if' => 'Gunakan STARTTLS atau TLS untuk autentikasi SMTP.',
            'password.prohibited_if' => 'Kata sandi hanya bisa digunakan dengan STARTTLS atau TLS.',
            'from_address.required' => 'Isi alamat email pengirim.',
            'from_address.email' => 'Alamat email pengirim tidak valid.',
            'from_name.required' => 'Isi nama pengirim.',
        ];
    }
}
