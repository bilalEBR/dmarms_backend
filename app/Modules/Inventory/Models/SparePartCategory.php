<?php

namespace App\Modules\Inventory\Models;

use App\Foundation\Tenancy\TenantScoped;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SparePartCategory extends Model
{
    use TenantScoped, SoftDeletes;

    protected $table = 'inv_spare_part_categories';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'name',
        'description',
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

    public function parts(): HasMany
    {
        return $this->hasMany(SparePart::class, 'spare_part_category_id');
    }
}
