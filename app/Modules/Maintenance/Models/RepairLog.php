<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Auth\Models\User;
use App\Foundation\Tenancy\TenantScoped;

class RepairLog extends Model
{
    use TenantScoped;

    protected $table = 'maint_repair_logs';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'work_order_id',
        'technician_user_id',
        'repair_action_summary',
        'repair_secret_notes',
        'labor_hours',
        'photo_path',
        'technical_manager_approved',
        'operator_verified',
    ];

    protected $casts = [
        'technical_manager_approved' => 'boolean',
        'operator_verified' => 'boolean',
        'labor_hours' => 'decimal:2',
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
}