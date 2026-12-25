<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Models\Concerns;

use ElgiborSolution\AdvancedReports\Security\TenantScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Opt-in tenant scoping. Models use this trait when multi-tenant isolation
 * is required. The tenant resolver is configurable.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        // Resolves the tenant from the `advanced-reports.tenant` binding, the configured
        // resolver, or the authenticated user's tenant column (see TenantScope).
        static::addGlobalScope('tenant', function (Builder $builder) {
            app(TenantScope::class)->apply($builder, $builder->getModel());
        });

        static::creating(function ($model) {
            $column = config('advanced-reports.security.tenant_column', 'tenant_id');
            if (config('advanced-reports.security.enforce_tenant_scope', true) && $model->getAttribute($column) === null) {
                $model->setAttribute($column, app(TenantScope::class)->resolveTenantId());
            }
        });
    }
}
