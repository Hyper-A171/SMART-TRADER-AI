<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'portfolio_id',
    'strategy_id',
    'baseline_model_version_id',
    'candidate_model_version_id',
    'hypothesis_id',
    'title',
    'experiment_type',
    'status',
    'hypothesis',
    'proposed_changes_json',
    'optimization_evidence_json',
    'validation_results_json',
    'walk_forward_json',
    'statistical_confidence_json',
    'passed_unseen_validation',
    'requires_manual_approval',
    'validated_at',
    'rollback_locked_until',
    'statistical_audit_status',
    'statistical_audit_notes',
])]
class LearningExperiment extends Model
{
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'proposed_changes_json' => 'array',
            'optimization_evidence_json' => 'array',
            'validation_results_json' => 'array',
            'walk_forward_json' => 'array',
            'statistical_confidence_json' => 'array',
            'passed_unseen_validation' => 'boolean',
            'requires_manual_approval' => 'boolean',
            'validated_at' => 'datetime',
            'rollback_locked_until' => 'datetime',
            'statistical_audit_notes' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(PaperPortfolio::class, 'portfolio_id');
    }

    public function strategy(): BelongsTo
    {
        return $this->belongsTo(TradingStrategy::class, 'strategy_id');
    }

    public function baselineModelVersion(): BelongsTo
    {
        return $this->belongsTo(ModelVersion::class, 'baseline_model_version_id');
    }

    public function candidateModelVersion(): BelongsTo
    {
        return $this->belongsTo(ModelVersion::class, 'candidate_model_version_id');
    }

    public function learningHypothesis(): BelongsTo
    {
        return $this->belongsTo(LearningHypothesis::class, 'hypothesis_id');
    }
}
