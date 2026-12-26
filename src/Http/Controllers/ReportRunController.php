<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Http\Controllers;

use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use ElgiborSolution\AdvancedReports\AdvancedReportsManager;
use ElgiborSolution\AdvancedReports\Bridge\SourceMiddleware;
use ElgiborSolution\AdvancedReports\Http\Requests\RunReportRequest;
use ElgiborSolution\AdvancedReports\Http\Resources\ReportRunResource;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportRun;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ReportRunController
{
    public function __construct(
        protected AdvancedReportsManager $manager,
        protected SourceMiddleware $sourceMiddleware,
    ) {}

    /**
     * List runs for a report.
     *
     * Allowed by ReportPolicy `view`: report owner, public report, a report permission row, or `Reports.Reports.View`.
     */
    public function index(Report $report): JsonResponse
    {
        $this->manager->authorize('view', $report, auth()->user());

        $runs = $report->runs()->latest()->limit(50)->get();

        return Envelope::enabled() ? Envelope::success(ReportRunResource::collection($runs)) : response()->json(ReportRunResource::collection($runs));
    }

    /**
     * Execute a report run.
     *
     * Response shape depends on `format`:
     *  - html  -> Response with HTML body
     *  - json  -> array (rendered by JsonRenderer)
     *  - default -> ReportResult metadata + run record
     *
     * Allowed by ReportPolicy `run`: report owner, public report, a `run`/`view` report permission row, or `Reports.Reports.Run`.
     */
    public function run(RunReportRequest $request, Report $report): Response
    {
        return $this->sourceMiddleware->handle($request, $report->sourceKey(), fn () => $this->doRun($request, $report));
    }

    private function doRun(RunReportRequest $request, Report $report): Response
    {
        $parameters = (array) $request->validated('parameters', []);
        $format = $request->validated('format');

        if ($format) {
            // Render directly (also creates a run record internally).
            $rendered = $this->manager->render($report, $format, $parameters);

            if ($format === 'json') {
                return Envelope::enabled() ? Envelope::success($rendered) : response()->json($rendered);
            }

            return response($rendered);
        }

        // No format requested -> run and return metadata.
        $result = $this->manager->run($report, $parameters);
        $runId = $result->metadata['run_id'] ?? null;
        $run = $runId ? ReportRun::find($runId) : null;

        $body = [
            'run' => $run ? (new ReportRunResource($run))->toArray(request()) : null,
            'metadata' => $result->metadata,
            'columns' => $result->columns,
            'row_count' => $result->metadata['row_count'] ?? 0,
            'aggregates' => $result->aggregates,
            'drilldowns' => array_map(fn ($dd) => [
                'trigger' => $dd['trigger'] ?? null,
                'type' => $dd['type'] ?? null,
                'target' => $dd['target'] ?? null,
                '_meta' => $dd['_meta'] ?? null,
            ], $result->drilldowns),
        ];

        return Envelope::enabled() ? Envelope::success($body) : response()->json($body);
    }

    /**
     * Show a single run record.
     *
     * Allowed by ReportPolicy `view` on the run's report.
     */
    public function show(ReportRun $run): ReportRunResource|JsonResponse
    {
        $this->manager->authorize('view', $run->report, auth()->user());

        return Envelope::enabled() ? Envelope::success(new ReportRunResource($run)) : new ReportRunResource($run);
    }
}
