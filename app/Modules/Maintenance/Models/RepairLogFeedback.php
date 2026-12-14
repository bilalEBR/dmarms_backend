<?php

namespace App\Modules\Maintenance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Modules\Auth\Models\User;

class RepairLogFeedback extends Model
{
    protected $table = 'maint_repair_log_feedback';

    protected $fillable = [
        'repair_log_id',
        'step_id',
        'author_id',
        'message',
        'is_system',
    ];

    protected $casts = [
        'is_system' => 'boolean',
    ];

    public function repairLog(): BelongsTo
    {
        return $this->belongsTo(RepairLog::class, 'repair_log_id');
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(RepairLogStep::class, 'step_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
