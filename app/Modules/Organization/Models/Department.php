<?php

namespace App\Modules\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Foundation\Tenancy\TenantScoped;
use App\Modules\Auth\Models\User;
use App\Modules\Asset\Models\AssetItem;
use App\Modules\Maintenance\Models\WorkOrder;

class Department extends Model
{
    use TenantScoped, SoftDeletes;

    protected $table = 'org_departments';
    protected $fillable = ['tenant_id', 'plant_id', 'department_name'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'department_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(AssetItem::class, 'department_id');
    }

    public function workOrders(): HasMany
    {
        return $this->hasMany(WorkOrder::class, 'department_id');
    }
}