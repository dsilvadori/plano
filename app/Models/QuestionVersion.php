<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Retrato imutável do conteúdo de uma questão, criado quando ela é respondida ou entra em uma prova. */
class QuestionVersion extends Model
{
    protected $fillable = ['question_id', 'hash', 'content'];

    protected $casts = ['content' => 'array'];

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class)->withTrashed();
    }

    /**
     * Versão atual de cada questão (criada se o conteúdo mudou desde a última).
     *
     * @param  EloquentCollection<int, Question>  $questions
     * @return array<int, int> id da questão => id da versão
     */
    public static function currentIds(EloquentCollection $questions): array
    {
        $questions->loadMissing(['options', 'bank']);

        $contents = $questions->mapWithKeys(fn (Question $question) => [$question->id => $question->versionContent()]);
        $hashes = $contents->map(fn (array $content) => sha1(json_encode($content)));
        $existing = self::query()
            ->whereIn('question_id', $questions->modelKeys())
            ->get(['id', 'question_id', 'hash'])
            ->keyBy(fn (self $version) => $version->question_id.'|'.$version->hash);

        return $hashes->map(fn (string $hash, int $questionId): int => (int) ($existing->get($questionId.'|'.$hash)
            ?? self::query()->createOrFirst(
                ['question_id' => $questionId, 'hash' => $hash],
                ['content' => $contents[$questionId]],
            ))->id)->all();
    }

    public function correctLabel(): ?string
    {
        return data_get($this->content, 'correct_label');
    }

    /** @return array<int, array{label: string, text: string, commentary: ?string}> */
    public function options(): array
    {
        return data_get($this->content, 'options', []);
    }
}
