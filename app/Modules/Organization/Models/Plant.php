<?php

namespace App\Modules\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Foundation\Tenancy\TenantScoped;
use App\Modules\Auth\Models\User;

class Plant extends Model
{
    use TenantScoped, SoftDeletes;

    protected $table = 'org_plants';
    protected $fillable = ['tenant_id', 'city_id', 'plant_name', 'code', 'is_active'];

    /** A plant row is identified by its own primary key. */
    protected static function plantScopeColumn(): string
    {
        return 'id';
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    public function managers(): HasMany
    {
        return $this->hasMany(User::class, 'plant_id')
            ->whereHas('roles', fn ($query) => $query->where('name', 'Plant Manager'));
    }
}