<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Department;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Foundation\Tenancy\TenantScoped;

class WorkOrder extends Model
{
    use TenantScoped;

    protected $table = 'maint_work_orders';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'department_id',
        'asset_item_id',
        'fault_category_id',
        'reported_by_user_id',
        'assigned_tech_id',
        'work_order_number',
        'type',
        'priority',
        'status',
        'issue_description',
        'downtime_start_at',
        'downtime_end_at',
    ];

    protected $casts = [
        'downtime_start_at' => 'datetime',
        'downtime_end_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class, 'plant_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function assetItem(): BelongsTo
    {
        return $this->belongsTo(AssetItem::class, 'asset_item_id');
    }

    public function faultCategory(): BelongsTo
    {
        return $this->belongsTo(FaultCategory::class, 'fault_category_id');
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }

    public function assignedTech(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_tech_id');
    }

    public function repairLog(): HasOne
    {
        return $this->hasOne(RepairLog::class, 'work_order_id');
    }

    public function usedSpareParts(): HasMany
    {
        return $this->hasMany(WorkOrderSparePart::class, 'work_order_id');
    }

    public function downtimeRecord(): HasOne
    {
        return $this->hasOne(DowntimeRecord::class, 'work_order_id');
    }
}