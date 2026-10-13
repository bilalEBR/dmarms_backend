<?php

namespace App\Modules\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Foundation\Tenancy\TenantScoped;

class Department extends Model
{
    use TenantScoped;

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
}