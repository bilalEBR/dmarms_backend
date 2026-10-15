<?php

namespace App\Modules\Organization\Models;

use App\Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model
{
    protected $table = 'org_tenants';
    protected $fillable = ['city_id', 'company_name', 'industry_type', 'is_active'];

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
}