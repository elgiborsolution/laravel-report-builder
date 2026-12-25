<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Console;

use ElgiborSolution\AdvancedReports\Models\ReportSchedule;
use ElgiborSolution\AdvancedReports\Schedules\RunReportScheduleJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RunSchedulesCommand extends Command
{
    protected $signature = 'advanced-reports:run-schedules';

    protected $description = 'Queue a run for every report schedule that is due.';

    public function handle(): int
    {
        $now = now();
        $queued = 0;

        ReportSchedule::query()->due($now)->orderBy('id')->each(function (ReportSchedule $schedule) use ($now, &$queued) {
            try {
                if (! $schedule->isDue($now)) {
                    // Never run before and the cron doesn't match this minute: just record the next slot.
                    $schedule->forceFill(['next_run_at' => $schedule->nextRunAfter($now)])->save();

                    return;
                }
                $next = $schedule->nextRunAfter($now);
            } catch (\Throwable $e) {
                $errorId = (string) Str::uuid();
                Log::error('advanced-reports schedule has an invalid cron expression', ['error_id' => $errorId, 'schedule_id' => $schedule->id, 'exception' => $e]);
                $schedule->forceFill(['is_active' => false, 'last_status' => ReportSchedule::STATUS_FAILED, 'last_error_id' => $errorId])->save();

                return;
            }

            // Atomic claim: only the process that moves next_run_at from the value it read
            // dispatches, so concurrent runners (several servers) never queue the same slot twice.
            $claimed = ReportSchedule::query()->whereKey($schedule->getKey())
                ->where(fn ($q) => $schedule->next_run_at === null
                    ? $q->whereNull('next_run_at')
                    : $q->where('next_run_at', $schedule->getRawOriginal('next_run_at')))
                ->update(['next_run_at' => $next, 'last_status' => ReportSchedule::STATUS_QUEUED]);

            if ($claimed === 1) {
                RunReportScheduleJob::dispatch($schedule->getKey())
                    ->onConnection(config('advanced-reports.schedules.queue.connection'))
                    ->onQueue(config('advanced-reports.schedules.queue.queue'));
                $queued++;
            }
        });

        $this->info("Queued {$queued} report schedule(s).");

        return self::SUCCESS;
    }
}
