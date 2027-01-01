<?php

namespace App\Modules\Auth\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use App\Foundation\Tenancy\TenantScoped;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Department;

class User extends Authenticatable
{
    use HasApiTokens, HasRoles, Notifiable, TenantScoped, SoftDeletes;

    protected $table = 'auth_users';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'department_id',
        'default_shift_template_id',
        'shift_group_id',
        'name',
        'email',
        'phone_number',
        'avatar_path',
        'password',
        'is_active',
    ];

    protected $appends = [
        'avatar_url',
    ];

    public function getAvatarUrlAttribute(): ?string
    {
        if (! $this->avatar_path) {
            return null;
        }

        return \Illuminate\Support\Facades\Storage::disk(config('uploads.disk', 'public'))->url($this->avatar_path);
    }

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'password' => 'hashed',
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

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function defaultShiftTemplate(): BelongsTo
    {
        return $this->belongsTo(ShiftTemplate::class, 'default_shift_template_id');
    }

    public function shiftGroup(): BelongsTo
    {
        return $this->belongsTo(ShiftGroup::class, 'shift_group_id');
    }

    public function shiftSchedules(): HasMany
    {
        return $this->hasMany(UserShiftSchedule::class, 'user_id');
    }

    public function sendPasswordResetNotification($token): void
    {
        $frontendUrl = rtrim(config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000')), '/');
        $resetUrl = "{$frontendUrl}/reset-password?token={$token}&email=" . urlencode($this->email);

        $this->notify(new \App\Modules\Auth\Notifications\ResetPasswordNotification($resetUrl));
    }
}