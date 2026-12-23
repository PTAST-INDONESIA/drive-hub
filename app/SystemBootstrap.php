<?php

namespace App;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SystemBootstrap
{
    /** @return list<string> */
    public static function defaultGaAbilities(): array
    {
        $abilities = [
            'dashboard.view',
            'attendance.view',
            'attendance.edit',
            'reports.view',
            'reports.export',
            'reports.monthly.view',
            'reports.monthly.export',
            'audit.view',
            'settings.view',
        ];

        foreach (['drivers', 'passengers', 'vehicles', 'locations'] as $entity) {
            foreach (['view', 'create', 'edit'] as $action) {
                $abilities[] = 'master.'.$entity.'.'.$action;
            }
        }

        return $abilities;
    }

    /**
     * Ensure minimal non-demo system defaults exist after migration or database reset.
     */
    public function ensureDefaults(?int $actorUserId = null): void
    {
        $timestamp = now('UTC')->format('Y-m-d H:i:s.u');

        if (Schema::hasTable('smtp_settings') && ! DB::table('smtp_settings')->where('id', 1)->exists()) {
            $isSqlServer = DB::connection()->getDriverName() === 'sqlsrv';
            if ($isSqlServer) {
                DB::unprepared('SET IDENTITY_INSERT [smtp_settings] ON');
            }
            try {
                DB::table('smtp_settings')->insert([
                    'id' => 1,
                    'port' => 587,
                    'encryption' => 'starttls',
                    'from_name' => 'AST DriveHub',
                    'revision' => 1,
                ]);
            } finally {
                if ($isSqlServer) {
                    DB::unprepared('SET IDENTITY_INSERT [smtp_settings] OFF');
                }
            }
        }

        if (Schema::hasTable('role_permissions')) {
            $hasPermissions = DB::table('role_permissions')->where('role', 'ga')->exists();
            $wasCustomized = Schema::hasTable('audit_logs')
                && DB::table('audit_logs')->where('action', 'role_permissions.updated')->exists();

            if (! $hasPermissions && ! $wasCustomized) {
                foreach (self::defaultGaAbilities() as $ability) {
                    DB::table('role_permissions')->insert([
                        'role' => 'ga',
                        'ability' => $ability,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ]);
                }
            }
        }

        if (Schema::hasTable('report_schedules')) {
            foreach ([
                ['code' => 'DAILY', 'name' => 'Laporan harian', 'frequency' => 'daily', 'day_of_month' => null],
                ['code' => 'MONTHLY', 'name' => 'Laporan bulanan', 'frequency' => 'monthly', 'day_of_month' => 1],
            ] as $schedule) {
                if (DB::table('report_schedules')->where('code', $schedule['code'])->exists()) {
                    continue;
                }

                DB::table('report_schedules')->insert([
                    ...$schedule,
                    'send_time' => '07:00:00',
                    'timezone' => 'Asia/Jakarta',
                    'is_enabled' => false,
                    'created_by_user_id' => $actorUserId,
                    'updated_by_user_id' => $actorUserId,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }
        }
    }
}
