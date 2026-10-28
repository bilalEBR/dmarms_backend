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

    public const STATUS_PENDING = 'Pending';
    public const STATUS_ASSIGNED = 'Assigned';
    public const STATUS_IN_PROGRESS = 'In-Progress';
    public const STATUS_HANDOVER = 'Handover';
    public const STATUS_READY_FOR_VERIFICATION = 'Ready_For_Verification';
    public const STATUS_REOPENED = 'Reopened';
    public const STATUS_READY_FOR_CLOSURE = 'Ready_For_Closure';
    public const STATUS_COMPLETED = 'Completed';
    public const STATUS_REJECTED = 'Rejected';

    public const OPEN_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ASSIGNED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_HANDOVER,
        self::STATUS_READY_FOR_VERIFICATION,
        self::STATUS_REOPENED,
        self::STATUS_READY_FOR_CLOSURE,
    ];

    public const PRODUCTION_PENDING = 'Pending';
    public const PRODUCTION_APPROVED = 'Approved';
    public const PRODUCTION_REJECTED = 'Rejected';

    public const SOURCE_OPERATOR = 'Operator_Report';
    public const SOURCE_MANAGER = 'Manager_Manual';
    public const SOURCE_PM = 'PM_Schedule';

    protected $table = 'maint_work_orders';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'department_id',
        'asset_item_id',
        'fault_category_id',
        'reported_by_user_id',
        'assigned_tech_id',
        'assigned_at',
        'assigned_by',
        'work_order_number',
        'type',
        'priority',
        'status',
        'source',
        'requires_downtime',
        'issue_description',
        'downtime_start_at',
        'downtime_end_at',
        'accepted_at',
        'started_at',
        'handover_at',
        'handover_notes',
        'ready_for_verification_at',
        'production_verification_status',
        'production_verified_at',
        'production_verified_by',
        'production_rejection_reason',
        'soft_closed_at',
        'mttr_minutes',
        'closed_at',
        'closed_by',
        'reopened_at',
        'reopen_reason',
        'cancellation_reason',
        'selected_repair_log_id',
    ];

    protected $casts = [
        'requires_downtime' => 'boolean',
        'downtime_start_at' => 'datetime',
        'downtime_end_at' => 'datetime',
        'assigned_at' => 'datetime',
        'accepted_at' => 'datetime',
        'started_at' => 'datetime',
        'handover_at' => 'datetime',
        'ready_for_verification_at' => 'datetime',
        'production_verified_at' => 'datetime',
        'soft_closed_at' => 'datetime',
        'mttr_minutes' => 'integer',
        'closed_at' => 'datetime',
        'reopened_at' => 'datetime',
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

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function productionVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'production_verified_by');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * The latest repair-log revision. The full history is available through
     * repairLogs() so the Technical Manager can review superseded attempts.
     */
    public function repairLog(): HasOne
    {
        return $this->hasOne(RepairLog::class, 'work_order_id')->latestOfMany('revision_number');
    }

    public function repairLogs(): HasMany
    {
        return $this->hasMany(RepairLog::class, 'work_order_id');
    }

    public function selectedRepairLog(): BelongsTo
    {
        return $this->belongsTo(RepairLog::class, 'selected_repair_log_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(WorkOrderPhoto::class, 'work_order_id');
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
