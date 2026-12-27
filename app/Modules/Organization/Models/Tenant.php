<?php

namespace App\Modules\Organization\Models;

use App\Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class Tenant extends Model
{
    use SoftDeletes;

    protected $table = 'org_tenants';
    protected $fillable = ['city_id', 'company_name', 'industry_type', 'logo_path', 'is_active'];

    protected $appends = ['logo_url'];

    public function getLogoUrlAttribute(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }

        return Storage::disk(config('uploads.disk', 'public'))->url($this->logo_path);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function plants(): HasMany
    {
        return $this->hasMany(Plant::class);
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    public function managers(): HasMany
    {
        return $this->hasMany(User::class, 'tenant_id')
            ->whereHas('roles', fn ($query) => $query->where('name', 'Company Manager'));
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(TenantSubscription::class, 'tenant_id');
    }
}