<?php

namespace App\Modules\Auth\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Foundation\Tenancy\TenantScoped;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;

class ShiftGroup extends Model
{
    use TenantScoped, SoftDeletes;

    protected $table = 'auth_shift_groups';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'name',
        'code',
        'description',
        'color',
        'is_active',
    ];

    protected $casts = [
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

    public function members(): HasMany
    {
        return $this->hasMany(User::class, 'shift_group_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(GroupShiftSchedule::class, 'shift_group_id');
    }
}
