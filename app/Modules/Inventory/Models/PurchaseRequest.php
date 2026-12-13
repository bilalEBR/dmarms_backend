<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Auth\Models\User;
use App\Foundation\Tenancy\TenantScoped;

class PurchaseRequest extends Model
{
    use TenantScoped;

    protected $table = 'inv_purchase_requests';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'spare_part_id',
        'requested_by_user_id',
        'requested_quantity',
        'status',
        'bank_permit_date',
        'expected_arrival_date',
    ];

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class, 'plant_id');
    }

    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }
}