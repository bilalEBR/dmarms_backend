<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Foundation\Tenancy\TenantScoped;

class SparePart extends Model
{
    use TenantScoped, SoftDeletes;

    protected $table = 'inv_spare_parts';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'part_name',
        'spare_part_category_id',
        'stock_quantity',
        'minimum_stock_level',
        'unit_cost',
        'is_imported',
        'lead_time_months',
    ];

    protected $casts = [
        'is_imported' => 'boolean',
        'unit_cost' => 'decimal:2',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class, 'plant_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(SparePartCategory::class, 'spare_part_category_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(StockTransaction::class, 'spare_part_id');
    }

    public function purchaseRequests(): HasMany
    {
        return $this->hasMany(PurchaseRequest::class, 'spare_part_id');
    }
}