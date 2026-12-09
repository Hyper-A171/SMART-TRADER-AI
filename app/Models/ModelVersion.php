<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'strategy_id',
    'version',
    'model_type',
    'status',
    'is_validated',
    'is_promoted',
    'hyperparameters',
    'validation_metrics',
    'artifact_path',
    'validated_at',
    'promoted_at',
])]
class ModelVersion extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_validated' => 'boolean',
            'is_promoted' => 'boolean',
            'hyperparameters' => 'array',
            'validation_metrics' => 'array',
            'validated_at' => 'datetime',
            'promoted_at' => 'datetime',
        ];
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }
}
