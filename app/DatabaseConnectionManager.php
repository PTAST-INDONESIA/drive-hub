<?php

namespace App;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class DatabaseConnectionManager
{
    private const string PROBE_CONNECTION = 'drivehub_probe';

    public function __construct(
        public InstallationConfig $installation,
        public SystemBootstrap $bootstrap,
    ) {}

    /**
     * Inspect server readiness for Setup Wizard & IT database settings.
     *
     * @return array{
     *     php_version: string,
     *     php_ok: bool,
     *     app_key_set: bool,
     *     storage_writable: bool,
     *     drivers: array{
     *         sqlite: array{available: bool, label: string},
     *         sqlsrv: array{available: bool, label: string}
     *     },
     *     extensions: array{openssl: bool, zip: bool, mbstring: bool},
     *     ready: bool
     * }
     */
    public function serverRequirements(): array
    {
        $privateDir = dirname($this->installation->path());
        if (! is_dir($privateDir)) {
            @mkdir($privateDir, 0755, true);
        }

        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');
        $appKeySet = is_string(config('app.key')) && trim((string) config('app.key')) !== '';
        $storageWritable = is_dir($privateDir)
            && is_writable($privateDir)
            && is_writable(storage_path('framework'));

        $sqliteAvailable = extension_loaded('pdo_sqlite');
        $sqlsrvAvailable = extension_loaded('pdo_sqlsrv');
        $openssl = extension_loaded('openssl');
        $zip = extension_loaded('zip');
        $mbstring = extension_loaded('mbstring');

        return [
            'php_version' => PHP_VERSION,
            'php_ok' => $phpOk,
            'app_key_set' => $appKeySet,
            'storage_writable' => $storageWritable,
            'drivers' => [
                'sqlite' => [
                    'available' => $sqliteAvailable,
                    'label' => 'SQLite (pdo_sqlite)',
                ],
                'sqlsrv' => [
                    'available' => $sqlsrvAvailable,
                    'label' => 'Microsoft SQL Server (pdo_sqlsrv)',
                ],
            ],
            'extensions' => [
                'openssl' => $openssl,
                'zip' => $zip,
                'mbstring' => $mbstring,
            ],
            'ready' => $phpOk && $appKeySet && $storageWritable && $openssl && $mbstring && ($sqliteAvailable || $sqlsrvAvailable),
        ];
    }

    /**
     * Test a candidate SQLite or SQL Server connection without mutating active config.
     *
     * @param  array<string, mixed>  $databaseInput
     * @return array{
     *     ok: bool,
     *     driver: string,
     *     message: string,
     *     server_version: ?string,
     *     has_existing_tables: bool,
     *     existing_it_users: int
     * }
     */
    public function testConnection(
        #[SensitiveParameter] array $databaseInput,
        #[SensitiveParameter] ?string $existingEncryptedPassword = null,
        bool $keepExistingPassword = false,
    ): array {
        try {
            $normalized = $this->installation->normalizeDatabaseInput(
                $databaseInput,
                $existingEncryptedPassword,
                $keepExistingPassword,
            );
        } catch (InvalidArgumentException $e) {
            return [
                'ok' => false,
                'driver' => strtolower(trim((string) ($databaseInput['driver'] ?? ''))),
                'message' => $e->getMessage(),
                'server_version' => null,
                'has_existing_tables' => false,
                'existing_it_users' => 0,
            ];
        }

        $driver = (string) $normalized['driver'];
        $requiredExtension = $driver === 'sqlite' ? 'pdo_sqlite' : 'pdo_sqlsrv';

        if (! extension_loaded($requiredExtension)) {
            return [
                'ok' => false,
                'driver' => $driver,
                'message' => "Ekstensi PHP {$requiredExtension} belum terpasang di server ini.",
                'server_version' => null,
                'has_existing_tables' => false,
                'existing_it_users' => 0,
            ];
        }

        if ($driver === 'sqlite') {
            return $this->probeSqlite($normalized);
        }

        return $this->probeSqlServer($normalized);
    }

