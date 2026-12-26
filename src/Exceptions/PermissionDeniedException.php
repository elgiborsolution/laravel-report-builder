<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Exceptions;

use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\Support\Http\ApiResponse;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PermissionDeniedException extends AdvancedReportException
{
    public function __construct(public string $ability, public Report $report)
    {
        parent::__construct("User is not authorized to [{$ability}] report [{$report->code}].");
    }

    public function render(Request $request): JsonResponse
    {
        // Package routes with the envelope on answer the envelope; host routes keep the legacy body.
        return ApiResponse::enabled() && PackageRoutes::packageOf($request) !== null
            ? ApiResponse::error('This action is unauthorized.', 403)
            : response()->json(['message' => 'This action is unauthorized.'], 403);
    }
}
