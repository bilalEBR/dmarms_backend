<?php

namespace App\Modules\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class City extends Model
{
    protected $table = 'org_cities';
    protected $fillable = ['name', 'region', 'country'];

    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class);
    }

    public function plants(): HasMany
    {
        return $this->hasMany(Plant::class);
    }
}