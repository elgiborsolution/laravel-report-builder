<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Schedules;

use ElgiborSolution\AdvancedReports\Support\Permissions;
use ElgiborSolution\AdvancedReports\Export\DTO\ExportOptions;
use ElgiborSolution\AdvancedReports\Export\Jobs\ExportReportJob;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportExport;
use ElgiborSolution\AdvancedReports\Models\ReportSchedule;
use ElgiborSolution\AdvancedReports\Security\TenantScope;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Runs one report schedule as its owner: owner permissions and tenant apply,
 * the export is stored like a queued export and then delivered to recipients.
 */
class RunReportScheduleJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    // Exports are not idempotent (recipients would get duplicates): never retry.
    public int $tries = 1;

    public function __construct(public int $scheduleId) {}

    public function handle(Container $container): void
    {
        // Per-schedule lock: a second worker (or a slow previous run) skips instead of running twice.
        $lock = Cache::lock("advanced-reports:schedule:{$this->scheduleId}", (int) config('advanced-reports.schedules.lock_seconds', 3600));
        if (! $lock->get()) {
            // Another worker is running it; don't leave the claimed slot looking "queued" forever.
            ReportSchedule::withoutGlobalScopes()->whereKey($this->scheduleId)
                ->where('last_status', ReportSchedule::STATUS_QUEUED)
                ->update(['last_status' => ReportSchedule::STATUS_SKIPPED]);

            return;
        }

        $hadTenant = $container->bound('advanced-reports.tenant');
        $previousTenant = $hadTenant ? $container->make('advanced-reports.tenant') : null;
        $previousUser = Auth::user();

        try {
            $schedule = ReportSchedule::withoutGlobalScopes()->find($this->scheduleId);
            if ($schedule === null || ! $schedule->is_active) {
                return;
            }

            $this->run($container, $schedule);
        } finally {
            $hadTenant ? $container->instance('advanced-reports.tenant', $previousTenant) : $container->forgetInstance('advanced-reports.tenant');
            $previousUser ? Auth::setUser($previousUser) : Auth::forgetUser();
            $lock->release();
        }
    }

    private function run(Container $container, ReportSchedule $schedule): void
    {
        try {
            $userModel = config('auth.providers.users.model');
            $owner = $schedule->user_id && is_string($userModel) ? $userModel::find($schedule->user_id) : null;
            if ($owner === null) {
                throw new ScheduleSkipped('Schedule owner no longer exists.');
            }

            // Act as the owner: TenantScope, ReportPolicy and Gate all see the owner.
            Auth::setUser($owner);
            // The schedule's tenant scopes the run even for a Reports.Tenants.ViewAll owner: the binding is read
            // first by TenantScope, runAs() covers everything that asks TenantResolver::current() (no request here).
            $tenant = TenantScope::key($schedule->tenant_id) ?? app(TenantResolver::class)->forUser($owner);
            $tenant !== null ? $container->instance('advanced-reports.tenant', $tenant) : $container->forgetInstance('advanced-reports.tenant');

            app(TenantResolver::class)->runAs($tenant, fn () => $this->export($container, $schedule, $owner));
        } catch (\Throwable $e) {
            $errorId = (string) Str::uuid();
            Log::error('advanced-reports schedule run failed', ['error_id' => $errorId, 'schedule_id' => $schedule->id, 'exception' => $e]);
            $schedule->forceFill(['last_run_at' => now(), 'last_status' => ReportSchedule::STATUS_FAILED, 'last_error_id' => $errorId])->save();
        }
    }

    private function export(Container $container, ReportSchedule $schedule, Authenticatable $owner): void
    {
        $report = Report::query()->whereKey($schedule->report_id)->first();
        $exportPermission = Permissions::name('reports.export');
        if ($report === null
            || Gate::forUser($owner)->denies($exportPermission) || Gate::forUser($owner)->denies('export', $report)) {
            throw new ScheduleSkipped('Schedule owner may no longer export this report.');
        }

        $opts = ExportOptions::fromArray(['format' => $schedule->format, 'queued' => true]);
        $export = ReportExport::create([
            'report_id' => $report->id,
            'user_id' => $owner->getAuthIdentifier(),
            'format' => $schedule->format,
            'status' => ReportExport::STATUS_PENDING,
            'disk' => $opts->disk,
            'options' => $opts->toArray(),
            'tenant_id' => $report->tenant_id,
        ]);
        (new ExportReportJob($export, (array) ($schedule->parameters ?? []), $opts->toArray()))->handle($container);

        $this->deliver($schedule, $export->fresh());

        $schedule->forceFill([
            'last_run_at' => now(), 'last_status' => ReportSchedule::STATUS_COMPLETED,
            'last_error_id' => null, 'last_export_id' => $export->id,
        ])->save();
    }

    private function deliver(ReportSchedule $schedule, ReportExport $export): void
    {
        $recipients = array_values(array_filter((array) ($schedule->recipients ?? []),
            fn ($r) => is_string($r) && filter_var($r, FILTER_VALIDATE_EMAIL)));
        $notification = config('advanced-reports.schedules.notification', ScheduledReportNotification::class);

        foreach ($recipients as $email) {
            $notifiable = new \Illuminate\Notifications\AnonymousNotifiable;
            foreach ((array) config('advanced-reports.schedules.channels', ['mail']) as $channel) {
                $notifiable->route($channel, $email);
            }
            $notifiable->notify(new $notification($schedule, $export));
        }
    }
}
