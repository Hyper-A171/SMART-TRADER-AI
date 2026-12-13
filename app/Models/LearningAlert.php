<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'owner_scope_id',
    'strategy_id',
    'error_report_id',
    'experiment_id',
    'investigation_id',
    'alert_type',
    'dedup_key',
    'severity',
    'title',
    'message',
    'context_json',
    'is_read',
    'read_at',
])]
class LearningAlert extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            $model->owner_scope_id = (int) ($model->user_id ?? 0);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'owner_scope_id' => 'integer',
            'context_json' => 'array',
            'is_read' => 'boolean',
            'read_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }

    public function errorReport(): BelongsTo
    {
        return $this->belongsTo(TradeErrorReport::class, 'error_report_id');
    }

    public function experiment(): BelongsTo
    {
        return $this->belongsTo(LearningExperiment::class, 'experiment_id');
    }

    public function investigation(): BelongsTo
    {
        return $this->belongsTo(TradeInvestigation::class, 'investigation_id');
    }
}
