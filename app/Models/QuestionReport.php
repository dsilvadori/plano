<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuestionReport extends Model
{
    public const REASONS = [
        'gabarito' => 'Gabarito incorreto',
        'enunciado' => 'Erro no enunciado ou nas alternativas',
        'classificacao' => 'Matéria, assunto ou banca incorretos',
        'desatualizada' => 'Questão desatualizada ou anulada',
        'imagem' => 'Imagem ausente ou ilegível',
        'outro' => 'Outro',
    ];

    public const STATUSES = ['open' => 'Aberto', 'resolved' => 'Resolvido', 'dismissed' => 'Descartado'];

    protected $fillable = ['user_id', 'question_id', 'reason', 'message', 'status', 'admin_note', 'resolved_by', 'resolved_at'];

    protected $casts = ['resolved_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class)->withTrashed();
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
