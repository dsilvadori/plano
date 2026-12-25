<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Item de classificação das questões: matéria, assunto, subassunto, banca, concurso, órgão, cargo ou área. */
class QuestionTerm extends Model
{
    protected $fillable = ['kind', 'parent_id', 'name', 'key'];

    /** @return array<int, string> */
    public static function options(string $kind, ?int $parentId = null): array
    {
        return self::query()
            ->where('kind', $kind)
            ->when($parentId !== null, fn ($query) => $query->where('parent_id', $parentId))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
