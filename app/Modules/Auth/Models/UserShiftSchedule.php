<?php

namespace App\Modules\Auth\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Foundation\Tenancy\TenantScoped;

class UserShiftSchedule extends Model
{
    use TenantScoped;

    protected $table = 'auth_user_shift_schedules';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'user_id',
        'shift_template_id',
        'is_rest_day',
        'work_date',
    ];

    protected $casts = [
        'is_rest_day' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function shiftTemplate(): BelongsTo
    {
        return $this->belongsTo(ShiftTemplate::class, 'shift_template_id');
    }
}