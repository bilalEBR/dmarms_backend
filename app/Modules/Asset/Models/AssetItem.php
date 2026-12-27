<?php

namespace App\Modules\Asset\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Organization\Models\Department;
use App\Foundation\Tenancy\TenantScoped;
use App\Foundation\Uploads\HasPublicImage;

class AssetItem extends Model
{
    use TenantScoped, HasPublicImage, SoftDeletes;

    protected $table = 'asset_items';

    protected $appends = ['image_url', 'qr_url'];

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'department_id',
        'asset_category_id',
        'name',
        'manufacturer',
        'model_number',
        'serial_number',
        'qr_code_uid',
        'status',
        'criticality_level',
        'installation_date',
        'purchase_cost',
        'image_path',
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

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'asset_category_id');
    }

    public function subsystems(): HasMany
    {
        return $this->hasMany(Subsystem::class, 'asset_item_id');
    }

    /**
     * The QR payload is always a frontend URL, never a raw UID. That keeps
     * printed labels useful after login and lets a future mobile client
     * register the same URL as an App Link / Universal Link.
     */
    public function getQrUrlAttribute(): ?string
    {
        if (! $this->qr_code_uid) {
            return null;
        }

        return rtrim((string) config('app.frontend_url'), '/')
            . '/assets/scan/'
            . rawurlencode($this->qr_code_uid);
    }
}