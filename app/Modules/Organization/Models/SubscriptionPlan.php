<?php

namespace App\Modules\Organization\Models;

use App\Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubscriptionPlan extends Model
{
    use SoftDeletes;

    protected $table = 'org_subscription_plans';

    protected $fillable = [
        'name',
        'description',
        'price',
        'max_plants',
        'max_staff_per_plant',
        'max_roles_per_plant',
        'max_assets_per_plant',
        'max_spare_parts_per_plant',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'price' => 'float',
        'max_plants' => 'integer',
        'max_staff_per_plant' => 'integer',
        'max_roles_per_plant' => 'integer',
        'max_assets_per_plant' => 'integer',
        'max_spare_parts_per_plant' => 'integer',
        'is_active' => 'boolean',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(TenantSubscription::class, 'subscription_plan_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

