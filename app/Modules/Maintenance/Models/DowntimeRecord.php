<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Asset\Models\AssetItem;
use App\Foundation\Tenancy\TenantScoped;

class DowntimeRecord extends Model
{
    use TenantScoped;

    protected $table = 'maint_downtime_records';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'asset_item_id',
        'work_order_id',
        'downtime_category',
        'utility_type',
        'is_unplanned_failure',
        'started_at',
        'ended_at',
        'total_downtime_minutes',
        'root_cause_notes',
    ];

    protected $casts = [
        'is_unplanned_failure' => 'boolean',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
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

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_id');
    }
}