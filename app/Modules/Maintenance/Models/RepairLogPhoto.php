<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class RepairLogPhoto extends Model
{
    protected $table = 'maint_repair_log_photos';

    protected $fillable = [
        'repair_log_id',
        'photo_path',
        'caption',
    ];

    protected $appends = ['photo_url'];

    public function repairLog(): BelongsTo
    {
        return $this->belongsTo(RepairLog::class, 'repair_log_id');
    }

    public function getPhotoUrlAttribute(): ?string
    {
        if (! $this->photo_path) {
            return null;
        }

        return Storage::disk(config('uploads.disk', 'public'))->url($this->photo_path);
    }
}
