<?php

namespace App\Models;

use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['actor_user_id', 'actor_role', 'action', 'subject_type', 'subject_id', 'before_values', 'after_values', 'ip_address', 'user_agent', 'occurred_at'])]
class AuditLog extends RecordedModel
{
    /** @var array<string, string> */
    public const array GROUPS = [
        'access' => 'Riwayat Akses Akun',
        'attendance' => 'Riwayat Absensi',
        'master' => 'Riwayat Data Master',
        'reports' => 'Riwayat Laporan & Ekspor',
    ];

    /** @var array<string, string> */
    public const array CATEGORIES = [
        'access' => 'Akses & sesi akun',
        'accounts' => 'Akun',
        'permissions' => 'Hak akses',
        'master' => 'Master data',
        'clock-out' => 'Pergantian pihak Clock Out',
        'attendance' => 'Absensi & koreksi',
        'reports' => 'Laporan & pengaturan email',
    ];

    /** @var list<string> */
    public const array ACTOR_ROLES = [
        'it',
        'ga',
        'driver',
        'user',
        'security',
        'system',
        'guest',
    ];

    /**
     * Format: action => [group, category, Indonesian label].
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const array ACTIONS = [
        'auth.initial_admin_created' => ['access', 'access', 'Membuat akun IT pertama'],
        'auth.login' => ['access', 'access', 'Masuk ke aplikasi'],
        'auth.login_failed' => ['access', 'access', 'Gagal masuk ke aplikasi'],
        'auth.logout' => ['access', 'access', 'Keluar dari aplikasi'],
        'auth.password_changed' => ['access', 'access', 'Mengganti kata sandi'],
        'role_permissions.updated' => ['access', 'permissions', 'Mengubah hak akses GA'],
        'database.connection_updated' => ['access', 'access', 'Mengubah koneksi database'],
        'database.backup_downloaded' => ['access', 'access', 'Mengunduh backup database'],
        'database.imported' => ['access', 'access', 'Mengimpor database'],
        'database.demo_seeded' => ['access', 'access', 'Memuat data contoh operasional'],
        'database.cleared' => ['access', 'access', 'Membersihkan seluruh data database'],

        'master.accounts.created' => ['master', 'accounts', 'Menambah akun'],
        'master.accounts.updated' => ['master', 'accounts', 'Mengubah akun'],
        'master.accounts.deleted' => ['master', 'accounts', 'Menghapus akun'],
        'master.drivers.created' => ['master', 'master', 'Menambah Driver'],
        'master.drivers.updated' => ['master', 'master', 'Mengubah Driver'],
        'master.drivers.deleted' => ['master', 'master', 'Menghapus Driver'],
        'master.passengers.created' => ['master', 'master', 'Menambah User'],
        'master.passengers.updated' => ['master', 'master', 'Mengubah User'],
        'master.passengers.deleted' => ['master', 'master', 'Menghapus User'],
        'master.vehicles.created' => ['master', 'master', 'Menambah kendaraan'],
        'master.vehicles.updated' => ['master', 'master', 'Mengubah kendaraan'],
        'master.vehicles.deleted' => ['master', 'master', 'Menghapus kendaraan'],
        'master.locations.created' => ['master', 'master', 'Menambah lokasi'],
        'master.locations.updated' => ['master', 'master', 'Mengubah lokasi'],
        'master.locations.deleted' => ['master', 'master', 'Menghapus lokasi'],

        'attendance.clock_in' => ['attendance', 'attendance', 'Absen masuk (Clock In)'],
        'attendance.clock_in_rejected' => ['attendance', 'attendance', 'Percobaan absen masuk ditolak'],
        'attendance.return_selected' => ['attendance', 'attendance', 'Memilih tujuan pulang'],
        'attendance.return_reassigned' => ['attendance', 'clock-out', 'Mengganti pihak Clock Out'],
        'attendance.clock_out_security' => ['attendance', 'attendance', 'Absen pulang oleh Security (AST)'],
        'attendance.clock_out_user' => ['attendance', 'attendance', 'Absen pulang oleh User (MESS)'],
        'attendance.clock_out_rejected' => ['attendance', 'attendance', 'Percobaan absen pulang ditolak'],
        'attendance.corrected' => ['attendance', 'attendance', 'Mengoreksi jam absensi'],
        'attendance.return.accepted_as_reasonable' => ['attendance', 'attendance', 'Menandai selisih sebagai wajar'],
        'attendance.return.reopened' => ['attendance', 'attendance', 'Membuka kembali tinjauan selisih'],
        'attendance.reviewed' => ['attendance', 'attendance', 'Meninjau absensi'],

        'report.exported' => ['reports', 'reports', 'Mengunduh laporan Excel'],
        'report_schedule.updated' => ['reports', 'reports', 'Mengubah jadwal email laporan'],
        'report_schedule.tested' => ['reports', 'reports', 'Mengirim tes email laporan'],
        'report_schedule.dispatched' => ['reports', 'reports', 'Mengirim laporan email terjadwal'],
        'smtp_settings.updated' => ['reports', 'reports', 'Mengubah pengaturan SMTP'],
        'smtp_settings.tested' => ['reports', 'reports', 'Menguji koneksi SMTP'],
    ];

    /** @use HasFactory<AuditLogFactory> */
    use HasFactory;

    /** @return list<string> */
    public static function actionsForGroup(string $group): array
    {
        return array_keys(array_filter(
            self::ACTIONS,
            static fn (array $meta): bool => $meta[0] === $group,
        ));
    }

    /** @return list<string> */
    public static function actionsForCategory(string $category): array
    {
        return array_keys(array_filter(
            self::ACTIONS,
            static fn (array $meta): bool => $meta[1] === $category,
        ));
    }

    /** @return array{0: ?string, 1: ?string, 2: string} */
    public static function actionMeta(string $action): array
    {
        return self::ACTIONS[$action] ?? [null, null, 'Aktivitas lain'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'before_values' => 'array',
            'after_values' => 'array',
            'occurred_at' => UtcDateTimeCast::class,
            'actor_user_id' => 'integer',
            'subject_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
