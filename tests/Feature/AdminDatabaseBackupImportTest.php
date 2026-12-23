<?php

namespace Tests\Feature;

use App\DatabaseBackupManager;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use ZipArchive;

class AdminDatabaseBackupImportTest extends TestCase
{
    private string $tempDir;

    private string $installationPath;

    private string $sqlitePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = storage_path('framework/testing/admin-db-backup-'.bin2hex(random_bytes(6)));
        @mkdir($this->tempDir, 0755, true);
        $this->installationPath = $this->tempDir.DIRECTORY_SEPARATOR.'installation.json';
        $this->sqlitePath = $this->tempDir.DIRECTORY_SEPARATOR.'drivehub.sqlite';
        touch($this->sqlitePath);

        config([
            'drivehub.installation_path' => $this->installationPath,
            'drivehub.default_sqlite_path' => $this->sqlitePath,
            'drivehub.allow_runtime_database_override' => true,
            'drivehub.enforce_setup_gate' => false,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->sqlitePath,
        ]);

        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
    }

    protected function tearDown(): void
    {
        if (app()->resolved('db')) {
            DB::purge('sqlite');
        }

        parent::tearDown();

        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tempDir);
        }
    }

    public function test_it_can_download_zip_backup_and_fully_replace_database_on_import(): void
    {
        $it = User::factory()->setupAdmin()->create([
            'nik' => 'IT001',
            'name' => 'Admin IT',
            'password' => Hash::make('SecretIT#2026'),
        ]);

        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('locations')->insert([
            'code' => 'AST1',
            'name' => 'AST 1',
            'type' => 'AST',
            'latitude' => -6.9000000,
            'longitude' => 110.4000000,
            'radius_meters' => 150,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('vehicles')->insert([
            'plate_number' => 'H 1111 AA',
            'brand' => 'Toyota',
            'model' => 'Innova',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $download = $this->actingAs($it)->get('/api/v1/admin/settings/database/backup?format=zip');
        $download->assertOk();

        $savedZipPath = $this->tempDir.DIRECTORY_SEPARATOR.'downloaded.zip';
        file_put_contents($savedZipPath, $download->streamedContent());
        $this->assertGreaterThan(100, filesize($savedZipPath));

        $this->assertSame(1, DB::table('audit_logs')->where('action', 'database.backup_downloaded')->count());

        // Mutate live database after backup.
        DB::table('locations')->insert([
            'code' => 'TEMP_LOC',
            'name' => 'Lokasi Sementara',
            'type' => 'MESS',
            'latitude' => -6.9100000,
            'longitude' => 110.4100000,
            'radius_meters' => 100,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('vehicles')->where('plate_number', 'H 1111 AA')->delete();
        User::factory()->ga()->create(['nik' => 'GA999', 'name' => 'Extra GA']);

        $this->assertTrue(DB::table('locations')->where('code', 'TEMP_LOC')->exists());
        $this->assertFalse(DB::table('vehicles')->where('plate_number', 'H 1111 AA')->exists());

        // Wrong IT password must be rejected without modifying DB.
        $wrongPasswordUpload = new UploadedFile($savedZipPath, 'backup.zip', 'application/zip', null, true);
        $this->actingAs($it)->post('/api/v1/admin/settings/database/import', [
            'file' => $wrongPasswordUpload,
            'current_password' => 'WrongPassword!',
        ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);

        $this->assertTrue(DB::table('locations')->where('code', 'TEMP_LOC')->exists());

        // Valid IT password restores full backup and removes post-backup mutations.
        $upload = new UploadedFile($savedZipPath, 'backup.zip', 'application/zip', null, true);
        $this->actingAs($it)->post('/api/v1/admin/settings/database/import', [
            'file' => $upload,
            'current_password' => 'SecretIT#2026',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.requires_relogin', false)
            ->assertJsonPath('data.import_result.format', 'zip');

        $this->assertFalse(DB::table('locations')->where('code', 'TEMP_LOC')->exists());
        $this->assertTrue(DB::table('locations')->where('code', 'AST1')->exists());
        $this->assertTrue(DB::table('vehicles')->where('plate_number', 'H 1111 AA')->exists());
        $this->assertFalse(DB::table('users')->where('nik', 'GA999')->exists());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'database.imported')->count());
    }

    public function test_zip_import_rejects_tampered_checksum_missing_it_and_invalid_file(): void
    {
        $it = User::factory()->setupAdmin()->create([
            'nik' => 'IT001',
            'password' => Hash::make('SecretIT#2026'),
        ]);

        // 1. Plain text disguised as .zip -> rejected
        $fakePath = $this->tempDir.DIRECTORY_SEPARATOR.'fake.txt';
        file_put_contents($fakePath, 'not a backup file');
        $fakeUpload = new UploadedFile($fakePath, 'fake.txt', 'text/plain', null, true);
        $this->actingAs($it)->post('/api/v1/admin/settings/database/import', [
            'file' => $fakeUpload,
            'current_password' => 'SecretIT#2026',
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        // 2. Tampered checksum inside valid zip -> rejected without wiping live DB
        $tamperedPath = $this->tempDir.DIRECTORY_SEPARATOR.'tampered.zip';
        $zip = new ZipArchive;
        $zip->open($tamperedPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('data/users.json', '[]');
        $zip->addFromString('manifest.json', json_encode([
            'format' => DatabaseBackupManager::ARCHIVE_FORMAT,
            'format_version' => DatabaseBackupManager::ARCHIVE_VERSION,
            'checksums' => ['data/users.json' => str_repeat('a', 64)],
        ]));
        $zip->close();

        $tamperedUpload = new UploadedFile($tamperedPath, 'tampered.zip', 'application/zip', null, true);
        $this->actingAs($it)->post('/api/v1/admin/settings/database/import', [
            'file' => $tamperedUpload,
            'current_password' => 'SecretIT#2026',
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        // 3. Valid checksum but zero active IT accounts -> rejected
        $noItPath = $this->tempDir.DIRECTORY_SEPARATOR.'no-it.zip';
        $emptyUsers = '[]';
        $zip2 = new ZipArchive;
        $zip2->open($noItPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip2->addFromString('data/users.json', $emptyUsers);
        $zip2->addFromString('manifest.json', json_encode([
            'format' => DatabaseBackupManager::ARCHIVE_FORMAT,
            'format_version' => DatabaseBackupManager::ARCHIVE_VERSION,
            'checksums' => ['data/users.json' => hash('sha256', $emptyUsers)],
        ]));
        $zip2->close();

        $noItUpload = new UploadedFile($noItPath, 'no-it.zip', 'application/zip', null, true);
        $this->actingAs($it)->post('/api/v1/admin/settings/database/import', [
            'file' => $noItUpload,
            'current_password' => 'SecretIT#2026',
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        // Live IT account must still exist untouched.
        $this->assertTrue(DB::table('users')->where('nik', 'IT001')->exists());
    }

    public function test_it_can_download_and_import_native_sqlite_snapshot(): void
    {
        $it = User::factory()->setupAdmin()->create([
            'nik' => 'IT001',
            'password' => Hash::make('SecretIT#2026'),
        ]);

        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('locations')->insert([
            'code' => 'AST1',
            'name' => 'AST 1',
            'type' => 'AST',
            'latitude' => -6.9000000,
            'longitude' => 110.4000000,
            'radius_meters' => 150,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $download = $this->actingAs($it)->get('/api/v1/admin/settings/database/backup?format=sqlite');
        $download->assertOk();

        $snapshotPath = $this->tempDir.DIRECTORY_SEPARATOR.'snapshot.sqlite';
        file_put_contents($snapshotPath, $download->streamedContent());
        $this->assertSame("SQLite format 3\0", file_get_contents($snapshotPath, false, null, 0, 16));

        DB::table('locations')->insert([
            'code' => 'EXTRA',
            'name' => 'Lokasi Tambahan',
            'type' => 'MESS',
            'latitude' => -6.9200000,
            'longitude' => 110.4200000,
            'radius_meters' => 100,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->assertTrue(DB::table('locations')->where('code', 'EXTRA')->exists());

        $upload = new UploadedFile($snapshotPath, 'snapshot.sqlite', 'application/octet-stream', null, true);
        $this->actingAs($it)->post('/api/v1/admin/settings/database/import', [
            'file' => $upload,
            'current_password' => 'SecretIT#2026',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.import_result.format', 'sqlite');

        $this->assertFalse(DB::table('locations')->where('code', 'EXTRA')->exists());
        $this->assertTrue(DB::table('locations')->where('code', 'AST1')->exists());
    }

    public function test_non_it_users_cannot_backup_or_import_database(): void
    {
        $ga = User::factory()->ga()->create(['nik' => 'GA001', 'password' => Hash::make('Secret123!')]);

        $this->actingAs($ga)->getJson('/api/v1/admin/settings/database/backup')->assertForbidden();
        $this->actingAs($ga)->postJson('/api/v1/admin/settings/database/import', [])->assertForbidden();
    }
}
