<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Caderno pessoal do aluno. Guarda só referências às questões do banco central. */
class QuestionNotebook extends Model
{
    protected $fillable = ['user_id', 'name'];

    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'question_notebook_items')->withTimestamps();
    }
}
