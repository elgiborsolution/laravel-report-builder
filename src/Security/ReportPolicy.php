<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Security;

use ElgiborSolution\AdvancedReports\Support\Permissions;
use ElgiborSolution\AdvancedReports\Models\Report;
use ElgiborSolution\AdvancedReports\Models\ReportPermission;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Laravel Gate policy for Report model.
 *
 * A user may perform an action on a report when ANY of these hold:
 *  - the global permission for the action (config `advanced-reports.permissions`,
 *    e.g. Reports.Reports.Export) is granted through the Gate;
 *  - they created the report (all actions);
 *  - the report is public (view / run / export);
 *  - an explicit report permission row grants the action (a `view` row also
 *    grants run and export).
 */
class ReportPolicy
{
    use HandlesAuthorization;

    public function view(?object $user, Report $report): bool
    {
        return $report->is_public
            || $this->isOwner($user, $report)
            || $this->hasPermission($user, $report, ReportPermission::PERMISSION_VIEW)
            || $this->granted($user, 'reports.view');
    }

    public function edit(?object $user, Report $report): bool
    {
        return $this->isOwner($user, $report)
            || $this->hasPermission($user, $report, ReportPermission::PERMISSION_EDIT)
            || $this->granted($user, 'reports.edit');
    }

    public function run(?object $user, Report $report): bool
    {
        return $report->is_public
            || $this->isOwner($user, $report)
            || $this->hasPermission($user, $report, ReportPermission::PERMISSION_RUN)
            || $this->hasPermission($user, $report, ReportPermission::PERMISSION_VIEW)
            || $this->granted($user, 'reports.run');
    }

    public function export(?object $user, Report $report): bool
    {
        return $report->is_public
            || $this->isOwner($user, $report)
            || $this->hasPermission($user, $report, ReportPermission::PERMISSION_EXPORT)
            || $this->hasPermission($user, $report, ReportPermission::PERMISSION_VIEW)
            || $this->granted($user, 'reports.export');
    }

    public function delete(?object $user, Report $report): bool
    {
        return $this->isOwner($user, $report)
            || $this->hasPermission($user, $report, ReportPermission::PERMISSION_DELETE)
            || $this->granted($user, 'reports.delete');
    }

    protected function isOwner(?object $user, Report $report): bool
    {
        return $user !== null && $report->created_by !== null
            && (string) $user->getAuthIdentifier() === (string) $report->created_by;
    }

    /** Global Module.Resource.Action permission, e.g. Reports.Reports.Edit. */
    protected function granted(?object $user, string $key): bool
    {
        $ability = Permissions::name($key);

        return $user instanceof \Illuminate\Contracts\Auth\Authenticatable
            && is_string($ability)
            && Gate::forUser($user)->allows($ability);
    }

    protected function hasPermission(?object $user, Report $report, string $permission): bool
    {
        if ($user === null) {
            return false;
        }

        $userId = $user->getAuthIdentifier();

        return ReportPermission::query()
            ->where('report_id', $report->id)
            ->where('permission', $permission)
            ->where(fn ($q) => $q->where('user_id', $userId)
                ->orWhereIn('role_id', $this->userRoles($user)))
            ->exists();
    }

    /**
     * Extract role IDs from the user. Supports Spatie roles, Sentinel,
     * or a simple getRoleAttribute convention.
     *
     * @return array<int>
     */
    protected function userRoles(object $user): array
    {
        // Spatie
        if (method_exists($user, 'roles') && method_exists($user, 'getRoleNames')) {
            return $user->roles()->pluck('id')->all();
        }

        // Generic attribute
        $roles = $user->roles ?? $user->role_ids ?? [];
        if ($roles instanceof \Illuminate\Database\Eloquent\Collection) {
            return $roles->pluck('id')->all();
        }
        if (is_array($roles)) {
            return array_map(fn ($r) => is_object($r) ? $r->id : (int) $r, $roles);
        }

        return [];
    }
}
