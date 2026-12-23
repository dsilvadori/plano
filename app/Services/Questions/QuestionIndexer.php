<?php

namespace App\Services\Questions;

use App\Models\Question;
use App\Models\QuestionTerm;
use App\Support\QuestionTaxonomy;
use App\Support\QuestionTextRenderer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Mantém as colunas calculadas da questão (matéria, assunto, banca, busca...) que
 * permitem filtrar em SQL, com índice, por maior que seja o banco.
 */
class QuestionIndexer
{
    public const FACETS_CACHE_KEY = 'questions.facets';

    public const DIFFICULTIES = ['facil' => 'Fácil', 'media' => 'Média', 'dificil' => 'Difícil'];

    public const EDUCATION_LEVELS = [
        'fundamental' => 'Ensino fundamental',
        'medio' => 'Ensino médio',
        'tecnico' => 'Ensino técnico',
        'superior' => 'Ensino superior',
    ];

    /** @var array<string, int> */
    protected array $terms = [];

    /** Preenche as colunas calculadas sem salvar. */
    public function fill(Question $question): void
    {
        $bank = $question->bank;
        $reference = $this->parseReference($question->source_reference);
        $first = fn (?string ...$values): ?string => collect($values)->first(fn (?string $value) => filled($value));

        $question->difficulty = $this->normalize($question->difficulty, ['facil' => 'facil', 'baixa' => 'facil', 'medi' => 'media', 'dificil' => 'dificil', 'alta' => 'dificil']);
        $question->education_level = $this->normalize($question->education_level, ['fundamental' => 'fundamental', 'tecnico' => 'tecnico', 'medio' => 'medio', 'superior' => 'superior']);

        $board = $first($question->exam_board, $bank?->exam_board, $reference['board']);
        $exam = $first($question->exam_name, $bank?->exam_name);
        $subject = QuestionTaxonomy::subject($question->subject);
        $topic = QuestionTaxonomy::topic($question->topic);

        $question->subject_id = $this->termId('subject', $subject);
        $question->topic_id = $this->termId('topic', $topic, (int) $question->subject_id);
        $question->subtopic_id = $question->topic_id ? $this->termId('subtopic', $question->subtopic, (int) $question->topic_id) : null;
        $question->board_id = $this->termId('board', $board ? mb_strtoupper($board) : null);
        $question->exam_id = $this->termId('exam', $exam);
        $question->institution_id = $this->termId('institution', $first($question->institution, $reference['institution']));
        $question->position_id = $this->termId('position', $first($question->position, $reference['position']));
        $question->formation_id = $this->termId('formation', $question->formation_area);
        $question->practice_id = $this->termId('practice', $question->practice_area);
        $question->effective_year = $question->exam_year ?: ($bank?->exam_year ?: $reference['year']);

        $statement = QuestionTaxonomy::key(QuestionTextRenderer::toPlainText($question->support_text.' '.$question->statement));
        $question->content_hash = sha1($statement);
        $question->search_text = trim($statement.' '.QuestionTaxonomy::key(implode(' ', array_filter([
            $subject, $topic, $question->subtopic, $exam,
            $question->institution, $question->position,
        ]))));
    }

    public function reindexAll(?int $bankId = null): int
    {
        $count = 0;

        Question::withTrashed()
            ->when($bankId, fn ($query) => $query->where('question_bank_id', $bankId))
            ->with(['bank' => fn ($query) => $query->withTrashed()])
            ->chunkById(500, function ($questions) use (&$count): void {
                DB::transaction(function () use ($questions, &$count): void {
                    foreach ($questions as $question) {
                        $this->fill($question);

                        if ($question->isDirty()) {
                            $question->timestamps = false;
                            $question->saveQuietly();
                        }

                        $count++;
                    }
                });
            });

        self::forgetFacets();

        return $count;
    }

