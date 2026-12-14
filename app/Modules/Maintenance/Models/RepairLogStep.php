<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RepairLogStep extends Model
{
    protected $table = 'maint_repair_log_steps';

    protected $fillable = [
        'repair_log_id',
        'step_number',
        'description',
    ];

    public function repairLog(): BelongsTo
    {
        return $this->belongsTo(RepairLog::class, 'repair_log_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(RepairLogStepPhoto::class, 'step_id');
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(RepairLogFeedback::class, 'step_id');
    }
}
