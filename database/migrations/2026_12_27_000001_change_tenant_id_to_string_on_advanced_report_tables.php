<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant keys become strings (stancl UUIDs, string ids). Existing integer tenants are kept as their decimal text
 * ("5"). Native column change (Laravel 11+): MySQL/PostgreSQL keep the indexes, SQLite rebuilds the table with them.
 * Rewrites every table: schedule it in a maintenance window on large installs.
 */
return new class extends Migration
{
    private const TABLES = [
        'advanced_reports',
        'advanced_report_runs',
        'advanced_report_exports',
        'advanced_report_snapshots',
        'advanced_report_schedules',
        'advanced_report_connected_sources',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('tenant_id', 64)->nullable()->change());
        }
    }

    public function down(): void
    {
        // Fails when non-numeric tenant keys were stored (they cannot become integers).
        foreach (self::TABLES as $table) {
            if (Schema::getConnection()->getDriverName() === 'pgsql') { // varchar -> bigint needs an explicit cast
                Schema::getConnection()->statement("alter table \"{$table}\" alter column \"tenant_id\" type bigint using \"tenant_id\"::bigint");

                continue;
            }
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('tenant_id')->nullable()->change());
        }
    }
};
