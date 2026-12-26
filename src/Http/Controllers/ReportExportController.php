<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Http\Controllers;

use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use ElgiborSolution\AdvancedReports\AdvancedReportsManager;
use ElgiborSolution\AdvancedReports\Bridge\SourceMiddleware;
use ElgiborSolution\AdvancedReports\Http\Requests\ExportReportRequest;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportExport;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ReportExportController
{
    public function __construct(
        protected AdvancedReportsManager $manager,
        protected SourceMiddleware $sourceMiddleware,
    ) {}

    /**
     * Export synchronously or queue the export.
     *
     * Synchronous: the rendered file (pdf/xlsx/csv download) or JSON for `json`. Queued (`queued: true`
     * or config `export.queue.enabled`): 202 with `export_uuid`; poll `GET exports/{export}`.
     * Allowed by ReportPolicy `export`: report owner, public report, an `export`/`view` report permission row, or `Reports.Reports.Export`.
     */
    public function export(ExportReportRequest $request, Report $report): Response
    {
        return $this->sourceMiddleware->handle($request, $report->sourceKey(), fn () => $this->doExport($request, $report));
    }

    private function doExport(ExportReportRequest $request, Report $report): Response
    {
        $data = $request->validated();
        $format = (string) $data['format'];
        $parameters = (array) ($data['parameters'] ?? []);
        $queued = (bool) ($data['queued'] ?? config('advanced-reports.export.queue.enabled', false));

        $options = collect($data)
            ->except(['format', 'parameters', 'queued'])
            ->toArray();

        if ($queued) {
            $export = $this->manager->queueExport($report, $format, $parameters, $options);

            return Envelope::enabled()
                ? Envelope::success(['export_uuid' => $export->uuid, 'status' => $export->status], 'Export queued.', 202)
                : response()->json([
                    'message' => 'Export queued.',
                    'export_uuid' => $export->uuid,
                    'status' => $export->status,
                ], 202);
        }

        $rendered = $this->manager->export($report, $format, $parameters, $options);

        // Renderers return a Response (csv/pdf/xlsx), an array (json) or a string (html).
        return match (true) {
            $rendered instanceof Response => $rendered,
            is_array($rendered) => Envelope::enabled() ? Envelope::success($rendered) : response()->json($rendered),
            default => response((string) $rendered),
        };
    }

    /**
     * Show a single export record (polling endpoint for queued exports).
     *
     * Allowed by ReportPolicy `view` on the export's report.
     */
    public function show(ReportExport $export): JsonResponse
    {
        $this->manager->authorize('view', $export->report, auth()->user());

        $body = [
            'uuid' => $export->uuid,
            'status' => $export->status,
            'format' => $export->format,
            'file_path' => $export->file_path,
            'disk' => $export->disk,
            'completed_at' => $export->completed_at?->toIso8601String(),
            // Stored message may hold SQL/driver text: only expose it in debug mode.
            'error_message' => $export->error_message === null ? null
                : (config('app.debug') ? $export->error_message : 'Export failed.'),
        ];

        return Envelope::enabled() ? Envelope::success($body) : response()->json($body);
    }

    /**
     * Download a completed export's file.
     *
     * Allowed by ReportPolicy `export` on the export's report.
     */
    public function download(ReportExport $export): Response
    {
        $this->manager->authorize('export', $export->report, auth()->user());

        if ($export->status !== ReportExport::STATUS_COMPLETED || ! $export->file_path) {
            return Envelope::enabled() ? Envelope::error('Export file is not ready.', 409) : response()->json(['message' => 'Export file is not ready.'], 409);
        }

        $disk = \Illuminate\Support\Facades\Storage::disk($export->disk);

        if (! $disk->exists($export->file_path)) {
            return Envelope::enabled() ? Envelope::error('Export file not found on disk.', 404) : response()->json(['message' => 'Export file not found on disk.'], 404);
        }

        return $disk->download($export->file_path);
    }
}
