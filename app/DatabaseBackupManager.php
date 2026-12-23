<?php

namespace App;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;
use ZipArchive;

class DatabaseBackupManager
{
    public const string ARCHIVE_FORMAT = 'ast-drivehub-backup';

    public const int ARCHIVE_VERSION = 1;

    private const int INSERT_CHUNK_SIZE = 50;

    private const string PROBE_CONNECTION = 'drivehub_import_probe';

    /**
     * All DriveHub domain tables in topological parent-before-child insertion order.
     *
     * @var list<string>
     */
    public const array TABLES = [
        'users',
        'role_permissions',
        'locations',
        'vehicles',
        'drivers',
        'passengers',
        'work_sessions',
        'sync_events',
        'return_assignments',
        'attendance_events',
        'attendance_revisions',
        'audit_logs',
        'smtp_settings',
        'report_recipients',
        'report_schedules',
        'report_schedule_recipients',
        'report_runs',
        'report_deliveries',
    ];

    /**
     * Tables without an auto-increment `id` column.
     *
     * @var list<string>
     */
    private const array TABLES_WITHOUT_IDENTITY = [
        'report_schedule_recipients',
    ];

    public function __construct(
        public InstallationConfig $installation,
        public SystemBootstrap $bootstrap,
    ) {}

    /**
     * Export all DriveHub tables into a verified universal .zip archive (works on SQLite & SQL Server).
     *
     * @return array{path: string, filename: string, table_counts: array<string, int>}
     */
    public function createZipBackup(): array
    {
        if (! extension_loaded('zip')) {
            throw new RuntimeException('Ekstensi PHP zip belum terpasang di server ini.');
        }

        $backupDir = $this->ensureBackupDirectory();
        $timestamp = now('Asia/Jakarta')->format('Ymd-His');
        $filename = "drivehub-backup-{$timestamp}.zip";
        $zipPath = $backupDir.DIRECTORY_SEPARATOR.'tmp-'.bin2hex(random_bytes(6)).'-'.$filename;

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Gagal membuat arsip backup .zip.');
        }

        $tableCounts = [];
        $checksums = [];

        try {
            foreach (self::TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $query = DB::table($table);
                if (! in_array($table, self::TABLES_WITHOUT_IDENTITY, true)) {
                    $query->orderBy('id');
                } else {
                    $query->orderBy('report_schedule_id')->orderBy('report_recipient_id');
                }

                $rows = $query->get()->map(static fn (object $row): array => (array) $row)->all();
                $encoded = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $entry = "data/{$table}.json";

                $zip->addFromString($entry, $encoded);
                $tableCounts[$table] = count($rows);
                $checksums[$entry] = hash('sha256', $encoded);
            }

            $migrations = Schema::hasTable('migrations')
                ? DB::table('migrations')->orderBy('id')->pluck('migration')->all()
                : [];

            $manifest = [
                'format' => self::ARCHIVE_FORMAT,
                'format_version' => self::ARCHIVE_VERSION,
                'created_at' => now('UTC')->toIso8601String(),
                'source_driver' => DB::connection()->getDriverName(),
                'tables' => $tableCounts,
                'checksums' => $checksums,
                'migrations' => $migrations,
            ];

            $zip->addFromString(
                'manifest.json',
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
            $zip->close();
        } catch (Throwable $e) {
            $zip->close();
            @unlink($zipPath);
            throw new RuntimeException('Gagal mengekspor data ke arsip backup .zip: '.$e->getMessage(), 0, $e);
        }

        return [
            'path' => $zipPath,
            'filename' => $filename,
            'table_counts' => $tableCounts,
        ];
    }

