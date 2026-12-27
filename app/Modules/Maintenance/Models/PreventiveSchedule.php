<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Asset\Models\AssetItem;
use App\Foundation\Tenancy\TenantScoped;

class PreventiveSchedule extends Model
{
    use TenantScoped, SoftDeletes;

    protected $table = 'maint_preventive_schedules';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'asset_item_id',
        'assigned_tech_id',
        'title',
        'frequency_type',
        'frequency_interval',
        'last_performed_at',
        'next_due_date',
        'is_active',
    ];

    protected $casts = [
        'last_performed_at' => 'date',
        'next_due_date' => 'date',
        'is_active' => 'boolean',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class, 'plant_id');
    }

    public function assetItem(): BelongsTo
    {
        return $this->belongsTo(AssetItem::class, 'asset_item_id');
    }

    public function assignedTech(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Auth\Models\User::class, 'assigned_tech_id');
    }
}