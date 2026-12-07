<?php

namespace App\Modules\Analytics\Models;

use App\Foundation\Tenancy\TenantScoped;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Plant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnalyticsPlantThreshold extends Model
{
    use TenantScoped;

    protected $table = 'analytics_plant_thresholds';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'baseline_hours',
        'mtbf_healthy_hours',
        'mtbf_moderate_hours',
        'mttr_healthy_minutes',
        'mttr_moderate_minutes',
        'availability_healthy_percent',
        'availability_moderate_percent',
        'cost_healthy_etb',
        'cost_moderate_etb',
        'cost_watchlist_percent',
        'cost_replace_percent',
        'updated_by_user_id',
    ];

    protected $casts = [
        'baseline_hours' => 'float',
        'mtbf_healthy_hours' => 'float',
        'mtbf_moderate_hours' => 'float',
        'mttr_healthy_minutes' => 'integer',
        'mttr_moderate_minutes' => 'integer',
        'availability_healthy_percent' => 'float',
        'availability_moderate_percent' => 'float',
        'cost_healthy_etb' => 'float',
        'cost_moderate_etb' => 'float',
        'cost_watchlist_percent' => 'float',
        'cost_replace_percent' => 'float',
    ];

    public static function defaults(): array
    {
        return [
            'baseline_hours' => 24.0,
            'mtbf_healthy_hours' => 16.0,
            'mtbf_moderate_hours' => 6.0,
            'mttr_healthy_minutes' => 60,
            'mttr_moderate_minutes' => 180,
            'availability_healthy_percent' => 95.0,
            'availability_moderate_percent' => 85.0,
            'cost_healthy_etb' => 5000.0,
            'cost_moderate_etb' => 15000.0,
            'cost_watchlist_percent' => 50.0,
            'cost_replace_percent' => 70.0,
        ];
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class, 'plant_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}

