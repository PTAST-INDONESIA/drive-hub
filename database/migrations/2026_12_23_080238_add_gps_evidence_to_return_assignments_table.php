<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('return_assignments', function (Blueprint $table): void {
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_meters', 10, 2)->nullable();
            $table->dateTime('location_captured_at', 6)->nullable();
        });

        $connection = Schema::getConnection();
        if ($connection->getDriverName() === 'sqlsrv') {
            $connection->statement(<<<'SQL'
                ALTER TABLE [return_assignments] ADD CONSTRAINT [return_assignments_gps_check] CHECK (
                    ([latitude] IS NULL AND [longitude] IS NULL AND [accuracy_meters] IS NULL AND [location_captured_at] IS NULL)
                    OR (
                        [latitude] BETWEEN -90 AND 90
                        AND [longitude] BETWEEN -180 AND 180
                        AND [accuracy_meters] IS NOT NULL AND [accuracy_meters] >= 0
                        AND [location_captured_at] IS NOT NULL
                    )
                )
                SQL);
        }
    }

    public function down(): void
    {
        $connection = Schema::getConnection();
        if ($connection->getDriverName() === 'sqlsrv') {
            $connection->statement('ALTER TABLE [return_assignments] DROP CONSTRAINT [return_assignments_gps_check]');
        }

        Schema::table('return_assignments', function (Blueprint $table): void {
            $table->dropColumn([
                'latitude',
                'longitude',
                'accuracy_meters',
                'location_captured_at',
            ]);
        });
    }
};
