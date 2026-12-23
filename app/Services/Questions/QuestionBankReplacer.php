<?php

namespace App\Services\Questions;

use App\Models\Question;
use App\Models\QuestionBank;
use App\Support\QuestionTaxonomy;
use App\Support\QuestionTextRenderer;
use Illuminate\Support\Str;

/**
 * Substitui o conteúdo de um caderno pelo de um arquivo importado sem perder o histórico:
 * a questão que continua no arquivo é atualizada; a que saiu é apagada só se ninguém a usou.
 */
class QuestionBankReplacer
{
    /**
     * @param  array<int, array{attributes: array<string, mixed>, options: array<int, array{label: string, text: string}>}>  $rows
     * @return int questões que saíram do caderno
     */
    public function replace(QuestionBank $bank, array $rows): int
    {
        $existing = $bank->questions()->get()->keyBy('id');
        $byStatement = $existing->groupBy(fn (Question $question) => $this->key($question->statement));
        $byNumber = $existing->whereNotNull('number')->keyBy('number');
        $matches = [];
        $used = [];

        foreach ($rows as $index => $row) {
            $key = $this->key($row['attributes']['statement']);
            $match = $byStatement->get($key)?->first(fn (Question $question) => ! isset($used[$question->id]));

            if ($match) {
                $matches[$index] = $match;
                $used[$match->id] = true;
            }
        }

        // Mesmo número com enunciado quase igual: é a mesma questão com o texto corrigido.
        foreach ($rows as $index => $row) {
            $candidate = $byNumber->get($row['attributes']['number'] ?? null);

            if (isset($matches[$index]) || ! $candidate || isset($used[$candidate->id])) {
                continue;
            }

            similar_text($this->key($candidate->statement), $this->key($row['attributes']['statement']), $similarity);

            if ($similarity >= 80) {
                $matches[$index] = $candidate;
                $used[$candidate->id] = true;
            }
        }

        $removed = $existing->reject(fn (Question $question) => isset($used[$question->id]));
        $removed->each(fn (Question $question) => $question->hasHistory() ? $question->delete() : $question->forceDelete());

        // Libera os números antes de redistribuí-los (são únicos por caderno).
        Question::query()->whereKey(array_keys($used))->update(['number' => null]);

        foreach ($rows as $index => $row) {
            $question = $matches[$index] ?? new Question(['question_bank_id' => $bank->id]);
            $attributes = $row['attributes'];

            if ($question->exists) {
                $question->refresh();
                $sameAnswer = $question->answer_key === ($attributes['answer_key'] ?? null);

                if (blank($attributes['commentary'] ?? null) && $sameAnswer) {
                    unset($attributes['commentary'], $attributes['commentary_provider']);
                }
            }

            $question->fill($attributes)->save();
            $question->replaceOptions($row['options']);
        }

        return $removed->count();
    }

    protected function key(?string $statement): string
    {
        return Str::limit(QuestionTaxonomy::key(QuestionTextRenderer::toPlainText($statement)), 1000, '');
    }
}
