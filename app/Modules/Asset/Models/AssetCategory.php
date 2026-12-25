<?php

namespace App\Modules\Asset\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Foundation\Tenancy\TenantScoped;
use App\Modules\Organization\Models\Tenant;

class AssetCategory extends Model
{
    use TenantScoped, SoftDeletes;

    protected $table = 'asset_categories';

    protected $fillable = [
        'tenant_id',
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

    public function assets(): HasMany
    {
        return $this->hasMany(AssetItem::class, 'asset_category_id');
    }
}