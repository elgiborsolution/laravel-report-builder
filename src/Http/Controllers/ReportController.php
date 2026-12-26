<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Http\Controllers;

use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use ElgiborSolution\AdvancedReports\AdvancedReportsManager;
use ElgiborSolution\AdvancedReports\Facades\AdvancedReports;
use ElgiborSolution\AdvancedReports\Http\Requests\StoreReportRequest;
use ElgiborSolution\AdvancedReports\Http\Requests\UpdateReportRequest;
use ElgiborSolution\AdvancedReports\Http\Resources\ReportResource;
use ElgiborSolution\AdvancedReports\Models\Report;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReportController
{
    public function __construct(protected AdvancedReportsManager $manager) {}

    /**
     * List reports visible to the current user.
     */
    public function index(): AnonymousResourceCollection|JsonResponse
    {
        $reports = Report::query()
            ->active()
            ->forUser(auth()->id())
            ->latest()
            ->paginate(20);

        return Envelope::enabled() ? Envelope::paginated(ReportResource::collection($reports)) : ReportResource::collection($reports);
    }

    /**
     * Store a new report.
     */
    public function store(StoreReportRequest $request): ReportResource|JsonResponse
    {
        $data = $request->validated();

        $report = Report::create([
            ...$data,
            'definition' => $data['definition'] ?? null,
            'created_by' => auth()->id(),
        ]);

        return Envelope::enabled() ? Envelope::created(new ReportResource($report->load('runs'))) : new ReportResource($report->load('runs'));
    }

    /**
     * Show a single report.
     *
     * Allowed by ReportPolicy `view`: report owner, public report, a report permission row, or `Reports.Reports.View`.
     */
    public function show(Report $report): ReportResource|JsonResponse
    {
        $this->manager->authorize('view', $report, auth()->user());

        return Envelope::enabled() ? Envelope::success(new ReportResource($report->load(['runs', 'exports']))) : new ReportResource($report->load(['runs', 'exports']));
    }

    /**
     * Update a report.
     *
     * Allowed by ReportPolicy `edit`: report owner, an `edit` report permission row, or `Reports.Reports.Edit`.
     */
    public function update(UpdateReportRequest $request, Report $report): ReportResource|JsonResponse
    {
        $this->manager->authorize('edit', $report, auth()->user());

        $report->update($request->validated());

        return Envelope::enabled() ? Envelope::success(new ReportResource($report->fresh())) : new ReportResource($report->fresh());
    }

    /**
     * Delete a report.
     *
     * Allowed by ReportPolicy `delete`: report owner, a `delete` report permission row, or `Reports.Reports.Delete`.
     */
    public function destroy(Report $report): JsonResponse
    {
        $this->manager->authorize('delete', $report, auth()->user());

        $report->delete();

        return response()->json(null, 204);
    }
}
