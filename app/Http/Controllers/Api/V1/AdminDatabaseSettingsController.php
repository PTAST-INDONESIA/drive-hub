<?php

namespace App\Http\Controllers\Api\V1;

use App\AuditRecorder;
use App\DatabaseBackupManager;
use App\DatabaseConnectionManager;
use App\DatabaseMaintenanceManager;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureApplicationNotInstalled;
use App\Http\Requests\Api\V1\AdminDatabaseConnectionRequest;
use App\Http\Requests\Api\V1\ImportDatabaseRequest;
use App\InstallationConfig;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class AdminDatabaseSettingsController extends Controller
{
    public function __construct(
        public InstallationConfig $installation,
        public DatabaseConnectionManager $databaseManager,
        public DatabaseBackupManager $backupManager,
        public DatabaseMaintenanceManager $maintenanceManager,
    ) {}

    public function show(): JsonResponse
    {
        return $this->response($this->buildStatusPayload());
    }

    public function test(AdminDatabaseConnectionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $existing = $this->installation->read();
        $existingEncryptedPassword = is_string($existing['database']['encrypted_password'] ?? null)
            ? $existing['database']['encrypted_password']
            : null;
        $keepExistingPassword = $this->shouldKeepExistingPassword($validated, $existingEncryptedPassword);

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

    public function updateConnection(AdminDatabaseConnectionRequest $request): JsonResponse
    {
        $actor = $request->user();
        $validated = $request->validated();

        if (! Hash::check((string) $validated['current_password'], (string) $actor->getAuthPassword())) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi akun IT tidak sesuai.',
            ]);
        }

        $beforeSummary = $this->installation->publicDatabaseSummary();
        $existing = $this->installation->read();
        $existingEncryptedPassword = is_string($existing['database']['encrypted_password'] ?? null)
            ? $existing['database']['encrypted_password']
            : null;
        $keepExistingPassword = $this->shouldKeepExistingPassword($validated, $existingEncryptedPassword);

        $primarySetupAdmin = User::query()->where('is_setup_admin', true)->first()
            ?? ($this->installation->setupAdminNik() !== null
                ? User::query()->where('nik', $this->installation->setupAdminNik())->first()
                : null)
            ?? $actor;

        $primarySnapshot = $this->snapshotUser($primarySetupAdmin, forceSetupAdmin: true);
        $actorSnapshot = $this->snapshotUser($actor, forceSetupAdmin: $actor->id === $primarySetupAdmin->id);

        try {
            $configured = $this->databaseManager->configureAndMigrate(
                $validated,
                installed: true,
                setupAdminNik: $primarySnapshot['nik'],
                keepExistingPassword: $keepExistingPassword,
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422)->header('Cache-Control', 'no-store, private');
        }

        $requiresRelogin = false;
        $activeActor = null;
        $copiedSetupAdmin = false;

        $hasActiveIt = User::query()->where('role', 'it')->where('is_active', true)->exists();

        if (! $hasActiveIt) {
            $createdPrimary = $this->upsertItAccount($primarySnapshot);
            $copiedSetupAdmin = true;

            if ($actorSnapshot['nik'] === $primarySnapshot['nik']) {
                $activeActor = $createdPrimary;
            } else {
                $activeActor = $this->upsertItAccount($actorSnapshot);
            }
        } else {
            $matching = User::query()
                ->where('nik', $actorSnapshot['nik'])
                ->where('role', 'it')
                ->where('is_active', true)
                ->first();

            if ($matching !== null) {
                $activeActor = $matching;
            } else {
                $requiresRelogin = true;
            }
        }

        AuditRecorder::record(
            action: 'database.connection_updated',
            request: $request,
            actor: $activeActor,
            actorRole: $activeActor?->role ?? 'it',
            subjectType: 'database_connection',
            beforeValues: [
                'driver' => $beforeSummary['driver'],
                'host' => $beforeSummary['host'],
                'port' => $beforeSummary['port'],
                'database' => $beforeSummary['database'],
            ],
            afterValues: [
                'driver' => $configured['summary']['driver'],
                'host' => $configured['summary']['host'],
                'port' => $configured['summary']['port'],
                'database' => $configured['summary']['database'],
                'copied_setup_admin' => $copiedSetupAdmin,
            ],
        );

        if ($activeActor !== null) {
            Auth::guard('web')->login($activeActor, true);
            $request->session()->regenerate();
            $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($activeActor->getAuthPassword()));
            $request->session()->put('drivehub.auth_role', $activeActor->role);
        } else {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $payload = $this->buildStatusPayload();
        $payload['message'] = $requiresRelogin
            ? 'Koneksi database berhasil diubah. Silakan masuk kembali menggunakan akun IT yang terdaftar pada database tujuan.'
            : ($copiedSetupAdmin
                ? 'Koneksi database berhasil diubah, tabel otomatis dibuat, dan akun IT utama disalin ke database baru.'
                : 'Koneksi database berhasil diperbarui.');
        $payload['requires_relogin'] = $requiresRelogin;
        $payload['login_url'] = route('login');

        return $this->response($payload);
    }

    public function backup(Request $request): BinaryFileResponse|JsonResponse
    {
        $format = strtolower(trim((string) $request->query('format', 'zip')));

        if (! in_array($format, ['zip', 'sqlite'], true)) {
            return response()->json(['message' => 'Format backup harus zip atau sqlite.'], 422)
                ->header('Cache-Control', 'no-store, private');
        }

        try {
            $result = $format === 'sqlite'
                ? $this->backupManager->createSqliteBackup()
                : $this->backupManager->createZipBackup();
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422)
                ->header('Cache-Control', 'no-store, private');
        }

        AuditRecorder::record(
            action: 'database.backup_downloaded',
            request: $request,
            actor: $request->user(),
            subjectType: 'database_backup',
            afterValues: [
                'format' => $format,
                'driver' => DB::connection()->getDriverName(),
                'filename' => $result['filename'],
            ],
        );

        $contentType = $format === 'sqlite' ? 'application/vnd.sqlite3' : 'application/zip';

        return response()->download($result['path'], $result['filename'], [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend(true);
    }

    public function import(ImportDatabaseRequest $request): JsonResponse
    {
        $actor = $request->user();

        if (! Hash::check((string) $request->validated('current_password'), (string) $actor->getAuthPassword())) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi akun IT tidak sesuai.',
            ]);
        }

        $file = $request->file('file');
        $actorNik = (string) $actor->nik;
        $originalName = (string) $file->getClientOriginalName();
        $extension = strtolower($file->getClientOriginalExtension());
        $magic = @file_get_contents((string) $file->getRealPath(), false, null, 0, 16);

        $isSqlite = $magic === "SQLite format 3\0" || in_array($extension, ['sqlite', 'sqlite3', 'db'], true);
        $isZip = is_string($magic) && str_starts_with($magic, "PK\x03\x04") || $extension === 'zip';

        if (! $isZip && ! $isSqlite) {
            throw ValidationException::withMessages([
                'file' => 'Format file tidak didukung. Unggah file .zip atau .sqlite.',
            ]);
        }

        try {
            $result = $isSqlite && ! $isZip
                ? $this->backupManager->importSqliteBackup($file)
                : $this->backupManager->importZipBackup($file);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422)
                ->header('Cache-Control', 'no-store, private');
        }

        $matchingActor = User::query()
            ->where('nik', $actorNik)
            ->where('role', 'it')
            ->where('is_active', true)
            ->first();

        $requiresRelogin = $matchingActor === null;

        AuditRecorder::record(
            action: 'database.imported',
            request: $request,
            actor: $matchingActor,
            actorRole: $matchingActor?->role ?? 'it',
            subjectType: 'database_backup',
            afterValues: [
                'format' => $result['format'],
                'source_driver' => $result['source_driver'],
                'restored_rows' => $result['restored_rows'],
                'tables_restored' => $result['tables_restored'],
                'filename' => mb_substr($originalName, 0, 200),
            ],
        );

        if ($matchingActor !== null) {
            Auth::guard('web')->login($matchingActor, true);
            $request->session()->regenerate();
            $request->session()->put('password_hash_web', Auth::guard('web')->hashPasswordForCookie($matchingActor->getAuthPassword()));
            $request->session()->put('drivehub.auth_role', $matchingActor->role);
        } else {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $payload = $this->buildStatusPayload();
        $payload['message'] = $requiresRelogin
            ? 'Database berhasil diimpor. Silakan masuk kembali menggunakan akun IT dari database yang diimpor.'
            : 'Database berhasil diimpor dan seluruh data telah diperbarui.';
        $payload['requires_relogin'] = $requiresRelogin;
        $payload['login_url'] = route('login');
        $payload['import_result'] = $result;

        return $this->response($payload);
    }

    public function seedDemo(Request $request): JsonResponse
    {
        $actor = $request->user();
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
        ], [
            'current_password.required' => 'Masukkan kata sandi akun IT Anda untuk konfirmasi.',
        ]);

        if (! Hash::check((string) $validated['current_password'], (string) $actor->getAuthPassword())) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi akun IT tidak sesuai.',
            ]);
        }

        $result = $this->maintenanceManager->seedDemoData();
        $created = $result['created'];
        $totalCreated = array_sum($created);

        AuditRecorder::record(
            action: 'database.demo_seeded',
            request: $request,
            actor: $actor,
            subjectType: 'database_maintenance',
            afterValues: $created,
        );

        $payload = $this->buildStatusPayload();
        $payload['demo_result'] = $result;
        $payload['message'] = $totalCreated > 0
            ? sprintf(
                'Data contoh dimuat (%d lokasi, %d kendaraan, %d driver, %d user, %d staf). Kata sandi akun contoh: %s',
                $created['locations'],
                $created['vehicles'],
                $created['drivers'],
                $created['passengers'],
                $created['staff'],
                $result['default_password'],
            )
            : 'Seluruh data contoh master sudah tersedia.';

        return $this->response($payload);
    }

    public function clear(Request $request): JsonResponse
    {
        $actor = $request->user();
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
            'confirmation' => ['required', 'string', 'in:BERSIHKAN'],
        ], [
            'current_password.required' => 'Masukkan kata sandi akun IT Anda untuk konfirmasi.',
            'confirmation.required' => 'Ketik BERSIHKAN untuk melanjutkan.',
            'confirmation.in' => 'Ketik tepat BERSIHKAN (huruf kapital).',
        ]);

        if (! Hash::check((string) $validated['current_password'], (string) $actor->getAuthPassword())) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi akun IT tidak sesuai.',
            ]);
        }

        $actorNik = (string) $actor->nik;
        $result = $this->maintenanceManager->clearDatabase($actor);
        $preservedAdmin = $result['preserved_admin'];
        $actorSurvived = $result['actor_survived'];

        AuditRecorder::record(
            action: 'database.cleared',
            request: $request,
            actor: $actorSurvived ? $preservedAdmin : null,
            actorRole: 'it',
            subjectType: 'database_maintenance',
            afterValues: [
                'preserved_admin_nik' => $preservedAdmin->nik,
                'cleared_by_nik' => $actorNik,
            ],
        );

        if (! $actorSurvived) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $payload = $this->buildStatusPayload();
        $payload['requires_relogin'] = ! $actorSurvived;
        $payload['login_url'] = route('login');
        $payload['message'] = $actorSurvived
            ? 'Seluruh data database termasuk SMTP telah dibersihkan. Akun IT utama tetap dipertahankan.'
            : 'Database dibersihkan. Masuk kembali menggunakan akun IT utama.';

        return $this->response($payload);
    }

    public function openWizard(Request $request): JsonResponse
    {
        $actor = $request->user();

        $request->session()->put(EnsureApplicationNotInstalled::REOPEN_SESSION_KEY, [
            'user_id' => (int) $actor->id,
            'expires_at' => now('UTC')->addMinutes(30)->timestamp,
        ]);

        return $this->response([
            'url' => route('setup'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function shouldKeepExistingPassword(array $validated, ?string $existingEncryptedPassword): bool
    {
        if (($validated['driver'] ?? '') !== 'sqlsrv') {
            return false;
        }

        if (is_string($validated['password'] ?? null) && $validated['password'] !== '') {
            return false;
        }

        return (bool) ($validated['keep_existing_password'] ?? false) && $existingEncryptedPassword !== null;
    }

    /**
     * @return array{
     *     nik: string,
     *     name: string,
     *     email: ?string,
     *     password: string,
     *     is_setup_admin: bool
     * }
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

    /** @return array<string, mixed> */
    private function buildStatusPayload(): array
    {
        $summary = $this->installation->publicDatabaseSummary();
        $requirements = $this->databaseManager->serverRequirements();
        $connected = false;
        $serverVersion = null;
        $setupAdmin = null;

        try {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'sqlite') {
                $row = DB::selectOne('SELECT sqlite_version() AS version');
                $serverVersion = is_object($row) && isset($row->version) ? 'SQLite '.(string) $row->version : 'SQLite';
            } elseif ($driver === 'sqlsrv') {
                $row = DB::selectOne("SELECT CAST(SERVERPROPERTY('ProductVersion') AS NVARCHAR(128)) AS version");
                $serverVersion = is_object($row) && isset($row->version) ? 'SQL Server '.(string) $row->version : 'SQL Server';
            } else {
                DB::selectOne('SELECT 1 AS ok');
                $serverVersion = strtoupper($driver);
            }
            $connected = true;

            if (Schema::hasTable('users')) {
                $admin = DB::table('users')
                    ->select(['nik', 'name'])
                    ->where('is_setup_admin', true)
                    ->first();

                if ($admin === null && $this->installation->setupAdminNik() !== null) {
                    $admin = DB::table('users')
                        ->select(['nik', 'name'])
                        ->where('nik', $this->installation->setupAdminNik())
                        ->first();
                }

                if ($admin !== null) {
                    $setupAdmin = [
                        'nik' => (string) $admin->nik,
                        'name' => (string) $admin->name,
                    ];
                }
            }
        } catch (Throwable) {
            $connected = false;
        }

        return [
            'summary' => $summary,
            'default_sqlite_path' => $this->installation->defaultSqlitePath(),
            'connected' => $connected,
            'server_version' => $serverVersion,
            'drivers' => $requirements['drivers'],
            'setup_admin' => $setupAdmin,
        ];
    }

    /** @param array<string, mixed> $data */
    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
