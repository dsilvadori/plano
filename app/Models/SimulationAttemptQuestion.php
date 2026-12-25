<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SimulationAttemptQuestion extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'simulation_attempt_id', 'question_id', 'question_version_id', 'position', 'answer_label',
        'is_correct', 'is_marked', 'seconds', 'answered_at',
    ];

    protected $casts = [
        'is_correct' => 'boolean',
        'is_marked' => 'boolean',
        'answered_at' => 'datetime',
    ];

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class)->withTrashed();
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(QuestionVersion::class, 'question_version_id');
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(SimulationAttempt::class, 'simulation_attempt_id');
    }
}
