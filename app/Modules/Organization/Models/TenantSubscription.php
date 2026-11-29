<?php

namespace App\Modules\Organization\Models;

use App\Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TenantSubscription extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_TRIAL = 'trial';
    public const STATUS_SUSPENDED = 'suspended';

    protected $table = 'org_tenant_subscriptions';

    protected $fillable = [
        'tenant_id',
        'subscription_plan_id',
        'plan_name',
        'status',
        'max_plants',
        'max_staff_per_plant',
        'max_roles_per_plant',
        'max_assets_per_plant',
        'max_spare_parts_per_plant',
        'starts_at',
        'ends_at',
        'notes',
        'updated_by',
    ];

    protected $casts = [
        'subscription_plan_id' => 'integer',
        'max_plants' => 'integer',
        'max_staff_per_plant' => 'integer',
        'max_roles_per_plant' => 'integer',
        'max_assets_per_plant' => 'integer',
        'max_spare_parts_per_plant' => 'integer',
        'starts_at' => 'date:Y-m-d',
        'ends_at' => 'date:Y-m-d',
    ];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

