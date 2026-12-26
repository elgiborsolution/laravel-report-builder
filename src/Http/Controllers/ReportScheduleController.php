<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Http\Controllers;

use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use ElgiborSolution\AdvancedReports\Support\Permissions;
use ElgiborSolution\AdvancedReports\AdvancedReportsManager;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportSchedule;
use Cron\CronExpression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Schedule CRUD. Routes are guarded by Reports.Schedules.* permissions; the
 * schedule owner (creator) must also be allowed to export the report.
 */
class ReportScheduleController
{
    public function __construct(protected AdvancedReportsManager $manager) {}

    /** List schedules: own schedules, or all with `Reports.Schedules.Manage`. */
    public function index(Request $request): JsonResponse
    {
        $page = ReportSchedule::query()
            ->when(! $this->canManage($request), fn ($q) => $q->where('user_id', $request->user()->getAuthIdentifier()))
            ->latest('id')->paginate(20);

        return Envelope::enabled() ? Envelope::paginated($page) : response()->json($page);
    }

    /** Show a schedule (owner, or `Reports.Schedules.Manage`). */
    public function show(Request $request, ReportSchedule $schedule): JsonResponse
    {
        $this->authorizeSchedule($request, $schedule);

        return Envelope::enabled() ? Envelope::success($schedule) : response()->json(['data' => $schedule]);
    }

    /** Create a schedule for a report the caller may export (owner = caller). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $report = Report::query()->where('uuid', $data['report'])->firstOrFail();
        $this->manager->authorize('export', $report, $request->user());

        $schedule = new ReportSchedule;
        $schedule->forceFill([
            ...collect($data)->except('report')->all(),
            'report_id' => $report->id,
            'user_id' => $request->user()->getAuthIdentifier(),
            'tenant_id' => $report->tenant_id,
            'next_run_at' => null,
        ])->save();

        return Envelope::enabled() ? Envelope::created($schedule->fresh()) : response()->json(['data' => $schedule->fresh()], 201);
    }

    /** Update a schedule (owner, or `Reports.Schedules.Manage`; manager edits are logged). */
    public function update(Request $request, ReportSchedule $schedule): JsonResponse
    {
        $this->authorizeSchedule($request, $schedule);
        $data = $request->validate($this->rules(false));

        // The job runs as the owner: whoever edits where/what gets mailed, the owner must still be
        // allowed to export the report, and manager edits of another user's schedule are audited.
        if (array_key_exists('recipients', $data) || array_key_exists('parameters', $data)) {
            $userModel = config('auth.providers.users.model');
            $owner = $schedule->user_id && is_string($userModel) ? $userModel::find($schedule->user_id) : null;
            $report = Report::query()->whereKey($schedule->report_id)->first();
            $export = Permissions::name('reports.export');
            if ($owner === null || $report === null
                || Gate::forUser($owner)->denies($export) || Gate::forUser($owner)->denies('export', $report)) {
                abort(422, 'The schedule owner may no longer export this report.');
            }
        }
        if (! $this->isOwner($request, $schedule)) {
            Log::notice('advanced-reports schedule changed by a manager', [
                'schedule_id' => $schedule->id, 'owner_id' => $schedule->user_id,
                'actor_id' => $request->user()->getAuthIdentifier(), 'fields' => array_keys($data),
            ]);
        }

        // Timing changes recompute the next slot on the next runner tick.
        $schedule->forceFill([...$data, 'next_run_at' => isset($data['cron_expression']) || isset($data['timezone']) ? null : $schedule->next_run_at])->save();

        return Envelope::enabled() ? Envelope::success($schedule->fresh()) : response()->json(['data' => $schedule->fresh()]);
    }

    /** Delete a schedule (owner, or `Reports.Schedules.Manage`; manager deletes are logged). */
    public function destroy(Request $request, ReportSchedule $schedule): JsonResponse
    {
        $this->authorizeSchedule($request, $schedule);
        if (! $this->isOwner($request, $schedule)) {
            Log::notice('advanced-reports schedule deleted by a manager', [
                'schedule_id' => $schedule->id, 'owner_id' => $schedule->user_id, 'actor_id' => $request->user()->getAuthIdentifier(),
            ]);
        }
        $schedule->delete();

        return response()->json(null, 204);
    }

    /** Only the owner, or a holder of Reports.Schedules.Manage, may touch a schedule. */
    private function authorizeSchedule(Request $request, ReportSchedule $schedule): void
    {
        if (! $this->isOwner($request, $schedule) && ! $this->canManage($request)) {
            abort(403, 'This action is unauthorized.');
        }
    }

    private function isOwner(Request $request, ReportSchedule $schedule): bool
    {
        return $schedule->user_id !== null && (string) $schedule->user_id === (string) $request->user()->getAuthIdentifier();
    }

    private function canManage(Request $request): bool
    {
        return Gate::forUser($request->user())->allows(Permissions::name('schedules.manage'));
    }

    /** @return array<string,mixed> */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'report' => [$creating ? 'required' : 'prohibited', 'uuid'],
            'name' => [$required, 'string', 'max:255'],
            'cron_expression' => [$required, 'string', 'max:100', function ($attr, $value, $fail) {
                if (! is_string($value) || ! CronExpression::isValidExpression($value)) {
                    $fail('The cron expression is invalid.');
                }
            }],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'format' => [$required, Rule::in(array_keys((array) config('advanced-reports.renderers', [])))],
            'parameters' => ['sometimes', 'array'],
            'recipients' => [$required, 'array', 'min:1', 'max:50'],
            'recipients.*' => ['required', 'email:rfc'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
