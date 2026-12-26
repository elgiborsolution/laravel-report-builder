<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Http\Controllers;

use ElgiborSolution\Support\Http\ApiResponse as Envelope;
use ElgiborSolution\AdvancedReports\Definitions\ReportSchemaGenerator;
use ElgiborSolution\AdvancedReports\Http\Resources\ReportSourceResource;
use ElgiborSolution\AdvancedReports\Sources\SourceRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReportSourceController
{
    public function __construct(
        protected SourceRegistry $sources,
        protected ReportSchemaGenerator $schema,
    ) {}

    /**
     * List all registered sources (lightweight metadata).
     */
    public function index(): JsonResponse
    {
        return Envelope::enabled() ? Envelope::success($this->schema->allSources()) : response()->json(['data' => $this->schema->allSources()]);
    }

    /**
     * Full schema for one source (fields, parameters, operators, formats).
     * This is what the frontend designer consumes.
     */
    public function schema(string $source): JsonResponse
    {
        if (! $this->sources->has($source)) {
            return Envelope::enabled()
                ? Envelope::error("Source [{$source}] is not registered.", 404)
                : response()->json(['message' => "Source [{$source}] is not registered."], 404);
        }

        return Envelope::enabled() ? Envelope::success($this->schema->forSource($source)) : response()->json($this->schema->forSource($source));
    }

    /**
     * Enhanced schema for the visual report designer.
     *
     * Returns all standard schema data plus field categories, compatible
     * operators per field type, suggested aggregates, and available formats.
     */
    public function designerSchema(string $source): JsonResponse
    {
        if (! $this->sources->has($source)) {
            return Envelope::enabled()
                ? Envelope::error("Source [{$source}] is not registered.", 404)
                : response()->json(['message' => "Source [{$source}] is not registered."], 404);
        }

        return Envelope::enabled() ? Envelope::success($this->schema->forDesigner($source)) : response()->json($this->schema->forDesigner($source));
    }
}
