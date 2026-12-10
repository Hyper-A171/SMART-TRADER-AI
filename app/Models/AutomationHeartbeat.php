<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'runner_key',
    'status',
    'last_started_at',
    'last_finished_at',
    'next_due_at',
    'last_duration_ms',
    'last_summary_json',
    'last_error',
    'global_emergency_stop',
    'emergency_reason',
    'emergency_activated_at',
    'emergency_activated_by',
])]
class AutomationHeartbeat extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_started_at' => 'datetime',
            'last_finished_at' => 'datetime',
            'next_due_at' => 'datetime',
            'last_duration_ms' => 'integer',
            'last_summary_json' => 'array',
            'global_emergency_stop' => 'boolean',
            'emergency_activated_at' => 'datetime',
        ];
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'emergency_activated_by');
    }
}
