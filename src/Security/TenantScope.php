<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Security;

use ElgiborSolution\AdvancedReports\Support\Permissions;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Gate;

/**
 * Global scope that automatically filters queries to the current tenant.
 * Applied to all package models that use the BelongsToTenant trait.
 *
 * The tenant is resolved by resolveTenantId(): the container binding `advanced-reports.tenant`
 * first, then ElgiborSolution\Support\Tenancy\TenantResolver::current().
 */
class TenantScope implements Scope
{
    public function __construct(protected Container $container) {}

    public function apply(Builder $builder, Model $model): void
    {
        if (! config('advanced-reports.security.enforce_tenant_scope', true)) {
            return;
        }

        $column = config('advanced-reports.security.tenant_column', 'tenant_id');
        $tenantId = $this->resolveTenantId();

        if ($tenantId !== null) {
            $builder->where($model->qualifyColumn($column), $tenantId);

            return;
        }

        // Fail closed: a tenant-less user sees nothing unless granted the view-all permission.
        // Console/queue work without a user (commands, queued exports authorized at dispatch) is unscoped.
        $user = $this->container->make('auth')->user();
        if ($user === null && $this->container->runningInConsole()) {
            return;
        }
        $viewAll = Permissions::name('tenants.view_all');
        if ($user === null || ! Gate::forUser($user)->allows($viewAll)) {
            $builder->whereRaw('1 = 0');
        }
    }

    /**
     * The tenant the package models (and server parameter `tenant`) are scoped to.
     * Explicit tenants come first: the `advanced-reports.tenant` binding (set per schedule run),
     * then TenantResolver::current() (a runAs() tenant, an authorized X-Tenant, the user's tenant).
     */
    public function resolveTenantId(): ?string
    {
        if ($this->container->bound('advanced-reports.tenant')) {
            return self::key($this->container->make('advanced-reports.tenant'));
        }

        // Scoped binding: resolve per call, never keep it (it carries runAs() state).
        return self::key($this->container->make(TenantResolver::class)->current());
    }

    /**
     * Tenant keys are strings end to end (an int 5 becomes "5"): the columns are varchar and PostgreSQL rejects
     * varchar = integer, so a tenant is always bound as a string.
     */
    public static function key(mixed $tenant): ?string
    {
        if (! is_scalar($tenant)) {
            return null;
        }
        $tenant = trim((string) $tenant);

        return $tenant === '' ? null : $tenant;
    }

    public function remove(Builder $builder, Model $model): void
    {
        $qualified = $model->qualifyColumn(config('advanced-reports.security.tenant_column', 'tenant_id'));
        $query = $builder->getQuery();

        $wheres = [];
        $bindings = [];
        $offset = 0;
        foreach ($query->wheres as $where) {
            $count = $this->bindingCount($where);
            $isTenant = ($where['type'] ?? null) === 'Basic' && ($where['column'] ?? null) === $qualified;
            if (! $isTenant) {
                $wheres[] = $where;
                array_push($bindings, ...array_slice($query->bindings['where'], $offset, $count));
            }
            $offset += $count;
        }

        $query->wheres = $wheres;
        $query->bindings['where'] = $bindings;
    }

    /**
     * Number of "where" bindings a where clause contributes.
     * shortcut: whereRaw() bindings are not recorded on the clause and count as 0;
     * upgrade if raw clauses ever precede the tenant clause.
     */
    private function bindingCount(array $where): int
    {
        if (isset($where['query'])) {
            return count($where['query']->getBindings());
        }
        $values = $where['values'] ?? (array_key_exists('value', $where) ? [$where['value']] : []);

        return count(array_filter((array) $values, fn ($v) => ! $v instanceof Expression));
    }
}
