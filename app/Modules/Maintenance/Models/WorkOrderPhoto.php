<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class WorkOrderPhoto extends Model
{
    protected $table = 'maint_work_order_photos';

    protected $fillable = [
        'work_order_id',
        'photo_path',
        'caption',
    ];

    protected $appends = ['photo_url'];

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class, 'work_order_id');
    }

    public function getPhotoUrlAttribute(): ?string
    {
        if (! $this->photo_path) {
            return null;
        }

        return Storage::disk(config('uploads.disk', 'public'))->url($this->photo_path);
    }
}
