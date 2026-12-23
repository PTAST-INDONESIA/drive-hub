<?php

namespace App;

use App\Models\User;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class DatabaseMaintenanceManager
{
    /**
     * Sample AST & MESS locations (mirrors LocationSeeder without local-env restriction).
     *
     * @var list<array{code: string, name: string, type: string, latitude: float, longitude: float, radius_meters: int}>
     */
    private const array DEMO_LOCATIONS = [
        ['code' => 'AST1', 'name' => 'AST 1', 'type' => 'AST', 'latitude' => -6.9000000, 'longitude' => 110.4000000, 'radius_meters' => 150],
        ['code' => 'AST2', 'name' => 'AST 2', 'type' => 'AST', 'latitude' => -6.9100000, 'longitude' => 110.4100000, 'radius_meters' => 150],
        ['code' => 'MESS-HARADA', 'name' => 'MESS Harada', 'type' => 'MESS', 'latitude' => -6.9200000, 'longitude' => 110.4200000, 'radius_meters' => 100],
        ['code' => 'MESS-KHOO', 'name' => 'MESS Khoo', 'type' => 'MESS', 'latitude' => -6.9300000, 'longitude' => 110.4300000, 'radius_meters' => 100],
        ['code' => 'MESS-ITO', 'name' => 'MESS Ito', 'type' => 'MESS', 'latitude' => -6.9400000, 'longitude' => 110.4400000, 'radius_meters' => 100],
        ['code' => 'MESS-HIBINO', 'name' => 'MESS Hibino', 'type' => 'MESS', 'latitude' => -6.9500000, 'longitude' => 110.4500000, 'radius_meters' => 100],
        ['code' => 'MESS-OMURA', 'name' => 'MESS Omura', 'type' => 'MESS', 'latitude' => -6.9600000, 'longitude' => 110.4600000, 'radius_meters' => 100],
    ];

    public function __construct(
        public InstallationConfig $installation,
        public SystemBootstrap $bootstrap,
    ) {}

    /**
     * Load master demo data (Locations, Vehicles, Drivers, Users, GA001, SEC001) —
     * excluding IT001 and attendance history. Safe to run in production by IT role.
     *
     * @return array{
     *     created: array{staff: int, locations: int, vehicles: int, drivers: int, passengers: int},
     *     default_password: string
     * }
     */
    public function seedDemoData(): array
    {
        $created = [
            'staff' => 0,
            'locations' => 0,
            'vehicles' => 0,
            'drivers' => 0,
            'passengers' => 0,
        ];

        $passwordHash = Hash::make(DevelopmentSeeder::PASSWORD);
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $userNow = now('UTC')->format('Y-m-d H:i:s');

        DB::transaction(function () use (&$created, $passwordHash, $now, $userNow): void {
            // 1. Staff accounts (GA001 & SEC001 only — NEVER IT001).
            foreach (DevelopmentSeeder::STAFF as $staff) {
                if ($staff['role'] === 'it') {
                    continue;
                }

                if ($staff['role'] === 'security' && DB::table('users')->where('role', 'security')->exists()) {
                    continue;
                }

                if ($this->ensureAccount($staff['nik'], $staff['name'], $staff['role'], $passwordHash, $userNow)) {
                    $created['staff']++;
                }
            }

            // 2. Locations.
            foreach (self::DEMO_LOCATIONS as $location) {
                if (! DB::table('locations')->where('code', $location['code'])->exists()) {
                    DB::table('locations')->insert([
                        ...$location,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $created['locations']++;
                }
            }

            // 3. Vehicles (15 driver vehicles + 1 pool vehicle).
            foreach (DevelopmentSeeder::DRIVERS as $driver) {
                if (! DB::table('vehicles')->where('plate_number', $driver['plate'])->exists()) {
                    DB::table('vehicles')->insert([
                        'plate_number' => $driver['plate'],
                        'brand' => $driver['brand'],
                        'model' => $driver['model'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $created['vehicles']++;
                }
            }

            if (! DB::table('vehicles')->where('plate_number', 'H 1827 LW')->exists()) {
                DB::table('vehicles')->insert([
                    'plate_number' => 'H 1827 LW',
                    'brand' => 'Toyota',
                    'model' => 'Innova',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $created['vehicles']++;
            }

            // 4. Drivers (15 drivers linked to their default vehicles & origins).
            foreach (DevelopmentSeeder::DRIVERS as $driver) {
                $this->ensureAccount($driver['nik'], $driver['name'], 'driver', $passwordHash, $userNow);

                $userId = DB::table('users')
                    ->where('nik', $driver['nik'])
                    ->where('role', 'driver')
                    ->value('id');
                $vehicleId = DB::table('vehicles')
                    ->where('plate_number', $driver['plate'])
                    ->value('id');

                if ($userId === null || $vehicleId === null) {
                    continue;
                }

                if (! DB::table('drivers')->where('user_id', $userId)->exists()) {
                    DB::table('drivers')->insert([
                        'user_id' => (int) $userId,
                        'default_vehicle_id' => (int) $vehicleId,
                        'default_vehicle_origin' => $driver['origin'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $created['drivers']++;
                }
            }

            // 5. Passengers / Users (8 users linked to their default drivers).
            foreach (DevelopmentSeeder::PASSENGERS as $passenger) {
                $this->ensureAccount($passenger['nik'], $passenger['name'], 'user', $passwordHash, $userNow);

                $userId = DB::table('users')
                    ->where('nik', $passenger['nik'])
                    ->where('role', 'user')
                    ->value('id');
                $driverUserId = DB::table('users')
                    ->where('nik', $passenger['driver'])
                    ->where('role', 'driver')
                    ->value('id');
                $driverId = $driverUserId !== null
                    ? DB::table('drivers')->where('user_id', $driverUserId)->value('id')
                    : null;

                if ($userId === null) {
                    continue;
                }

                if (! DB::table('passengers')->where('user_id', $userId)->exists()) {
                    DB::table('passengers')->insert([
                        'user_id' => (int) $userId,
                        'default_driver_id' => $driverId !== null ? (int) $driverId : null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $created['passengers']++;
                }
            }

            $this->bootstrap->ensureDefaults();
        }, 3);

        return [
            'created' => $created,
            'default_password' => DevelopmentSeeder::PASSWORD,
        ];
    }

    /**
     * Wipe all operational, master, audit, report, SMTP, and non-primary account data,
     * preserving only the primary setup IT account and base system defaults.
     *
     * @return array{preserved_admin: User, actor_survived: bool}
     */
    public function clearDatabase(User $actor): array
    {
        $preserved = $this->resolvePrimarySetupAdmin($actor);
        $preservedId = (int) $preserved->id;

        DB::transaction(function () use ($preservedId): void {
            foreach (array_reverse(DatabaseBackupManager::TABLES) as $table) {
                if (! Schema::hasTable($table)) {
                    continue;
                }

                if ($table === 'users') {
                    DB::table('users')->where('id', '!=', $preservedId)->delete();

                    continue;
                }

                DB::table($table)->delete();
            }

            DB::table('users')->where('id', $preservedId)->update([
                'role' => 'it',
                'is_active' => true,
                'is_setup_admin' => true,
            ]);

            $this->bootstrap->ensureDefaults($preservedId);
        }, 3);

        $freshPreserved = User::query()->findOrFail($preservedId);

        if ($this->installation->hasInstallationFile()) {
            $this->installation->markInstalled((string) $freshPreserved->nik);
        }

        return [
            'preserved_admin' => $freshPreserved,
            'actor_survived' => (int) $actor->id === $preservedId,
        ];
    }

    private function resolvePrimarySetupAdmin(User $fallbackActor): User
    {
        $setupAdmin = User::query()
            ->where('is_setup_admin', true)
            ->where('role', 'it')
            ->orderBy('id')
            ->first();

        if ($setupAdmin !== null) {
            return $setupAdmin;
        }

        $configuredNik = $this->installation->setupAdminNik();
        if ($configuredNik !== null) {
            $byNik = User::query()
                ->where('nik', $configuredNik)
                ->where('role', 'it')
                ->first();
            if ($byNik !== null) {
                return $byNik;
            }
        }

        return $fallbackActor;
    }

    private function ensureAccount(string $nik, string $name, string $role, string $passwordHash, string $timestamp): bool
    {
        if (DB::table('users')->where('nik', $nik)->exists()) {
            return false;
        }

        DB::table('users')->insert([
            'nik' => $nik,
            'name' => $name,
            'password' => $passwordHash,
            'role' => $role,
            'is_active' => true,
            'is_setup_admin' => false,
            'must_change_password' => false,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        return true;
    }
}
