<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class RepairLogStepPhoto extends Model
{
    protected $table = 'maint_repair_log_step_photos';

    protected $fillable = [
        'step_id',
        'photo_path',
        'caption',
    ];

    protected $appends = ['photo_url'];

    public function step(): BelongsTo
    {
        return $this->belongsTo(RepairLogStep::class, 'step_id');
    }

    public function getPhotoUrlAttribute(): ?string
    {
        if (! $this->photo_path) {
            return null;
        }

        return Storage::disk(config('uploads.disk', 'public'))->url($this->photo_path);
    }
}
