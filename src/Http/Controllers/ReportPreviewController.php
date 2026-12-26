<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Http\Controllers;

use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use Dedoc\Scramble\Attributes\BodyParameter;
use Dedoc\Scramble\Attributes\Response as ApiResponse;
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

    private const PREVIEW_TYPE = 'array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, aggregates: array<string, mixed>, groups: array<mixed>, row_count: int, truncated: bool, metadata: array{row_count: int, truncated: bool}}';

    public function __construct(
        protected AdvancedReportsManager $manager,
        protected ReportDefinitionValidator $validator,
        protected SourceMiddleware $sourceMiddleware,
    ) {}

    /**
     * Preview an existing (persisted) report.
     *
     * Returns at most 50 rows. Allowed by ReportPolicy `run`: report owner, public report, a `run`/`view`
     * report permission row, or `Reports.Reports.Run`.
     */
    #[BodyParameter('parameters', 'Report parameter values keyed by parameter name.', required: false, type: 'array<string, mixed>')]
    #[ApiResponse(200, 'Preview result (max 50 rows).', type: self::PREVIEW_TYPE)]
    public function preview(Request $request, Report $report): Response
    {
        $this->manager->authorize('run', $report, $request->user());

        $parameters = (array) $request->input('parameters', []);

        return $this->runPreview($request, $report, (array) ($report->definition ?? []), $parameters);
    }

    /**
     * Preview from an inline definition (not yet persisted).
     *
     * Returns at most 50 rows.
     */
    #[ApiResponse(200, 'Preview result (max 50 rows).', type: self::PREVIEW_TYPE)]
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
                return Envelope::enabled() ? Envelope::error($e->getMessage(), 422) : response()->json(['message' => $e->getMessage()], 422);
            } catch (\Throwable $e) {
                // Never leak SQL/driver text to clients; log it under a correlation id.
                $errorId = (string) Str::uuid();
                Log::error('advanced-reports preview failed', ['error_id' => $errorId, 'exception' => $e]);

                if (Envelope::enabled()) {
                    return Envelope::error(config('app.debug') ? 'Preview failed: '.$e->getMessage() : 'Preview failed.', 422);
                }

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

            $body = [
                'columns' => $result->columns,
                'rows' => $result->rows->take(self::PREVIEW_LIMIT)->map(fn ($row) => Arr::only((array) $row, $visible))->values()->all(),
                'aggregates' => $result->aggregates,
                'groups' => $result->groups ?? [],
                'row_count' => min($rowCount, self::PREVIEW_LIMIT),
                'truncated' => $rowCount > self::PREVIEW_LIMIT,
                'metadata' => ['row_count' => min($rowCount, self::PREVIEW_LIMIT), 'truncated' => $rowCount > self::PREVIEW_LIMIT],
            ];

            return Envelope::enabled() ? Envelope::success($body) : response()->json($body);
        });
    }
}
