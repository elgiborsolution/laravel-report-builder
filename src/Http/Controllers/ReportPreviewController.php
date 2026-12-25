<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Http\Controllers;

use ElgiborSolution\AdvancedReports\AdvancedReportsManager;
use ElgiborSolution\AdvancedReports\Bridge\SourceMiddleware;
use ElgiborSolution\AdvancedReports\Definitions\ReportDefinition;
use ElgiborSolution\AdvancedReports\Definitions\ReportDefinitionValidator;
use ElgiborSolution\AdvancedReports\Models\Report;
use Illuminate\Http\Request;
use ElgiborSolution\AdvancedReports\Exceptions\DefinitionInvalidException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Preview endpoints for the report designer.
 *
 * Runs reports with a hard cap of 50 rows so the frontend can show
 * a quick preview without executing full (potentially expensive) queries.
 */
class ReportPreviewController
{
    private const PREVIEW_LIMIT = 50;

    public function __construct(
        protected AdvancedReportsManager $manager,
        protected ReportDefinitionValidator $validator,
        protected SourceMiddleware $sourceMiddleware,
    ) {}

    /**
     * Preview an existing (persisted) report.
     */
    public function preview(Request $request, Report $report): Response
    {
        $this->manager->authorize('run', $report, $request->user());

        $parameters = (array) $request->input('parameters', []);

        return $this->runPreview($request, $report, (array) ($report->definition ?? []), $parameters);
    }

    /**
     * Preview from an inline definition (not yet persisted).
     * Route requires the reports.create permission.
     */
    public function inlinePreview(Request $request): Response
    {
        $validated = $request->validate([
            'definition' => ['required', 'array'],
            'definition.data_source' => ['required', 'string'],
            'parameters' => ['sometimes', 'array'],
        ]);

        // validated() would keep only definition.data_source; take the full array.
        $definitionData = (array) $request->input('definition');

        // Temporary Report model (not persisted) for the engine.
        $tempReport = new Report([
            'name' => $definitionData['name'] ?? 'Inline Preview',
            'code' => 'preview_'.uniqid(),
            'data_source' => $definitionData['data_source'],
            'definition' => $definitionData,
            'is_active' => true,
            'is_public' => false,
        ]);

        return $this->runPreview($request, $tempReport, $definitionData, (array) ($validated['parameters'] ?? []));
    }

    private function runPreview(Request $request, Report $report, array $definitionData, array $parameters): Response
    {
        // Inject a meta limit so the QueryBuilderEngine caps rows.
        $definitionData['meta'] = array_merge($definitionData['meta'] ?? [], ['row_limit' => self::PREVIEW_LIMIT]);
        $definition = ReportDefinition::fromArray($definitionData);

        return $this->sourceMiddleware->handle($request, $definition->dataSource, function (Request $request) use ($report, $definition, $parameters) {
            try {
                $this->validator->validate($definition, $parameters);

                $result = $this->manager->engine()->run(
                    report: $report,
                    definition: $definition,
                    parameters: $parameters,
                    user: $request->user(),
                );
            } catch (DefinitionInvalidException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            } catch (\Throwable $e) {
                // Never leak SQL/driver text to clients; log it under a correlation id.
                $errorId = (string) Str::uuid();
                Log::error('advanced-reports preview failed', ['error_id' => $errorId, 'exception' => $e]);

                return response()->json(array_filter([
                    'message' => 'Preview failed.',
                    'error_id' => $errorId,
                    'detail' => config('app.debug') ? $e->getMessage() : null,
                ]), 422);
            }

            // Only declared columns and formulas leave the server (never hidden/undeclared fields).
            $visible = array_merge(
                array_column($result->columns, 'field'),
                array_filter(array_column($result->formulas, 'name')),
            );
            $rowCount = (int) ($result->metadata['row_count'] ?? 0);

            return response()->json([
                'columns' => $result->columns,
                'rows' => $result->rows->take(self::PREVIEW_LIMIT)->map(fn ($row) => Arr::only((array) $row, $visible))->values()->all(),
                'aggregates' => $result->aggregates,
                'groups' => $result->groups ?? [],
                'row_count' => min($rowCount, self::PREVIEW_LIMIT),
                'truncated' => $rowCount > self::PREVIEW_LIMIT,
                'metadata' => ['row_count' => min($rowCount, self::PREVIEW_LIMIT), 'truncated' => $rowCount > self::PREVIEW_LIMIT],
            ]);
        });
    }
}
