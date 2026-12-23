<?php

namespace Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

class SqlServerMigrationSqlTest extends TestCase
{
    public function test_attendance_foreign_keys_prevent_cascading_history_deletion(): void
    {
        $statements = array_map($this->normalizeSql(...), $this->compileMigrations());
        $foreignKeys = array_filter($statements, fn (string $statement): bool => str_contains($statement, 'foreign key'));

        $this->assertNotEmpty($foreignKeys);

        foreach ($foreignKeys as $foreignKey) {
            $this->assertStringContainsString('on delete no action', $foreignKey);
        }
    }

    public function test_nik_is_required_and_unique_while_missing_emails_are_excluded_from_uniqueness(): void
    {
        $sql = $this->normalizeSql(implode("\n", $this->compileMigrations()));

        $this->assertStringContainsString('nik nvarchar(50) not null', $sql);
        $this->assertStringContainsString('create unique index users_nik_unique on users (nik)', $sql);
        $this->assertStringContainsString('create unique index users_email_unique on users (email) where email is not null', $sql);
    }

    public function test_session_time_is_full_precision_and_duration_is_checked_against_recognized_times(): void
    {
        $sql = $this->normalizeSql(implode("\n", $this->compileMigrations()));

        $this->assertStringContainsString('recognized_start_at datetime2(6) not null', $sql);
        $this->assertStringContainsString('recognized_end_at datetime2(6) null', $sql);
        $this->assertStringContainsString('recognized_duration_minutes = datediff_big(microsecond, recognized_start_at, recognized_end_at) / 60000000', $sql);
        $this->assertStringContainsString('create unique index work_sessions_one_active_per_driver on work_sessions (driver_id) where recognized_end_at is null', $sql);
    }

    public function test_clock_out_evidence_distinguishes_user_gps_from_security_master_location(): void
    {
        $sql = $this->normalizeSql(implode("\n", $this->compileMigrations()));

        $this->assertStringContainsString("actor_role = 'user' and location_type = 'mess' and location_source = 'gps'", $sql);
        $this->assertStringContainsString("actor_role = 'user' and location_type in ('ast', 'mess') and location_source = 'gps'", $sql);
        $this->assertStringContainsString("actor_role = 'security' and location_type = 'ast' and location_source = 'master'", $sql);
        $this->assertStringContainsString('foreign key (return_assignment_id, work_session_id) references return_assignments (id, work_session_id)', $sql);
        $this->assertStringContainsString('distance_meters between 0 and radius_meters_snapshot', $sql);
        $this->assertStringContainsString('isjson(selection_snapshot) = 1', $sql);
        $this->assertStringContainsString('create unique index return_assignments_one_current_per_session on return_assignments (work_session_id) where superseded_at is null', $sql);
        $this->assertStringContainsString('add constraint return_assignments_gps_check check', $sql);
        $this->assertStringContainsString('location_captured_at datetime2(6) null', $sql);
    }

    public function test_security_role_and_report_rescheduling_are_part_of_the_new_schema(): void
    {
        $sql = $this->normalizeSql(implode("\n", $this->compileMigrations()));

        $this->assertStringContainsString("role in ('it', 'ga', 'driver', 'user', 'security')", $sql);
        $this->assertStringContainsString('send_on_date > eomonth(period_to_month)', $sql);
        $this->assertStringContainsString('send_on_date > period_end', $sql);
        $this->assertSame(2, substr_count($sql, 'send_time_version bigint'));
    }

    public function test_rollback_drops_the_filtered_email_index_before_restoring_the_original_column(): void
    {
        $sql = $this->normalizeSql(implode("\n", $this->compileMigrations('down')));
        $dropIndex = strpos($sql, 'drop index users_email_unique on users');
        $restoreColumn = strpos($sql, 'alter table users alter column email nvarchar(255) not null');
        $restoreUnique = strpos($sql, 'create unique index users_email_unique on users (email)');

        $this->assertNotFalse($dropIndex);
        $this->assertNotFalse($restoreColumn);
        $this->assertNotFalse($restoreUnique);
        $this->assertGreaterThan($dropIndex, $restoreColumn);
        $this->assertGreaterThan($restoreColumn, $restoreUnique);
    }

    public function test_sync_storage_preserves_device_time_and_nullable_unique_attendance_links(): void
    {
        $sql = $this->normalizeSql(implode("\n", $this->compileMigrations()));

        $this->assertStringContainsString('client_recorded_at datetime2(6) not null', $sql);
        $this->assertStringContainsString('received_at datetime2(6) not null', $sql);
        $this->assertStringContainsString('create unique index sync_events_client_event_id_unique', $sql);
        $this->assertStringContainsString('create unique index attendance_events_sync_event_unique on attendance_events (sync_event_id) where sync_event_id is not null', $sql);
        $this->assertStringContainsString('base_version is null or base_version >= 0', $sql);
    }

    /**
     * Compile the real migration definitions without opening any database connection.
     *
     * @return list<string>
     */
    private function compileMigrations(string $direction = 'up'): array
    {
        $originalContainer = Container::getInstance();
        $originalApplication = Schema::getFacadeApplication();
        $originalSchema = $originalApplication?->bound('db.schema') ? Schema::getFacadeRoot() : null;
        $originalDatabase = $originalApplication?->bound('db') ? DB::getFacadeRoot() : null;
        $compileContainer = new Container;
        Container::setInstance($compileContainer);
        Schema::setFacadeApplication($compileContainer);
        Schema::clearResolvedInstance('db.schema');

        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->never())->method('prepare');
        $pdo->expects($this->never())->method('exec');
        $pdo->method('quote')->willReturnCallback(static fn (string $value): string => "'".str_replace("'", "''", $value)."'");
        $connection = new SqlServerConnection(
            $pdo,
            'compile_only',
            '',
            ['driver' => 'sqlsrv'],
        );

        Schema::swap($connection->getSchemaBuilder());
        DB::swap($connection);

        try {
            $files = glob(dirname(__DIR__, 2).'/database/migrations/*.php');
            sort($files);

            if ($direction === 'down') {
                $files = array_reverse($files);
            }

            $queries = $connection->pretend(function () use ($files, $direction): void {
                foreach ($files as $file) {
                    /** @var Migration $migration */
                    $migration = require $file;
                    $migration->{$direction}();
                }
            });

            return array_map(
                static fn (array $query): string => $query['query'],
                $queries,
            );
        } finally {
            Schema::clearResolvedInstance('db.schema');
            DB::clearResolvedInstance('db');
            Schema::setFacadeApplication($originalApplication);
            Container::setInstance($originalContainer);
            if ($originalSchema !== null) {
                Schema::swap($originalSchema);
            }
            if ($originalDatabase !== null) {
                DB::swap($originalDatabase);
            }
        }
    }

    private function normalizeSql(string $sql): string
    {
        return strtolower(str_replace(['[', ']', '"'], '', $sql));
    }
}
