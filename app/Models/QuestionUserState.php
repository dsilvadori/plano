<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** Situação da questão para um aluno: última resposta, favorita, marcada para revisão e anotação. */
class QuestionUserState extends Model
{
    protected $fillable = [
        'user_id', 'question_id', 'attempts_count', 'wrong_count', 'last_is_correct', 'last_answered_at',
        'is_favorite', 'is_marked', 'note',
    ];

    protected $casts = [
        'last_is_correct' => 'boolean',
        'last_answered_at' => 'datetime',
        'is_favorite' => 'boolean',
        'is_marked' => 'boolean',
    ];

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    public static function record(QuestionAttempt $attempt): void
    {
        if ($attempt->is_correct === null) {
            return;
        }

        $state = self::query()->createOrFirst(['user_id' => $attempt->user_id, 'question_id' => $attempt->question_id]);
        self::query()->whereKey($state->id)->update([
            'attempts_count' => DB::raw('attempts_count + 1'),
            'wrong_count' => DB::raw('wrong_count + '.($attempt->is_correct ? 0 : 1)),
            'last_is_correct' => $attempt->is_correct,
            'last_answered_at' => $attempt->answered_at ?? now(),
        ]);
    }
}
