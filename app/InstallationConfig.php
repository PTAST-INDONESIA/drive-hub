<?php

namespace App;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class InstallationConfig
{
    public const int FORMAT_VERSION = 1;

    /** @var list<string> */
    public const array SUPPORTED_DRIVERS = ['sqlite', 'sqlsrv'];

    public function path(): string
    {
        $configured = config('drivehub.installation_path');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return storage_path('app/private/installation.json');
    }

    public function defaultSqlitePath(): string
    {
        $configured = config('drivehub.default_sqlite_path');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return storage_path('app/private/drivehub.sqlite');
    }

    public function hasInstallationFile(): bool
    {
        return is_file($this->path());
    }

    /**
     * @return array{
     *     version: int,
     *     installed: bool,
     *     installed_at: ?string,
     *     setup_admin_nik: ?string,
     *     database: ?array<string, mixed>,
     *     updated_at: ?string
     * }|null
     */
    public function read(): ?array
    {
        $path = $this->path();

        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);

        if ($raw === false || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null;
        }

        $database = isset($decoded['database']) && is_array($decoded['database'])
            ? $decoded['database']
            : null;

        return [
            'version' => (int) ($decoded['version'] ?? self::FORMAT_VERSION),
            'installed' => (bool) ($decoded['installed'] ?? false),
            'installed_at' => is_string($decoded['installed_at'] ?? null) ? $decoded['installed_at'] : null,
            'setup_admin_nik' => is_string($decoded['setup_admin_nik'] ?? null) ? $decoded['setup_admin_nik'] : null,
            'database' => $database,
            'updated_at' => is_string($decoded['updated_at'] ?? null) ? $decoded['updated_at'] : null,
        ];
    }

    public function isInstalled(): bool
    {
        $state = $this->read();

        if ($state !== null) {
            return $state['installed'];
        }

        return $this->hasExistingInstalledDatabase();
    }

    public function setupAdminNik(): ?string
    {
        $state = $this->read();

        return $state['setup_admin_nik'] ?? null;
    }

    /**
     * Normalize and validate SQLite or SQL Server database input into the persisted array shape.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalizeDatabaseInput(
        #[SensitiveParameter] array $input,
        #[SensitiveParameter] ?string $existingEncryptedPassword = null,
        bool $keepExistingPassword = false,
    ): array {
        $driver = strtolower(trim((string) ($input['driver'] ?? '')));

        if (! in_array($driver, self::SUPPORTED_DRIVERS, true)) {
            throw new InvalidArgumentException('Driver database tidak didukung. Gunakan sqlite atau sqlsrv.');
        }

        if ($driver === 'sqlite') {
            $rawDatabase = trim((string) ($input['database'] ?? ''));
            $databasePath = $rawDatabase !== '' ? $rawDatabase : $this->defaultSqlitePath();

            if (str_contains($databasePath, "\0")) {
                throw new InvalidArgumentException('Path file database SQLite tidak valid.');
            }

            return [
                'driver' => 'sqlite',
                'database' => $this->resolveSqlitePath($databasePath),
                'foreign_key_constraints' => $this->toBoolean($input['foreign_key_constraints'] ?? true, true),
            ];
        }

        $host = trim((string) ($input['host'] ?? ''));
        $database = trim((string) ($input['database'] ?? ''));

        if ($host === '') {
            throw new InvalidArgumentException('Host SQL Server wajib diisi.');
        }

        if ($database === '') {
            throw new InvalidArgumentException('Nama database SQL Server wajib diisi.');
        }

        $rawPort = $input['port'] ?? null;
        $port = is_scalar($rawPort) && trim((string) $rawPort) !== '' ? trim((string) $rawPort) : null;

        $rawUsername = $input['username'] ?? null;
        $username = is_scalar($rawUsername) && trim((string) $rawUsername) !== '' ? trim((string) $rawUsername) : null;

        $encryptedPassword = null;

        if ($keepExistingPassword) {
            $encryptedPassword = $existingEncryptedPassword;
        } else {
            $rawPassword = $input['password'] ?? null;

            if (is_string($rawPassword) && $rawPassword !== '') {
                $encryptedPassword = Crypt::encryptString($rawPassword);
            }
        }

        $timeout = (int) ($input['login_timeout'] ?? 15);
        $timeout = max(3, min(60, $timeout));

        return [
            'driver' => 'sqlsrv',
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'encrypted_password' => $encryptedPassword,
            'encrypt' => $this->toBoolean($input['encrypt'] ?? true, true),
            'trust_server_certificate' => $this->toBoolean($input['trust_server_certificate'] ?? false, false),
            'login_timeout' => $timeout,
        ];
    }

    /**
     * Persist runtime database configuration while encrypting credentials with APP_KEY.
     *
     * @param  array<string, mixed>  $databaseInput
     * @return array{
     *     version: int,
     *     installed: bool,
     *     installed_at: ?string,
     *     setup_admin_nik: ?string,
     *     database: array<string, mixed>,
     *     updated_at: string
     * }
     */
    public function saveDatabaseConfig(
        #[SensitiveParameter] array $databaseInput,
        ?bool $installed = null,
        ?string $setupAdminNik = null,
        bool $keepExistingPassword = false,
    ): array {
        $existing = $this->read();
        $existingPassword = is_string($existing['database']['encrypted_password'] ?? null)
            ? $existing['database']['encrypted_password']
            : null;

        $normalized = $this->normalizeDatabaseInput($databaseInput, $existingPassword, $keepExistingPassword);
        $now = now('UTC')->toIso8601String();
        $isInstalled = $installed ?? ($existing['installed'] ?? false);

        $state = [
            'version' => self::FORMAT_VERSION,
            'installed' => $isInstalled,
            'installed_at' => $isInstalled
                ? ($existing['installed_at'] ?? $now)
                : null,
            'setup_admin_nik' => $setupAdminNik ?? ($existing['setup_admin_nik'] ?? null),
            'database' => $normalized,
            'updated_at' => $now,
        ];

        $this->write($state);

        return $state;
    }

    /**
     * Lock installation as completed and store the primary setup IT account NIK.
     *
     * @param  array<string, mixed>|null  $databaseInput
     * @return array{
     *     version: int,
     *     installed: bool,
     *     installed_at: string,
     *     setup_admin_nik: string,
     *     database: ?array<string, mixed>,
     *     updated_at: string
     * }
     */
    public function markInstalled(string $setupAdminNik, #[SensitiveParameter] ?array $databaseInput = null): array
    {
        $nik = trim($setupAdminNik);

        if ($nik === '') {
            throw new InvalidArgumentException('NIK akun IT utama wajib diisi.');
        }

        $existing = $this->read();
        $database = $existing['database'] ?? null;

        if ($databaseInput !== null) {
            $existingPassword = is_string($database['encrypted_password'] ?? null)
                ? $database['encrypted_password']
                : null;
            $database = $this->normalizeDatabaseInput($databaseInput, $existingPassword, false);
        }

        $now = now('UTC')->toIso8601String();
        $state = [
            'version' => self::FORMAT_VERSION,
            'installed' => true,
            'installed_at' => $existing['installed_at'] ?? $now,
            'setup_admin_nik' => $nik,
            'database' => $database,
            'updated_at' => $now,
        ];

        $this->write($state);

        return $state;
    }

    /**
     * Build a Laravel config/database.php connection array from stored runtime config.
     *
     * @param  array<string, mixed>  $storedDatabase
     * @return array<string, mixed>
     */
    public function buildConnectionConfig(#[SensitiveParameter] array $storedDatabase): array
    {
        $driver = strtolower(trim((string) ($storedDatabase['driver'] ?? '')));

        if (! in_array($driver, self::SUPPORTED_DRIVERS, true)) {
            throw new InvalidArgumentException('Driver database tidak didukung.');
        }

        $base = config("database.connections.{$driver}");
        $baseConfig = is_array($base) ? $base : [];

        if ($driver === 'sqlite') {
            $databasePath = $this->resolveSqlitePath((string) ($storedDatabase['database'] ?? $this->defaultSqlitePath()));

            return array_merge($baseConfig, [
                'driver' => 'sqlite',
                'url' => null,
                'database' => $databasePath,
                'prefix' => '',
                'foreign_key_constraints' => $this->toBoolean($storedDatabase['foreign_key_constraints'] ?? true, true),
            ]);
        }

        $password = $this->decryptStoredPassword($storedDatabase);

        return array_merge($baseConfig, [
            'driver' => 'sqlsrv',
            'url' => null,
            'host' => (string) ($storedDatabase['host'] ?? 'localhost'),
            'port' => $storedDatabase['port'] ?? null,
            'database' => (string) ($storedDatabase['database'] ?? ''),
            'username' => $storedDatabase['username'] ?? null,
            'password' => $password,
            'charset' => (string) ($baseConfig['charset'] ?? 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'encrypt' => $this->toBoolean($storedDatabase['encrypt'] ?? true, true) ? 'yes' : 'no',
            'trust_server_certificate' => $this->toBoolean($storedDatabase['trust_server_certificate'] ?? false, false) ? 'yes' : 'no',
            'login_timeout' => (int) ($storedDatabase['login_timeout'] ?? 15),
        ]);
    }

    /**
     * Apply stored runtime database configuration into Laravel's active config container.
     */
    public function applyRuntimeDatabaseConfig(bool $force = false): bool
    {
        if (! $force && ! config('drivehub.allow_runtime_database_override', true)) {
            return false;
        }

        $state = $this->read();

        if ($state === null || ! is_array($state['database'])) {
            return false;
        }

        $driver = strtolower(trim((string) ($state['database']['driver'] ?? '')));

        if (! in_array($driver, self::SUPPORTED_DRIVERS, true)) {
            return false;
        }

        $connectionConfig = $this->buildConnectionConfig($state['database']);
        $previousDefault = config('database.default');

        config([
            'database.default' => $driver,
            "database.connections.{$driver}" => $connectionConfig,
        ]);

        if (app()->resolved('db')) {
            if (is_string($previousDefault) && $previousDefault !== '' && $previousDefault !== $driver) {
                DB::purge($previousDefault);
            }
            DB::purge($driver);
        }

        return true;
    }

    /**
     * Return a safe, non-sensitive summary of the active database configuration.
     *
     * @return array{
     *     source: 'runtime'|'env',
     *     driver: string,
     *     database: ?string,
     *     host: ?string,
     *     port: ?string,
     *     username: ?string,
     *     has_password: bool,
     *     encrypt: ?bool,
     *     trust_server_certificate: ?bool,
     *     login_timeout: ?int,
     *     foreign_key_constraints: ?bool
     * }
     */
    public function publicDatabaseSummary(): array
    {
        $state = $this->read();

        if ($state !== null && is_array($state['database'])) {
            $database = $state['database'];
            $driver = (string) ($database['driver'] ?? '');

            if ($driver === 'sqlite') {
                return [
                    'source' => 'runtime',
                    'driver' => 'sqlite',
                    'database' => is_string($database['database'] ?? null) ? $database['database'] : null,
                    'host' => null,
                    'port' => null,
                    'username' => null,
                    'has_password' => false,
                    'encrypt' => null,
                    'trust_server_certificate' => null,
                    'login_timeout' => null,
                    'foreign_key_constraints' => $this->toBoolean($database['foreign_key_constraints'] ?? true, true),
                ];
            }

            return [
                'source' => 'runtime',
                'driver' => $driver,
                'database' => is_string($database['database'] ?? null) ? $database['database'] : null,
                'host' => is_string($database['host'] ?? null) ? $database['host'] : null,
                'port' => is_scalar($database['port'] ?? null) ? (string) $database['port'] : null,
                'username' => is_string($database['username'] ?? null) ? $database['username'] : null,
                'has_password' => is_string($database['encrypted_password'] ?? null) && $database['encrypted_password'] !== '',
                'encrypt' => $this->toBoolean($database['encrypt'] ?? true, true),
                'trust_server_certificate' => $this->toBoolean($database['trust_server_certificate'] ?? false, false),
                'login_timeout' => (int) ($database['login_timeout'] ?? 15),
                'foreign_key_constraints' => null,
            ];
        }

        $driver = (string) config('database.default', '');
        $connection = config("database.connections.{$driver}");
        $connectionConfig = is_array($connection) ? $connection : [];

        if ($driver === 'sqlite') {
            return [
                'source' => 'env',
                'driver' => 'sqlite',
                'database' => is_string($connectionConfig['database'] ?? null) ? $connectionConfig['database'] : null,
                'host' => null,
                'port' => null,
                'username' => null,
                'has_password' => false,
                'encrypt' => null,
                'trust_server_certificate' => null,
                'login_timeout' => null,
                'foreign_key_constraints' => $this->toBoolean($connectionConfig['foreign_key_constraints'] ?? true, true),
            ];
        }

        $password = $connectionConfig['password'] ?? null;

        return [
            'source' => 'env',
            'driver' => $driver,
            'database' => is_string($connectionConfig['database'] ?? null) ? $connectionConfig['database'] : null,
            'host' => is_string($connectionConfig['host'] ?? null) ? $connectionConfig['host'] : null,
            'port' => is_scalar($connectionConfig['port'] ?? null) && (string) $connectionConfig['port'] !== ''
                ? (string) $connectionConfig['port']
                : null,
            'username' => is_string($connectionConfig['username'] ?? null) && $connectionConfig['username'] !== ''
                ? $connectionConfig['username']
                : null,
            'has_password' => is_string($password) && $password !== '',
            'encrypt' => $driver === 'sqlsrv'
                ? $this->toBoolean($connectionConfig['encrypt'] ?? true, true)
                : null,
            'trust_server_certificate' => $driver === 'sqlsrv'
                ? $this->toBoolean($connectionConfig['trust_server_certificate'] ?? false, false)
                : null,
            'login_timeout' => $driver === 'sqlsrv' ? (int) ($connectionConfig['login_timeout'] ?? 15) : null,
            'foreign_key_constraints' => null,
        ];
    }

    public function ensureSqliteFileExists(string $path): void
    {
        $resolved = $this->resolveSqlitePath($path);

        if ($resolved === ':memory:') {
            return;
        }

        $directory = dirname($resolved);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Gagal membuat direktori penyimpanan SQLite.');
        }

        if (! is_file($resolved) && @touch($resolved) === false) {
            throw new RuntimeException('Gagal membuat file database SQLite.');
        }
    }

    public function resolveSqlitePath(string $path): string
    {
        $trimmed = trim($path);

        if ($trimmed === '' || $trimmed === ':memory:') {
            return $trimmed === ':memory:' ? ':memory:' : $this->defaultSqlitePath();
        }

        if (
            str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $trimmed) === 1
        ) {
            return $trimmed;
        }

        return base_path($trimmed);
    }

    public function resetInstallationFile(): void
    {
        $path = $this->path();

        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function hasExistingInstalledDatabase(): bool
    {
        $driver = config('database.default');

        if (! is_string($driver) || trim($driver) === '') {
            return false;
        }

        // Fast-exit when .env leaves database unconfigured (avoids slow TCP timeouts before /setup).
        if ($driver === 'sqlsrv') {
            $host = (string) config('database.connections.sqlsrv.host', '');
            $database = (string) config('database.connections.sqlsrv.database', '');
            if ($host === '' || $database === '' || ($host === 'localhost' && $database === 'laravel')) {
                return false;
            }
        }

        if ($driver === 'sqlite') {
            $database = (string) config('database.connections.sqlite.database', '');
            if ($database === '' || ($database !== ':memory:' && ! is_file($database))) {
                return false;
            }
        }

        try {
            if (! Schema::hasTable('users')) {
                return false;
            }

            return DB::table('users')->where('role', 'it')->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $storedDatabase
     */
    private function decryptStoredPassword(#[SensitiveParameter] array $storedDatabase): ?string
    {
        $encrypted = $storedDatabase['encrypted_password'] ?? null;

        if (is_string($encrypted) && $encrypted !== '') {
            try {
                return Crypt::decryptString($encrypted);
            } catch (DecryptException $e) {
                throw new RuntimeException(
                    'Kredensial database tersimpan tidak dapat didekripsi. Pastikan APP_KEY tidak berubah.',
                    0,
                    $e,
                );
            }
        }

        $plain = $storedDatabase['password'] ?? null;

        return is_string($plain) && $plain !== '' ? $plain : null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function write(#[SensitiveParameter] array $state): void
    {
        $path = $this->path();
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Gagal membuat direktori konfigurasi instalasi.');
        }

        $encoded = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $tempPath = $directory.DIRECTORY_SEPARATOR.'.'.basename($path).'.'.bin2hex(random_bytes(6)).'.tmp';

        if (@file_put_contents($tempPath, $encoded.PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Gagal menulis file konfigurasi instalasi.');
        }

        @chmod($tempPath, 0600);

        if (! @rename($tempPath, $path)) {
            @unlink($tempPath);
            throw new RuntimeException('Gagal menyimpan file konfigurasi instalasi secara atomik.');
        }

        @chmod($path, 0600);
    }

    private function toBoolean(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null || $value === '') {
            return $default;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }
}
