<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Auth\Models\User;
use App\Foundation\Tenancy\TenantScoped;

class RepairLog extends Model
{
    use TenantScoped;

    public const REVIEW_PENDING = 'Pending';
    public const REVIEW_APPROVED = 'Approved';
    public const REVIEW_REVISION_REQUESTED = 'Revision_Requested';
    public const REVIEW_REJECTED = 'Rejected';

    protected $table = 'maint_repair_logs';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'work_order_id',
        'revision_number',
        'technician_user_id',
        'repair_action_summary',
        'repair_secret_notes',
        'labor_hours',
        'photo_path',
        'technical_manager_approved',
        'operator_verified',
        'technical_review_status',
        'technical_reviewed_by',
        'technical_reviewed_at',
        'technical_rejection_reason',
        'submitted_at',
        'superseded_at',
        'superseded_by',
    ];

    protected $appends = ['photo_url'];

    protected $casts = [
        'technical_manager_approved' => 'boolean',
        'operator_verified' => 'boolean',
        'labor_hours' => 'decimal:2',
        'technical_reviewed_at' => 'datetime',
        'submitted_at' => 'datetime',
        'superseded_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class, 'plant_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_id');
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_user_id');
    }

    public function technicalReviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technical_reviewed_by');
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'superseded_by');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(RepairLogStep::class, 'repair_log_id')->orderBy('step_number');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(RepairLogPhoto::class, 'repair_log_id');
    }

    public function usedSpareParts(): HasMany
    {
        return $this->hasMany(WorkOrderSparePart::class, 'repair_log_id');
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(RepairLogFeedback::class, 'repair_log_id')->latest();
    }

    public function getPhotoUrlAttribute(): ?string
    {
        if (! $this->photo_path) {
            return null;
        }

        return \Illuminate\Support\Facades\Storage::disk(config('uploads.disk', 'public'))
            ->url($this->photo_path);
    }
}
