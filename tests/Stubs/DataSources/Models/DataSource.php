<?php

declare(strict_types=1);

namespace ESolution\DataSources\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Minimal test double for elgibor-solution/laravel-form-builder's DataSource,
 * so the bridge can be tested without requiring the form-builder package.
 */
class DataSource extends Model
{
    protected $guarded = [];

    protected $casts = ['columns' => 'array', 'middlewares' => 'array', 'custom_parameters' => 'array', 'use_custom_query' => 'boolean'];

    public function parameters()
    {
        return $this->hasMany(DataSourceParameter::class);
    }
}
