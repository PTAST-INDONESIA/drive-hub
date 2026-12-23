<?php

namespace App\Http\Controllers\Api\V1;

use App\AuditRecorder;
use App\DatabaseConnectionManager;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApplicationNotInstalled;
use App\Http\Requests\Api\V1\CompleteSetupRequest;
use App\Http\Requests\Api\V1\SetupDatabaseRequest;
use App\Http\Requests\Api\V1\SetupSmtpRequest;
use App\InstallationConfig;
use App\Models\User;
use App\SmtpConnection;
use App\SystemBootstrap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SetupWizardController extends Controller
{
    public function __construct(
        public InstallationConfig $installation,
        public DatabaseConnectionManager $databaseManager,
        public SystemBootstrap $bootstrap,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $reopenMode = $this->isReopenMode($request);
        $requirements = $this->databaseManager->serverRequirements();
        $state = $this->installation->read();
        $databaseConfigured = $reopenMode || ($state !== null && is_array($state['database']));
        $databaseReady = $databaseConfigured && $this->databaseManager->isDatabaseMigrated();
        $smtp = $databaseReady ? $this->readSmtpSummary() : null;
        $admin = $reopenMode && $databaseReady ? $this->readPrimaryAdminSummary($request) : null;

        return $this->response([
            'installed' => $reopenMode,
            'reopen_mode' => $reopenMode,
            'back_url' => $reopenMode ? route('admin.workspace', ['role' => 'it', 'section' => 'database']) : null,
            'requirements' => $requirements,
            'default_sqlite_path' => $this->installation->defaultSqlitePath(),
            'database_configured' => $databaseConfigured,
            'database_ready' => $databaseReady,
            'database' => $databaseConfigured ? $this->installation->publicDatabaseSummary() : null,
            'smtp_configured' => $smtp !== null && $smtp['host'] !== null && $smtp['from_address'] !== null,
            'smtp' => $smtp,
            'admin' => $admin,
        ]);
    }

    public function testDatabase(SetupDatabaseRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $existing = $this->installation->read();
        $existingEncryptedPassword = is_string($existing['database']['encrypted_password'] ?? null)
            ? $existing['database']['encrypted_password']
            : null;
        $keepExistingPassword = $this->shouldKeepExistingDbPassword($validated, $existingEncryptedPassword);

        $result = $this->databaseManager->testConnection(
            $validated,
            $existingEncryptedPassword,
            $keepExistingPassword,
        );

        if (! $result['ok']) {
            return response()->json([
                'message' => $result['message'],
                'data' => $result,
            ], 422)->header('Cache-Control', 'no-store, private');
        }

        return $this->response($result);
    }

    public function configureDatabase(SetupDatabaseRequest $request): JsonResponse
    {
        $reopenMode = $this->isReopenMode($request);
        $validated = $request->validated();
        $existing = $this->installation->read();
        $existingEncryptedPassword = is_string($existing['database']['encrypted_password'] ?? null)
            ? $existing['database']['encrypted_password']
            : null;
        $keepExistingPassword = $this->shouldKeepExistingDbPassword($validated, $existingEncryptedPassword);

        $primarySnapshot = null;
        $actorSnapshot = null;
        if ($reopenMode && $request->user() instanceof User) {
            $actor = $request->user();
            $primary = User::query()->where('is_setup_admin', true)->first()
                ?? ($this->installation->setupAdminNik() !== null
                    ? User::query()->where('nik', $this->installation->setupAdminNik())->first()
                    : null)
                ?? $actor;
            $primarySnapshot = $this->snapshotUser($primary, true);
            $actorSnapshot = $this->snapshotUser($actor, $actor->id === $primary->id);
        }

        try {
            $result = $this->databaseManager->configureAndMigrate(
                $validated,
                installed: $reopenMode,
                setupAdminNik: $primarySnapshot['nik'] ?? null,
                keepExistingPassword: $keepExistingPassword,
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422)->header('Cache-Control', 'no-store, private');
        }

        if ($reopenMode && $primarySnapshot !== null && $actorSnapshot !== null) {
            $hasActiveIt = User::query()->where('role', 'it')->where('is_active', true)->exists();
            if (! $hasActiveIt) {
                $createdPrimary = $this->upsertItAccount($primarySnapshot);
                $syncedActor = $actorSnapshot['nik'] === $primarySnapshot['nik']
                    ? $createdPrimary
                    : $this->upsertItAccount($actorSnapshot);
                $this->refreshReopenActorSession($request, $syncedActor);
            } else {
                $matching = User::query()
                    ->where('nik', $actorSnapshot['nik'])
                    ->where('role', 'it')
                    ->where('is_active', true)
                    ->first();
                if ($matching !== null) {
                    $this->refreshReopenActorSession($request, $matching);
                }
            }
        }

        return $this->response([
            'message' => 'Database berhasil terhubung dan tabel sistem siap digunakan.',
            'database_ready' => true,
            'database' => $result['summary'],
            'server_version' => $result['probe']['server_version'],
        ]);
    }

    public function testSmtp(SetupSmtpRequest $request, SmtpConnection $connection): JsonResponse
    {
        $input = $request->validated();
        $username = $input['username'] ?? null;
        $password = $input['password'] ?? null;

        if ($username === null && $password !== null) {
            throw ValidationException::withMessages(['username' => 'Isi nama pengguna saat memakai kata sandi SMTP.']);
        }

        if ($username !== null && $password === null) {
            throw ValidationException::withMessages(['password' => 'Isi kata sandi untuk sambungan SMTP ini.']);
        }

        $failure = $connection->check($input['host'], (int) $input['port'], $input['encryption'], $username, $password);

        if ($failure !== null) {
            return response()->json(['message' => $failure], 422)->header('Cache-Control', 'no-store, private');
        }

        return $this->response([
            'message' => $username === null ? 'Koneksi SMTP berhasil.' : 'Koneksi dan autentikasi SMTP berhasil.',
        ]);
    }

    public function saveSmtp(SetupSmtpRequest $request): JsonResponse
    {
        if (! $this->databaseManager->isDatabaseMigrated()) {
            return response()->json([
                'message' => 'Selesaikan pengaturan database terlebih dahulu sebelum menyimpan Server SMTP.',
            ], 409)->header('Cache-Control', 'no-store, private');
        }

        $input = $request->validated();
        $username = $input['username'] ?? null;
        $password = $input['password'] ?? null;

        if ($username === null && $password !== null) {
            throw ValidationException::withMessages(['username' => 'Isi nama pengguna saat memakai kata sandi SMTP.']);
        }

        $this->bootstrap->ensureDefaults();
        $current = DB::table('smtp_settings')->where('id', 1)->first();
        $encryptedPassword = null;

        if ($username !== null) {
            if ($password !== null) {
                $encryptedPassword = Crypt::encryptString($password);
            } elseif ($current !== null && is_string($current->encrypted_password) && $current->encrypted_password !== '') {
                $encryptedPassword = $current->encrypted_password;
            } else {
                throw ValidationException::withMessages(['password' => 'Isi kata sandi untuk sambungan SMTP ini.']);
            }
        }

        DB::table('smtp_settings')->where('id', 1)->update([
            'host' => $input['host'],
            'port' => (int) $input['port'],
            'encryption' => $input['encryption'],
            'username' => $username,
            'encrypted_password' => $encryptedPassword,
            'from_address' => $input['from_address'],
            'from_name' => $input['from_name'],
            'revision' => ((int) ($current->revision ?? 1)) + 1,
            'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        return $this->response([
            'message' => 'Pengaturan Server SMTP berhasil disimpan.',
            'smtp' => $this->readSmtpSummary(),
        ]);
    }

    public function complete(CompleteSetupRequest $request): JsonResponse
    {
        if (! $this->databaseManager->isDatabaseMigrated()) {
            return response()->json([
                'message' => 'Database belum siap. Selesaikan langkah konfigurasi database terlebih dahulu.',
            ], 409)->header('Cache-Control', 'no-store, private');
        }

        $reopenMode = $this->isReopenMode($request);
        $validated = $request->validated();
        $nik = (string) $validated['nik'];
        $name = (string) $validated['name'];
        $password = is_string($validated['password'] ?? null) && $validated['password'] !== ''
            ? $validated['password']
            : null;
        $autoLogin = array_key_exists('auto_login', $validated) ? (bool) $validated['auto_login'] : true;

        if ($reopenMode) {
            $actor = $request->user();
            $primary = User::query()->where('is_setup_admin', true)->first()
                ?? ($this->installation->setupAdminNik() !== null
                    ? User::query()->where('nik', $this->installation->setupAdminNik())->first()
                    : null)
                ?? $actor;

            $admin = DB::transaction(function () use ($request, $primary, $nik, $name, $password): User {
                $conflict = User::query()
                    ->where('nik', $nik)
                    ->when($primary !== null, fn ($q) => $q->where('id', '!=', $primary->id))
                    ->exists();

                if ($conflict) {
                    throw ValidationException::withMessages(['nik' => 'NIK sudah digunakan akun lain.']);
                }

                $target = $primary ?? new User;
                $attributes = [
                    'nik' => $nik,
                    'name' => $name,
                    'role' => 'it',
                    'is_active' => true,
                    'is_setup_admin' => true,
                ];
                if ($password !== null) {
                    $attributes['password'] = Hash::make($password);
                }

                $target->forceFill($attributes)->save();
                $this->bootstrap->ensureDefaults($target->id);

                AuditRecorder::record(
                    action: 'master.accounts.updated',
                    request: $request,
                    actor: $request->user() ?? $target,
                    subjectType: User::class,
                    subjectId: $target->getKey(),
                    afterValues: [
                        'nik' => $target->nik,
                        'name' => $target->name,
                        'password_changed' => $password !== null,
                        'via' => 'setup_wizard',
                    ],
                );

                return $target;
            }, 3);

            $this->installation->markInstalled($admin->nik);
            $request->session()->forget(EnsureApplicationNotInstalled::REOPEN_SESSION_KEY);

            if ($actor !== null && (int) $actor->id === (int) $admin->id) {
                Auth::guard('web')->login($admin, true);
                $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($admin->getAuthPassword()));
            }

            return response()->json([
                'data' => [
                    'message' => 'Pengaturan Setup Wizard berhasil disimpan.',
                    'admin' => [
                        'id' => (string) $admin->id,
                        'nik' => $admin->nik,
                        'name' => $admin->name,
                        'role' => $admin->role,
                    ],
                    'auto_logged_in' => true,
                    'reopen_mode' => true,
                    'redirect_url' => route('admin.workspace', ['role' => 'it', 'section' => 'database']),
                ],
            ], 200)->header('Cache-Control', 'no-store, private');
        }

        $admin = DB::transaction(function () use ($request, $nik, $name, $password): User {
            if (User::query()->where('nik', $nik)->exists()) {
                throw ValidationException::withMessages(['nik' => 'NIK sudah terdaftar di database ini. Gunakan NIK lain.']);
            }

            $user = new User;
            $user->forceFill([
                'nik' => $nik,
                'name' => $name,
                'password' => Hash::make((string) $password),
                'role' => 'it',
                'is_active' => true,
                'is_setup_admin' => true,
                'must_change_password' => false,
            ])->save();

            $this->bootstrap->ensureDefaults($user->id);

            AuditRecorder::record(
                action: 'auth.initial_admin_created',
                request: $request,
                actor: $user,
                subjectType: User::class,
                subjectId: $user->getKey(),
                afterValues: [
                    'nik' => $user->nik,
                    'name' => $user->name,
                    'database_driver' => (string) config('database.default'),
                ],
            );

            return $user;
        }, 3);

        $this->installation->markInstalled($admin->nik);

        if ($autoLogin) {
            Auth::guard('web')->login($admin, true);
            $request->session()->regenerate();
            $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($admin->getAuthPassword()));
            $request->session()->put('drivehub.auth_role', $admin->role);
        }

        return response()->json([
            'data' => [
                'message' => 'Setup awal AST DriveHub selesai. Halaman setup kini terkunci permanen.',
                'admin' => [
                    'id' => (string) $admin->id,
                    'nik' => $admin->nik,
                    'name' => $admin->name,
                    'role' => $admin->role,
                ],
                'auto_logged_in' => $autoLogin,
                'reopen_mode' => false,
                'redirect_url' => $autoLogin
                    ? route('admin.workspace', ['role' => 'it'])
                    : route('login'),
            ],
        ], 201)->header('Cache-Control', 'no-store, private');
    }

    public function closeReopen(Request $request): JsonResponse
    {
        $request->session()->forget(EnsureApplicationNotInstalled::REOPEN_SESSION_KEY);

        return $this->response([
            'redirect_url' => route('admin.workspace', ['role' => 'it', 'section' => 'database']),
        ]);
    }

    private function isReopenMode(Request $request): bool
    {
        return $this->installation->isInstalled() && EnsureApplicationNotInstalled::hasValidReopenSession($request);
    }

    /** @param array<string, mixed> $validated */
    private function shouldKeepExistingDbPassword(array $validated, ?string $existingEncryptedPassword): bool
    {
        if (($validated['driver'] ?? '') !== 'sqlsrv') {
            return false;
        }

        if (is_string($validated['password'] ?? null) && $validated['password'] !== '') {
            return false;
        }

        return (bool) ($validated['keep_existing_password'] ?? false) && $existingEncryptedPassword !== null;
    }

    /** @return array{nik: string, name: string}|null */
    private function readPrimaryAdminSummary(Request $request): ?array
    {
        try {
            $primary = User::query()->where('is_setup_admin', true)->first()
                ?? ($this->installation->setupAdminNik() !== null
                    ? User::query()->where('nik', $this->installation->setupAdminNik())->first()
                    : null)
                ?? $request->user();
        } catch (Throwable) {
            return null;
        }

        if (! $primary instanceof User) {
            return null;
        }

        return [
            'nik' => (string) $primary->nik,
            'name' => (string) $primary->name,
        ];
    }

    /**
     * @return array{nik: string, name: string, email: ?string, password: string, is_setup_admin: bool}
     */
    private function snapshotUser(User $user, bool $forceSetupAdmin): array
    {
        return [
            'nik' => (string) $user->nik,
            'name' => (string) $user->name,
            'email' => is_string($user->email) ? $user->email : null,
            'password' => (string) $user->getAuthPassword(),
            'is_setup_admin' => $forceSetupAdmin || (bool) $user->is_setup_admin,
        ];
    }

    /**
     * @param  array{nik: string, name: string, email: ?string, password: string, is_setup_admin: bool}  $snapshot
     */
    private function upsertItAccount(array $snapshot): User
    {
        $existing = User::query()->where('nik', $snapshot['nik'])->first();
        if ($existing !== null) {
            $existing->forceFill([
                'name' => $snapshot['name'],
                'role' => 'it',
                'is_active' => true,
                'is_setup_admin' => $existing->is_setup_admin || $snapshot['is_setup_admin'],
            ])->save();

            return $existing;
        }

        $now = now('UTC')->format('Y-m-d H:i:s');
        $id = DB::table('users')->insertGetId([
            'nik' => $snapshot['nik'],
            'name' => $snapshot['name'],
            'email' => $snapshot['email'],
            'password' => $snapshot['password'],
            'role' => 'it',
            'is_active' => true,
            'is_setup_admin' => $snapshot['is_setup_admin'],
            'must_change_password' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return User::query()->findOrFail($id);
    }

    private function refreshReopenActorSession(Request $request, User $actor): void
    {
        Auth::guard('web')->login($actor, true);
        $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($actor->getAuthPassword()));
        $request->session()->put('drivehub.auth_role', $actor->role);
        $request->session()->put(EnsureApplicationNotInstalled::REOPEN_SESSION_KEY, [
            'user_id' => (int) $actor->id,
            'expires_at' => now('UTC')->addMinutes(30)->timestamp,
        ]);
    }

    /**
     * @return array{
     *     host: ?string,
     *     port: int,
     *     encryption: string,
     *     username: ?string,
     *     from_address: ?string,
     *     from_name: ?string,
     *     has_password: bool
     * }|null
     */
    private function readSmtpSummary(): ?array
    {
        try {
            $settings = DB::table('smtp_settings')->where('id', 1)->first();
        } catch (Throwable) {
            return null;
        }

        if ($settings === null) {
            return null;
        }

        return [
            'host' => is_string($settings->host) ? $settings->host : null,
            'port' => (int) $settings->port,
            'encryption' => (string) $settings->encryption,
            'username' => is_string($settings->username) ? $settings->username : null,
            'from_address' => is_string($settings->from_address) ? $settings->from_address : null,
            'from_name' => is_string($settings->from_name) ? $settings->from_name : null,
            'has_password' => is_string($settings->encrypted_password) && $settings->encrypted_password !== '',
        ];
    }

    /** @param array<string, mixed> $data */
    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