    /**
     * Export an atomic native .sqlite snapshot when the active driver is SQLite.
     *
     * @return array{path: string, filename: string}
     */
    public function createSqliteBackup(): array
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Backup file .sqlite hanya tersedia saat database aktif menggunakan SQLite.');
        }

        $backupDir = $this->ensureBackupDirectory();
        $timestamp = now('Asia/Jakarta')->format('Ymd-His');
        $filename = "drivehub-backup-{$timestamp}.sqlite";
        $snapshotPath = $backupDir.DIRECTORY_SEPARATOR.'tmp-'.bin2hex(random_bytes(6)).'-'.$filename;

        if (is_file($snapshotPath)) {
            @unlink($snapshotPath);
        }

        try {
            DB::statement('VACUUM INTO ?', [$snapshotPath]);
        } catch (Throwable $e) {
            @unlink($snapshotPath);
            throw new RuntimeException('Gagal membuat salinan file SQLite.', 0, $e);
        }

        if (! is_file($snapshotPath) || filesize($snapshotPath) === 0) {
            @unlink($snapshotPath);
            throw new RuntimeException('File salinan SQLite gagal dibuat.');
        }

        return [
            'path' => $snapshotPath,
            'filename' => $filename,
        ];
    }

    /**
     * Validate and fully replace all DriveHub tables from an uploaded .zip backup archive.
     *
     * @return array{format: string, source_driver: string, restored_rows: int, tables_restored: int}
     */
    public function importZipBackup(UploadedFile $file): array
    {
        if (! extension_loaded('zip')) {
            throw new RuntimeException('Ekstensi PHP zip belum terpasang di server ini.');
        }

        $realPath = $file->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            throw new RuntimeException('File backup tidak dapat dibaca.');
        }

        $zip = new ZipArchive;
        if ($zip->open($realPath) !== true) {
            throw new RuntimeException('File yang diunggah bukan arsip .zip yang valid.');
        }

        try {
            $rawManifest = $zip->getFromName('manifest.json');
            if ($rawManifest === false) {
                throw new RuntimeException('Arsip .zip tidak memiliki manifest.json DriveHub.');
            }

            $manifest = json_decode($rawManifest, true);
            if (
                ! is_array($manifest)
                || ($manifest['format'] ?? null) !== self::ARCHIVE_FORMAT
                || (int) ($manifest['format_version'] ?? 0) !== self::ARCHIVE_VERSION
                || ! is_array($manifest['checksums'] ?? null)
            ) {
                throw new RuntimeException('Format arsip backup tidak dikenali atau versi tidak didukung.');
            }

            /** @var array<string, list<array<string, mixed>>> $tableData */
            $tableData = [];

            foreach (self::TABLES as $table) {
                $entry = "data/{$table}.json";
                $expectedHash = $manifest['checksums'][$entry] ?? null;

                if ($expectedHash === null) {
                    $tableData[$table] = [];

                    continue;
                }

                if (! is_string($expectedHash)) {
                    throw new RuntimeException("Checksum untuk tabel {$table} tidak valid.");
                }

                $rawTable = $zip->getFromName($entry);
                if ($rawTable === false) {
                    throw new RuntimeException("Berkas {$entry} tidak ditemukan di dalam arsip backup.");
                }

                if (! hash_equals($expectedHash, hash('sha256', $rawTable))) {
                    throw new RuntimeException("Checksum arsip tidak cocok pada tabel {$table}. File backup mungkin rusak.");
                }

                $decodedRows = json_decode($rawTable, true);
                if (! is_array($decodedRows)) {
                    throw new RuntimeException("Data tabel {$table} pada arsip backup tidak valid.");
                }

                $tableData[$table] = $decodedRows;
            }
        } finally {
            $zip->close();
        }

        $activeItCount = count(array_filter(
            $tableData['users'] ?? [],
            static fn (mixed $row): bool => is_array($row)
                && ($row['role'] ?? null) === 'it'
                && (bool) ($row['is_active'] ?? false) === true,
        ));

        if ($activeItCount === 0) {
            throw new RuntimeException('Arsip backup ditolak karena tidak memiliki minimal satu akun IT aktif.');
        }

        $driver = DB::connection()->getDriverName();
        $restoredRows = 0;
        $tablesRestored = 0;

        DB::transaction(function () use ($tableData, $driver, &$restoredRows, &$tablesRestored): void {
            // 1. Clear all domain tables in reverse child-before-parent FK order.
            foreach (array_reverse(self::TABLES) as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete();
                }
            }

            // 2. Restore tables in parent-before-child FK order.
            foreach (self::TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                $rows = $tableData[$table] ?? [];
                if ($rows === []) {
                    continue;
                }

                $allowedColumns = array_flip(Schema::getColumnListing($table));
                $prepared = [];

                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $filtered = array_intersect_key($row, $allowedColumns);
                    if ($driver === 'sqlsrv' && $table === 'users') {
                        foreach (['created_at', 'updated_at', 'email_verified_at'] as $dtCol) {
                            if (is_string($filtered[$dtCol] ?? null)) {
                                $filtered[$dtCol] = preg_replace('/(\.\d{3})\d+$/', '$1', $filtered[$dtCol]);
                            }
                        }
                    }
                    if ($filtered !== []) {
                        $prepared[] = $filtered;
                    }
                }

                if ($prepared === []) {
                    continue;
                }

                $usesIdentity = $driver === 'sqlsrv'
                    && ! in_array($table, self::TABLES_WITHOUT_IDENTITY, true)
                    && array_key_exists('id', $prepared[0]);

                if ($usesIdentity) {
                    DB::unprepared("SET IDENTITY_INSERT [{$table}] ON");
                }

                try {
                    foreach (array_chunk($prepared, self::INSERT_CHUNK_SIZE) as $chunk) {
                        DB::table($table)->insert($chunk);
                    }
                } finally {
                    if ($usesIdentity) {
                        DB::unprepared("SET IDENTITY_INSERT [{$table}] OFF");
                    }
                }

                $restoredRows += count($prepared);
                $tablesRestored++;
            }
        }, 3);

        $this->bootstrap->ensureDefaults();
        $this->syncSetupAdminMetadata();

        return [
            'format' => 'zip',
            'source_driver' => is_string($manifest['source_driver'] ?? null) ? $manifest['source_driver'] : 'unknown',
            'restored_rows' => $restoredRows,
            'tables_restored' => $tablesRestored,
        ];
    }

    /**
     * Validate and replace the active SQLite database file from an uploaded .sqlite file.
     *
     * @return array{format: string, source_driver: string, restored_rows: int, tables_restored: int}
     */
    public function importSqliteBackup(UploadedFile $file): array
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Impor file .sqlite hanya didukung saat database aktif menggunakan SQLite.');
        }

        $targetPath = (string) config('database.connections.sqlite.database');
        if ($targetPath === '' || $targetPath === ':memory:') {
            throw new RuntimeException('Impor file .sqlite tidak didukung pada database in-memory.');
        }

        $realPath = $file->getRealPath();
        if ($realPath === false || ! is_file($realPath)) {
            throw new RuntimeException('File SQLite tidak dapat dibaca.');
        }

        $header = @file_get_contents($realPath, false, null, 0, 16);
        if ($header !== "SQLite format 3\0") {
            throw new RuntimeException('File yang diunggah bukan database SQLite yang valid.');
        }

        $backupDir = $this->ensureBackupDirectory();
        $probePath = $backupDir.DIRECTORY_SEPARATOR.'probe-'.bin2hex(random_bytes(6)).'.sqlite';
        $rollbackPath = $backupDir.DIRECTORY_SEPARATOR.'rollback-'.bin2hex(random_bytes(6)).'.sqlite';

        if (! @copy($realPath, $probePath)) {
            throw new RuntimeException('Gagal menyiapkan file sementara untuk validasi SQLite.');
        }

        $restoredRows = 0;
        $tablesRestored = 0;

        try {
            $probeStats = $this->validateSqliteCandidate($probePath);
            $restoredRows = $probeStats['restored_rows'];
            $tablesRestored = $probeStats['tables_restored'];

            if (is_file($targetPath) && ! @copy($targetPath, $rollbackPath)) {
                throw new RuntimeException('Gagal membuat cadangan rollback sebelum mengganti database SQLite.');
            }

            DB::purge('sqlite');

            try {
                if (! @copy($probePath, $targetPath)) {
                    throw new RuntimeException('Gagal menimpa file database SQLite aktif.');
                }

                @unlink($targetPath.'-wal');
                @unlink($targetPath.'-shm');

                DB::purge('sqlite');
                $exitCode = Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
                if ($exitCode !== 0) {
                    throw new RuntimeException('Migrasi pasca-impor gagal dijalankan.');
                }

                $this->bootstrap->ensureDefaults();
                $this->syncSetupAdminMetadata();
            } catch (Throwable $swapError) {
                DB::purge('sqlite');
                if (is_file($rollbackPath)) {
                    @copy($rollbackPath, $targetPath);
                }
                throw new RuntimeException('Impor database SQLite gagal dan database sebelumnya telah dipulihkan.', 0, $swapError);
            }
        } finally {
            @unlink($probePath);
            @unlink($rollbackPath);
        }

        return [
            'format' => 'sqlite',
            'source_driver' => 'sqlite',
            'restored_rows' => $restoredRows,
            'tables_restored' => $tablesRestored,
        ];
    }

    /**
     * @return array{restored_rows: int, tables_restored: int}
     */
    private function validateSqliteCandidate(string $probePath): array
    {
        config([
            'database.connections.'.self::PROBE_CONNECTION => [
                'driver' => 'sqlite',
                'database' => $probePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge(self::PROBE_CONNECTION);

        try {
            $connection = DB::connection(self::PROBE_CONNECTION);
            $integrity = $connection->selectOne('PRAGMA integrity_check');
            $status = is_object($integrity) ? strtolower((string) ($integrity->integrity_check ?? '')) : '';

            if ($status !== 'ok') {
                throw new RuntimeException('File database SQLite rusak (gagal pemeriksaan integritas).');
            }

            foreach (['users', 'locations', 'vehicles', 'drivers', 'work_sessions', 'migrations'] as $requiredTable) {
                if (! Schema::connection(self::PROBE_CONNECTION)->hasTable($requiredTable)) {
                    throw new RuntimeException("File SQLite tidak memiliki tabel DriveHub wajib ({$requiredTable}).");
                }
            }

            $activeIt = (int) $connection->table('users')
                ->where('role', 'it')
                ->where('is_active', true)
                ->count();

            if ($activeIt === 0) {
                throw new RuntimeException('File SQLite ditolak karena tidak memiliki minimal satu akun IT aktif.');
            }

            $restoredRows = 0;
            $tablesRestored = 0;

            foreach (self::TABLES as $table) {
                if (Schema::connection(self::PROBE_CONNECTION)->hasTable($table)) {
                    $count = (int) $connection->table($table)->count();
                    $restoredRows += $count;
                    if ($count > 0) {
                        $tablesRestored++;
                    }
                }
            }

            return [
                'restored_rows' => $restoredRows,
                'tables_restored' => $tablesRestored,
            ];
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new RuntimeException('File SQLite tidak dapat divalidasi sebagai database DriveHub.', 0, $e);
        } finally {
            DB::purge(self::PROBE_CONNECTION);
            config(['database.connections.'.self::PROBE_CONNECTION => null]);
        }
    }

    private function syncSetupAdminMetadata(): void
    {
        if (! $this->installation->hasInstallationFile() || ! Schema::hasTable('users')) {
            return;
        }

        $setupAdmin = DB::table('users')
            ->where('is_setup_admin', true)
            ->value('nik')
            ?? DB::table('users')
                ->where('role', 'it')
                ->where('is_active', true)
                ->orderBy('id')
                ->value('nik');

        if (is_string($setupAdmin) && trim($setupAdmin) !== '') {
            $this->installation->markInstalled($setupAdmin);
        }
    }

    private function ensureBackupDirectory(): string
    {
        $directory = storage_path('app/private/backups');

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Gagal menyiapkan folder sementara backup.');
        }

        return $directory;
    }
}