    /** Recalcula acertos/erros por aluno a partir do histórico, preservando favoritas, marcações e anotações. */
    public function rebuildUserStates(): void
    {
        DB::table('question_attempts')->select('user_id')->distinct()->orderBy('user_id')->pluck('user_id')
            ->each(function (int $userId): void {
                $rows = [];

                DB::table('question_attempts')
                    ->where('user_id', $userId)
                    ->whereNotNull('is_correct')
                    ->orderBy('answered_at')->orderBy('id')
                    ->select(['question_id', 'is_correct', 'answered_at'])
                    ->cursor()
                    ->each(function (object $attempt) use (&$rows, $userId): void {
                        $previous = $rows[$attempt->question_id] ?? ['attempts_count' => 0, 'wrong_count' => 0];
                        $rows[$attempt->question_id] = [
                            'user_id' => $userId,
                            'question_id' => $attempt->question_id,
                            'attempts_count' => $previous['attempts_count'] + 1,
                            'wrong_count' => $previous['wrong_count'] + ($attempt->is_correct ? 0 : 1),
                            'last_is_correct' => (bool) $attempt->is_correct,
                            'last_answered_at' => $attempt->answered_at,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    });

                foreach (array_chunk(array_values($rows), 500) as $chunk) {
                    DB::table('question_user_states')->upsert(
                        $chunk,
                        ['user_id', 'question_id'],
                        ['attempts_count', 'wrong_count', 'last_is_correct', 'last_answered_at', 'updated_at'],
                    );
                }
            });
    }

    public static function forgetFacets(): void
    {
        Cache::forget(self::FACETS_CACHE_KEY);
    }

    protected function termId(string $kind, ?string $name, int $parentId = 0): ?int
    {
        $name = Str::of((string) $name)->squish()->limit(250, '')->value();
        $key = Str::limit(QuestionTaxonomy::key($name), 190, '');

        if ($key === '') {
            return null;
        }

        return $this->terms["{$kind}|{$parentId}|{$key}"] ??= (int) QuestionTerm::query()->createOrFirst(
            ['kind' => $kind, 'parent_id' => $parentId, 'key' => $key],
            ['name' => $name],
        )->id;
    }

    /**
     * Lê a prova de origem dentro da referência, que costuma trazer também a página do PDF e o assunto:
     * "PDF p. 4; VUNESP - Cargo (Órgão)/Órgão/Área/2026 | Assunto" ou "QUADRIX | Órgão | Cargo | 2024 | p. 2".
     *
     * @return array{board: ?string, position: ?string, institution: ?string, year: ?int}
     */
    protected function parseReference(?string $reference): array
    {
        $reference = (string) $reference;

        if (preg_match('/^\s*(\p{Lu}{2,20})\s*\|\s*([^|]+?)\s*\|\s*(?:([^|]+?)\s*\|\s*((?:19|20)\d{2})|((?:19|20)\d{2})\s*\|\s*([^|]+?))\s*(?:\||$)/u', $reference, $match)) {
            return [
                'board' => $match[1],
                'institution' => $match[2],
                'position' => $match[3] !== '' ? $match[3] : $match[6],
                'year' => (int) ($match[4] !== '' ? $match[4] : $match[5]),
            ];
        }

        if (! preg_match('/(?:^|[;|,]|\.\s|\s[-–]\s)\s*((?!P[áa]gina|PDF|Quest)\p{Lu}[^;|,\/]{1,40}?)\s+-\s+([^;|\/]+?)(?:\s*\(((?:[^();|\/]|\([^()]*\))+)\))?(?:\/([^;|\/]+)(?:\/[^;\/]+)*?)?\/((?:19|20)\d{2})(?!\d)/u', $reference, $match)) {
            return ['board' => null, 'position' => null, 'institution' => null, 'year' => null];
        }

        // "Ag (Pref Itapevi)/Pref Itapevi/Área/2023", "Escrevente/TJ SP/2023" ou "Esc (TJ SP)/2007".
        $institution = trim($match[4] !== '' ? $match[4] : $match[3]);

        if ($institution === '') {
            return ['board' => null, 'position' => null, 'institution' => null, 'year' => null];
        }

        // "AuxP MPE SP/MPE SP": o órgão repetido não faz parte do cargo.
        $position = preg_replace('/\s*'.preg_quote($institution, '/').'\s*$/u', '', trim($match[2]));

        return ['board' => $match[1], 'position' => $position ?: null, 'institution' => $institution, 'year' => (int) $match[5]];
    }

    /** @param  array<string, string>  $map  trecho => valor */
    protected function normalize(?string $value, array $map): ?string
    {
        $key = QuestionTaxonomy::key($value);

        foreach ($map as $needle => $normalized) {
            if ($key !== '' && str_contains($key, $needle)) {
                return $normalized;
            }
        }

        return $key === '' ? null : Str::limit((string) $value, 20, '');
    }
}
