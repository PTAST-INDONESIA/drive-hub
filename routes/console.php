<?php

use App\Console\Commands\DispatchDailyAttendanceReport;
use App\Console\Commands\DispatchMonthlyAttendanceReport;
use App\InstallationConfig;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

Schedule::command(DispatchDailyAttendanceReport::class, ['--no-interaction'])
    ->everyMinute()
    ->withoutOverlapping(10)
    ->when(fn (): bool => app(InstallationConfig::class)->isInstalled());
Schedule::command(DispatchMonthlyAttendanceReport::class, ['--no-interaction'])
    ->everyMinute()
    ->withoutOverlapping(10)
    ->when(fn (): bool => app(InstallationConfig::class)->isInstalled());

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('drivehub:create-admin {--nik=} {--name=}', function (): int {
    if (User::query()->where('role', 'it')->exists()) {
        $this->error('Akun IT sudah tersedia. Gunakan pengelolaan akun yang berwenang.');

        return Command::FAILURE;
    }
    $nik = $this->option('nik') ?? $this->ask('NIK');
    $name = $this->option('name') ?? $this->ask('Nama');
    $nik = is_string($nik) ? trim($nik) : $nik;
    $name = is_string($name) ? trim($name) : $name;
    $identity = Validator::make(['nik' => $nik, 'name' => $name], [
        'nik' => ['required', 'string', 'max:50', 'unique:users,nik'],
        'name' => ['required', 'string', 'max:255'],
    ]);
    if ($identity->fails()) {
        $this->error($identity->errors()->first());

        return Command::FAILURE;
    }
    $password = $this->secret('Kata sandi (minimal 8 karakter)');
    $confirmation = $this->secret('Ulangi kata sandi');
    $validation = Validator::make(['password' => $password, 'password_confirmation' => $confirmation], [
        'password' => ['required', 'string', 'confirmed', Password::min(8),
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > 72) {
                    $fail('Kata sandi maksimal 72 byte.');
                }
            }],
    ]);
    if ($validation->fails()) {
        $this->error($validation->errors()->first());

        return Command::FAILURE;
    }
    DB::transaction(function () use ($nik, $name, $password): void {
        $account = new User(['nik' => trim($nik), 'name' => trim($name), 'password' => $password]);
        $account->forceFill(['role' => 'it', 'is_active' => true])->save();
        AuditLog::create([
            'action' => 'auth.initial_admin_created', 'subject_type' => User::class,
            'subject_id' => $account->getKey(), 'after_values' => ['nik' => $account->nik, 'role' => 'it'],
            'occurred_at' => now(),
        ]);
    });
    $this->info('Akun IT berhasil dibuat.');

    return Command::SUCCESS;
})->purpose('Create the first IT account using a hidden password prompt');
