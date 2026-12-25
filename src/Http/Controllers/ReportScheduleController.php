<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Http\Controllers;

use ElgiborSolution\AdvancedReports\AdvancedReportsManager;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportSchedule;
use Cron\CronExpression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Schedule CRUD. Routes are guarded by Reports.Schedules.* permissions; the
 * schedule owner (creator) must also be allowed to export the report.
 */
class ReportScheduleController
{
    public function __construct(protected AdvancedReportsManager $manager) {}

    public function index(): JsonResponse
    {
        return response()->json(ReportSchedule::query()->latest('id')->paginate(20));
    }

    public function show(ReportSchedule $schedule): JsonResponse
    {
        return response()->json(['data' => $schedule]);
    }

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

        return response()->json(['data' => $schedule->fresh()], 201);
    }

    public function update(Request $request, ReportSchedule $schedule): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        // Timing changes recompute the next slot on the next runner tick.
        $schedule->forceFill([...$data, 'next_run_at' => isset($data['cron_expression']) || isset($data['timezone']) ? null : $schedule->next_run_at])->save();

        return response()->json(['data' => $schedule->fresh()]);
    }

    public function destroy(ReportSchedule $schedule): JsonResponse
    {
        $schedule->delete();

        return response()->json(null, 204);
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
