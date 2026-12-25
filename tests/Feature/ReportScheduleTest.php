<?php

declare(strict_types=1);

use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportExport;
use ElgiborSolution\AdvancedReports\Models\ReportSchedule;
use ElgiborSolution\AdvancedReports\Schedules\RunReportScheduleJob;
use ElgiborSolution\AdvancedReports\Schedules\ScheduledReportNotification;
use ElgiborSolution\AdvancedReports\Tests\Fixtures\SalesOrderReportSource;
use ElgiborSolution\AdvancedReports\Tests\TestCase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

uses(TestCase::class);

beforeEach(function () {
    AdvancedReports::registerSource(SalesOrderReportSource::class);
    config()->set('advanced-reports.security.enforce_permissions', true);
    $this->grantAllPermissions = false;
    $this->grantedAbilities = ['Reports.Tenants.ViewAll'];

    if (! Schema::hasTable('users')) {
        Schema::create('users', function ($t) {
            $t->id(); $t->string('name'); $t->string('email'); $t->string('password'); $t->timestamps();
        });
    }
    DB::table('users')->insert(['id' => 7, 'name' => 'Owner', 'email' => 'o@example.com', 'password' => 'x']);

    $this->report = Report::create([
        'name' => 'Sales', 'code' => 'sched_sales', 'data_source' => 'sales_orders', 'is_active' => true,
        'is_public' => false, 'created_by' => 7,
        'definition' => ['name' => 'Sales', 'data_source' => 'sales_orders', 'columns' => [['field' => 'order_number', 'label' => 'Order']]],
    ]);
});

function makeSchedule(array $attributes = []): ReportSchedule
{
    $schedule = new ReportSchedule;
    $schedule->forceFill(array_merge([
        'report_id' => test()->report->id, 'user_id' => 7, 'name' => 'Daily', 'cron_expression' => '0 7 * * *',
        'timezone' => 'Asia/Jakarta', 'format' => 'csv', 'recipients' => ['finance@example.com', 'not-an-email'],
        'is_active' => true, 'next_run_at' => now()->subMinute(),
    ], $attributes))->save();

    return $schedule;
}

it('queues only due, active schedules and advances next_run_at in the schedule timezone', function () {
    Queue::fake();
    $this->travelTo(\Carbon\Carbon::parse('2026-12-25 03:00:00', 'UTC')); // 10:00 Asia/Jakarta
    $due = makeSchedule();
    makeSchedule(['next_run_at' => now()->addHour()]);
    makeSchedule(['is_active' => false]);
    $neverRunNotMatching = makeSchedule(['next_run_at' => null]);

    $this->artisan('advanced-reports:run-schedules')->assertSuccessful();

    Queue::assertPushed(RunReportScheduleJob::class, 1);
    Queue::assertPushed(RunReportScheduleJob::class, fn ($job) => $job->scheduleId === $due->id);
    // Next 07:00 Jakarta = 00:00 UTC the next day.
    expect($due->fresh()->next_run_at->utc()->toDateTimeString())->toBe('2026-12-26 00:00:00')
        ->and($due->fresh()->last_status)->toBe('queued')
        ->and($neverRunNotMatching->fresh()->next_run_at)->not->toBeNull();
});

it('queues a slot only once even if the runner is invoked twice', function () {
    Queue::fake();
    makeSchedule();

    $this->artisan('advanced-reports:run-schedules');
    $this->artisan('advanced-reports:run-schedules');

    Queue::assertPushed(RunReportScheduleJob::class, 1);
});

it('skips the run while another worker holds the schedule lock', function () {
    Storage::fake();
    $this->grantedAbilities[] = 'Reports.Reports.Export';
    $schedule = makeSchedule();
    $lock = Cache::lock("advanced-reports:schedule:{$schedule->id}", 60);
    $lock->get();

    (new RunReportScheduleJob($schedule->id))->handle(app());

    expect(ReportExport::count())->toBe(0)->and($schedule->fresh()->last_run_at)->toBeNull();
    $lock->release();
});

it('marks the run failed when the owner lost the export permission', function () {
    Notification::fake();
    $schedule = makeSchedule();

    (new RunReportScheduleJob($schedule->id))->handle(app());

    expect($schedule->fresh()->last_status)->toBe('failed')
        ->and($schedule->fresh()->last_error_id)->toBeString()
        ->and(ReportExport::count())->toBe(0);
    Notification::assertNothingSent();
});

it('produces the export as the owner and mails valid recipients', function () {
    Storage::fake();
    Notification::fake();
    $this->grantedAbilities[] = 'Reports.Reports.Export';
    $schedule = makeSchedule();

    (new RunReportScheduleJob($schedule->id))->handle(app());

    $schedule->refresh();
    $export = ReportExport::find($schedule->last_export_id);
    expect($schedule->last_status)->toBe('completed')
        ->and($export->status)->toBe(ReportExport::STATUS_COMPLETED)
        ->and($export->user_id)->toBe(7)
        ->and(Storage::disk($export->disk)->get($export->file_path))->toContain('SO-001')
        ->and(auth()->user())->toBeNull(); // owner identity does not leak past the job
    Notification::assertSentOnDemandTimes(ScheduledReportNotification::class, 1);
    Notification::assertSentOnDemand(ScheduledReportNotification::class,
        fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'finance@example.com');
});

it('guards schedule CRUD with Reports.Schedules permissions and validates input', function () {
    $this->actingAsUser(7);
    $payload = ['report' => $this->report->uuid, 'name' => 'Daily', 'cron_expression' => '0 7 * * *',
        'format' => 'csv', 'recipients' => ['finance@example.com']];

    $this->postJson('/api/advanced-reports/schedules', $payload)->assertForbidden();
    $this->getJson('/api/advanced-reports/schedules')->assertForbidden();

    $this->grantedAbilities[] = 'Reports.Schedules.Create';
    $this->postJson('/api/advanced-reports/schedules', [...$payload, 'recipients' => ['nope'], 'cron_expression' => 'bad'])
        ->assertStatus(422)->assertJsonValidationErrors(['recipients.0', 'cron_expression']);
    $uuid = $this->postJson('/api/advanced-reports/schedules', $payload)->assertCreated()->json('data.uuid');

    $this->deleteJson("/api/advanced-reports/schedules/{$uuid}")->assertForbidden();
    $this->grantedAbilities[] = 'Reports.Schedules.Delete';
    $this->deleteJson("/api/advanced-reports/schedules/{$uuid}")->assertNoContent();
});

it('registers the runner in the Laravel scheduler unless disabled', function () {
    $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
        ->filter(fn ($e) => str_contains((string) $e->command, 'advanced-reports:run-schedules'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *');
});
