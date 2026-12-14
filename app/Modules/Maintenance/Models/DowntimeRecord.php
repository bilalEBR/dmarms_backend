<?php

namespace App\Modules\Maintenance\Models;

use App\Foundation\Tenancy\TenantScoped;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Auth\Models\User;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DowntimeRecord extends Model
{
    use TenantScoped;

    public const CATEGORY_BREAKDOWN = 'Breakdown_Unplanned';

    public const CATEGORY_UTILITY = 'Utility_Outage';

    public const CATEGORY_PLANNED = 'Planned_Maintenance';

    public const CATEGORY_OPERATIONAL = 'Operational_Delay';

    public const CATEGORY_PRODUCTION_STARTUP = 'Production_Issue_Startup';

    public const CATEGORY_QUALITY = 'Quality_Issue';

    public const CATEGORY_AUTONOMOUS_PROACTIVE = 'Autonomous_Proactive_Issue';

    /**
     * Categories a Production Operator may register manually. Breakdowns and
     * planned maintenance stay on the work-order / PM flows.
     */
    public const OPERATOR_CATEGORIES = [
        self::CATEGORY_UTILITY,
        self::CATEGORY_PRODUCTION_STARTUP,
        self::CATEGORY_QUALITY,
        self::CATEGORY_AUTONOMOUS_PROACTIVE,
    ];

    public const UTILITY_TYPES = [
        'Power_Outage',
        'Water_Shortage',
        'Compressed_Air_Loss',
        'Gas_Shortage',
        'Network_Outage',
        'Other',
    ];

    protected $table = 'maint_downtime_records';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'asset_item_id',
        'work_order_id',
        'reported_by_user_id',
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

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }
}
