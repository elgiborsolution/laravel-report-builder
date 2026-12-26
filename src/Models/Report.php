<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Models;

use ElgiborSolution\AdvancedReports\Models\Concerns\BelongsToTenant;
use ElgiborSolution\AdvancedReports\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $uuid
 * @property string $name
 * @property string $code
 * @property ?string $description
 * @property string $data_source
 * @property ?array $definition
 * @property ?int $created_by
 * @property ?string $tenant_id
 * @property bool $is_public
 * @property bool $is_active
 */
class Report extends BaseModel
{
    protected $table = 'advanced_reports';

    use HasUuid;
    use BelongsToTenant;
    use SoftDeletes;

    protected $guarded = [];

    protected $casts = [
        'definition' => 'array',
        'is_public' => 'boolean',
        'is_active' => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | Scopes
    |--------------------------------------------------------------------------
    */

    /** Source key the engine will read from (definition wins over the column). */
    public function sourceKey(): string
    {
        return (string) (($this->definition['data_source'] ?? null) ?: $this->data_source);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopePublic(Builder $query): Builder
    {
        return $query->where('is_public', true);
    }

    public function scopeForUser(Builder $query, ?int $userId): Builder
    {
        if ($userId === null) {
            return $query->where('is_public', true);
        }

        return $query->where(function (Builder $q) use ($userId) {
            $q->where('is_public', true)
                ->orWhere('created_by', $userId)
                ->orWhereHas('permissions', function (Builder $p) use ($userId) {
                    $p->where('user_id', $userId);
                });
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function creator(): BelongsTo
    {
        return $this->belongsTo(
            config('auth.providers.users.model', \App\Models\User::class),
            'created_by'
        );
    }

    public function runs(): HasMany
    {
        return $this->hasMany(ReportRun::class, 'report_id');
    }

    public function exports(): HasMany
    {
        return $this->hasMany(ReportExport::class, 'report_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(ReportSnapshot::class, 'report_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(ReportSchedule::class, 'report_id');
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(ReportPermission::class, 'report_id');
    }
}
