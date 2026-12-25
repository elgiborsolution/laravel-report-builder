<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Run state for the schedule runner (advanced-reports:run-schedules).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advanced_report_schedules', function (Blueprint $table) {
            $table->string('timezone')->nullable()->after('cron_expression');
            $table->string('last_status')->nullable()->after('last_run_at');
            $table->string('last_error_id')->nullable()->after('last_status');
            $table->unsignedBigInteger('last_export_id')->nullable()->after('last_error_id');
        });
    }

    public function down(): void
    {
        Schema::table('advanced_report_schedules', function (Blueprint $table) {
            $table->dropColumn(['timezone', 'last_status', 'last_error_id', 'last_export_id']);
        });
    }
};