    /**
     * Validate, persist, apply runtime database config, migrate schema, and seed system defaults.
     *
     * @param  array<string, mixed>  $databaseInput
     * @return array{
     *     driver: string,
     *     summary: array<string, mixed>,
     *     probe: array<string, mixed>
     * }
     */
    public function configureAndMigrate(
        #[SensitiveParameter] array $databaseInput,
        ?bool $installed = null,
        ?string $setupAdminNik = null,
        bool $keepExistingPassword = false,
    ): array {
        $existing = $this->installation->read();
        $existingEncryptedPassword = is_string($existing['database']['encrypted_password'] ?? null)
            ? $existing['database']['encrypted_password']
            : null;

        $probe = $this->testConnection($databaseInput, $existingEncryptedPassword, $keepExistingPassword);

        if (! $probe['ok']) {
            throw new RuntimeException($probe['message']);
        }

        $normalized = $this->installation->normalizeDatabaseInput(
            $databaseInput,
            $existingEncryptedPassword,
            $keepExistingPassword,
        );

        if ($normalized['driver'] === 'sqlite') {
            $this->installation->ensureSqliteFileExists((string) $normalized['database']);
        }

        $this->installation->saveDatabaseConfig(
            $databaseInput,
            installed: $installed,
            setupAdminNik: $setupAdminNik,
            keepExistingPassword: $keepExistingPassword,
        );

        $this->installation->applyRuntimeDatabaseConfig(force: true);

        $exitCode = Artisan::call('migrate', [
            '--force' => true,
            '--no-interaction' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('Migrasi tabel database gagal dijalankan. Periksa hak akses akun database Anda.');
        }

        $this->bootstrap->ensureDefaults();

        return [
            'driver' => (string) $normalized['driver'],
            'summary' => $this->installation->publicDatabaseSummary(),
            'probe' => $probe,
        ];
    }

    public function isDatabaseMigrated(): bool
    {
        try {
            return Schema::hasTable('users')
                && Schema::hasTable('smtp_settings')
                && Schema::hasTable('role_permissions');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array{
     *     ok: bool,
     *     driver: string,
     *     message: string,
     *     server_version: ?string,
     *     has_existing_tables: bool,
     *     existing_it_users: int
     * }
     */
    private function probeSqlite(array $normalized): array
    {
        $path = (string) $normalized['database'];

        if ($path !== ':memory:') {
            if (is_dir($path)) {
                return [
                    'ok' => false,
                    'driver' => 'sqlite',
                    'message' => 'Path database SQLite menunjuk ke direktori, bukan file.',
                    'server_version' => null,
                    'has_existing_tables' => false,
                    'existing_it_users' => 0,
                ];
            }

            if (! is_file($path)) {
                $ancestor = $this->nearestExistingDirectory(dirname($path));

                if ($ancestor === null || ! is_writable($ancestor)) {
                    return [
                        'ok' => false,
                        'driver' => 'sqlite',
                        'message' => 'Folder penyimpanan file SQLite tidak dapat ditulis oleh server.',
                        'server_version' => null,
                        'has_existing_tables' => false,
                        'existing_it_users' => 0,
                    ];
                }

                return [
                    'ok' => true,
                    'driver' => 'sqlite',
                    'message' => 'Siap membuat file database SQLite baru di lokasi tersebut.',
                    'server_version' => 'SQLite (file baru)',
                    'has_existing_tables' => false,
                    'existing_it_users' => 0,
                ];
            }

            if (! is_readable($path) || ! is_writable($path)) {
                return [
                    'ok' => false,
                    'driver' => 'sqlite',
                    'message' => 'File database SQLite tidak memiliki izin baca/tulis untuk server.',
                    'server_version' => null,
                    'has_existing_tables' => false,
                    'existing_it_users' => 0,
                ];
            }
        }

        return $this->runProbeConnection($normalized, 'SELECT sqlite_version() AS version', 'Koneksi database SQLite berhasil.');
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array{
     *     ok: bool,
     *     driver: string,
     *     message: string,
     *     server_version: ?string,
     *     has_existing_tables: bool,
     *     existing_it_users: int
     * }
     */
    private function probeSqlServer(#[SensitiveParameter] array $normalized): array
    {
        return $this->runProbeConnection(
            $normalized,
            "SELECT CAST(SERVERPROPERTY('ProductVersion') AS NVARCHAR(128)) AS version",
            'Koneksi ke Microsoft SQL Server berhasil.',
        );
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array{
     *     ok: bool,
     *     driver: string,
     *     message: string,
     *     server_version: ?string,
     *     has_existing_tables: bool,
     *     existing_it_users: int
     * }
     */
    private function runProbeConnection(#[SensitiveParameter] array $normalized, string $versionQuery, string $successMessage): array
    {
        $driver = (string) $normalized['driver'];
        $connectionConfig = $this->installation->buildConnectionConfig($normalized);

        config(['database.connections.'.self::PROBE_CONNECTION => $connectionConfig]);
        DB::purge(self::PROBE_CONNECTION);

        try {
            $connection = DB::connection(self::PROBE_CONNECTION);
            $row = $connection->selectOne($versionQuery);
            $version = is_object($row) && isset($row->version) ? (string) $row->version : null;

            $hasUsersTable = Schema::connection(self::PROBE_CONNECTION)->hasTable('users');
            $existingItUsers = $hasUsersTable
                ? (int) $connection->table('users')->where('role', 'it')->count()
                : 0;

            return [
                'ok' => true,
                'driver' => $driver,
                'message' => $successMessage,
                'server_version' => $version,
                'has_existing_tables' => $hasUsersTable,
                'existing_it_users' => $existingItUsers,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'driver' => $driver,
                'message' => $this->friendlyConnectionError($driver, $e),
                'server_version' => null,
                'has_existing_tables' => false,
                'existing_it_users' => 0,
            ];
        } finally {
            DB::purge(self::PROBE_CONNECTION);
            config(['database.connections.'.self::PROBE_CONNECTION => null]);
        }
    }

    private function friendlyConnectionError(string $driver, Throwable $e): string
    {
        $raw = strtolower($e->getMessage());

        if ($driver === 'sqlite') {
            if (str_contains($raw, 'not a database') || str_contains($raw, 'encrypted')) {
                return 'File yang dipilih bukan file database SQLite yang valid.';
            }

            return 'Gagal membuka database SQLite. Periksa path file dan izin tulis folder.';
        }

        if (str_contains($raw, 'certificate') || str_contains($raw, 'ssl provider')) {
            return 'Verifikasi sertifikat TLS SQL Server gagal. Aktifkan opsi Percayai Sertifikat Server jika memakai sertifikat internal.';
        }

        if (str_contains($raw, 'login failed')) {
            return 'Login SQL Server ditolak. Periksa nama pengguna, kata sandi, dan hak akses ke database.';
        }

        if (str_contains($raw, 'cannot open database')) {
            return 'Database SQL Server tidak ditemukan atau akun tidak memiliki izin membuka database tersebut.';
        }

        if (str_contains($raw, 'timeout') || str_contains($raw, 'unable to complete login') || str_contains($raw, 'could not open a connection')) {
            return 'Server SQL Server tidak dapat dijangkau. Periksa Host, Port, jaringan, dan firewall.';
        }

        return 'Koneksi ke SQL Server gagal. Periksa Host, Port, Nama Database, kredensial, dan opsi enkripsi.';
    }

    private function nearestExistingDirectory(string $directory): ?string
    {
        $current = $directory;

        while ($current !== '' && ! is_dir($current)) {
            $parent = dirname($current);
            if ($parent === $current) {
                return null;
            }
            $current = $parent;
        }

        return is_dir($current) ? $current : null;
    }
}
