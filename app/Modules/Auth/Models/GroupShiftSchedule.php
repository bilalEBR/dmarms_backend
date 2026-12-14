<?php

namespace App\Modules\Auth\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Foundation\Tenancy\TenantScoped;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;

class GroupShiftSchedule extends Model
{
    use TenantScoped;

    protected $table = 'auth_group_shift_schedules';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'shift_group_id',
        'shift_template_id',
        'schedule_date',
        'is_rest_day',
        'effective_from',
        'effective_to',
    ];

    protected $casts = [
        'is_rest_day' => 'boolean',
        'schedule_date' => 'date:Y-m-d',
        'effective_from' => 'datetime',
        'effective_to' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class, 'plant_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ShiftGroup::class, 'shift_group_id');
    }

    public function shiftTemplate(): BelongsTo
    {
        return $this->belongsTo(ShiftTemplate::class, 'shift_template_id');
    }
}
