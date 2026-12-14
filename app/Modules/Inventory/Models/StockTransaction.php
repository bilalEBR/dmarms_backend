<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Modules\Organization\Models\Tenant;
use App\Modules\Organization\Models\Plant;
use App\Modules\Auth\Models\User;
use App\Foundation\Tenancy\TenantScoped;

class StockTransaction extends Model
{
    use TenantScoped;

    protected $table = 'inv_stock_transactions';

    protected $fillable = [
        'tenant_id',
        'plant_id',
        'spare_part_id',
        'user_id',
        'transaction_type',
        'quantity',
        'reference_note',
    ];

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class, 'plant_id');
    }

    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}