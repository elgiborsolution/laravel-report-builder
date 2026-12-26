<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Models;

use ElgiborSolution\AdvancedReports\Models\Concerns\BelongsToTenant;
use ElgiborSolution\AdvancedReports\Models\Concerns\HasUuid;
use Carbon\Carbon;
use Cron\CronExpression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $uuid
 * @property int $report_id
 * @property ?int $user_id
 * @property ?string $tenant_id
 * @property string $name
 * @property string $cron_expression
 * @property ?array $parameters
 * @property string $format
 * @property ?array $recipients
 * @property bool $is_active
 * @property ?string $last_run_at
 * @property ?string $next_run_at
 */
class ReportSchedule extends BaseModel
{
    protected $table = 'advanced_report_schedules';

    use HasUuid;
    use BelongsToTenant;

    protected $guarded = [];

    protected $casts = [
        'parameters' => 'array',
        'recipients' => 'array',
        'is_active' => 'boolean',
        'last_run_at' => 'datetime',
        'next_run_at' => 'datetime',
    ];

    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class, 'report_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            config('auth.providers.users.model', \App\Models\User::class),
            'user_id'
        );
    }

    public const STATUS_QUEUED = 'queued';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Active schedules whose next run is due, or never computed yet. */
    public function scopeDue(Builder $query, ?\DateTimeInterface $now = null): Builder
    {
        return $query->active()->where(fn (Builder $q) => $q
            ->whereNull('next_run_at')
            ->orWhere('next_run_at', '<=', $now ?? now()));
    }

    public function timezoneName(): string
    {
        return $this->timezone ?: (string) config('app.timezone', 'UTC');
    }

    /** Next run strictly after $from, evaluated in the schedule's timezone, returned in app time. */
    public function nextRunAfter(\DateTimeInterface $from): Carbon
    {
        $next = (new CronExpression($this->cron_expression))
            ->getNextRunDate(Carbon::instance($from)->setTimezone($this->timezoneName()), 0, false, $this->timezoneName());

        return Carbon::instance($next)->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /** Due now? A never-run schedule is due when its cron matches the current minute. */
    public function isDue(?\DateTimeInterface $now = null): bool
    {
        $now = Carbon::instance($now ?? now());

        return $this->next_run_at !== null
            ? $this->next_run_at->lte($now)
            : (new CronExpression($this->cron_expression))->isDue($now->copy()->setTimezone($this->timezoneName()), $this->timezoneName());
    }
}
