<?php

declare(strict_types=1);

namespace ElgiborSolution\AdvancedReports\Models;

use Illuminate\Database\Eloquent\Model;

abstract class BaseModel extends Model
{
    public function getConnectionName(): ?string
    {
        return config('advanced-reports.database.connection');
    }
}
