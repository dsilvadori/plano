<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuestionAttempt;
use App\Models\QuestionBank;
use App\Models\User;
use App\Support\QuestionTaxonomy;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Monta a lista de cadernos de questões do aluno com os dados usados nos filtros
 * (matéria, assunto, banca, concurso, tipo de questão, situação) e o desempenho do aluno.
 */
class QuestionBankCatalog
{
    public const TYPES = [
        'multipla-escolha' => 'Múltipla escolha',
        'certo-errado' => 'Certo ou errado',
    ];

    protected const TYPE_BY_QUESTION_TYPE = [
        'multiple_choice' => 'multipla-escolha',
        'true_false' => 'certo-errado',
    ];

    public const STATUSES = [
        'nao-iniciados' => 'Não iniciados',
        'em-andamento' => 'Em andamento',
        'concluidos' => 'Concluídos',
        'com-erros' => 'Com erros para revisar',
    ];

    public const SORTS = [
        'titulo' => 'Título (A–Z)',
        'recentes' => 'Mais recentes',
        'mais-questoes' => 'Mais questões',
        'menor-aproveitamento' => 'Menor aproveitamento',
    ];

    /**
     * @param  EloquentCollection<int, QuestionBank>  $banks  cadernos publicados
     * @return Collection<int, array<string, mixed>>
     */
    public function entries(User $user, EloquentCollection $banks): Collection
    {
        if ($banks->isEmpty()) {
            return collect();
        }

        $questions = Question::query()
            ->whereIn('question_bank_id', $banks->modelKeys())
            ->where('status', 'published')
            ->where('is_annulled', false)
            ->where('is_outdated', false)
            ->get(['id', 'question_bank_id', 'subject', 'topic', 'subtopic', 'type']);

        $latestAttempts = QuestionAttempt::query()
            ->where('user_id', $user->id)
            ->whereIn('question_id', $questions->modelKeys())
            ->orderBy('answered_at')
            ->orderBy('id')
            ->get(['question_id', 'is_correct'])
            ->keyBy('question_id');

        $questionsByBank = $questions->groupBy('question_bank_id');

        return $banks->map(function (QuestionBank $bank) use ($questionsByBank, $latestAttempts): array {
            /** @var Collection<int, Question> $bankQuestions */
            $bankQuestions = $questionsByBank->get($bank->id, collect());
            $subjects = $this->rankedValues($bankQuestions->map(fn (Question $q) => QuestionTaxonomy::subject($q->subject)));
            $topics = $this->rankedValues($bankQuestions->map(fn (Question $q) => QuestionTaxonomy::topic($q->topic)));

            $answered = 0;
            $correct = 0;

            foreach ($bankQuestions as $question) {
                $attempt = $latestAttempts->get($question->id);

                if ($attempt) {
                    $answered++;
                    $correct += $attempt->is_correct ? 1 : 0;
                }
            }

            $total = $bankQuestions->count();
            $wrong = $answered - $correct;
            $types = $bankQuestions
                ->map(fn (Question $q) => self::TYPE_BY_QUESTION_TYPE[$q->type] ?? null)
                ->filter()
                ->unique()
                ->values();

            return [
                'bank' => $bank,
                'subjects' => $subjects,
                'topics' => $topics,
                'subject_keys' => $subjects->map(fn (string $s) => QuestionTaxonomy::key($s))->all(),
                'topic_keys' => $topics->map(fn (string $t) => QuestionTaxonomy::key($t))->all(),
                'types' => $types->all(),
                'board' => $this->boardLabel($bank->exam_board),
                'search_text' => QuestionTaxonomy::key(implode(' ', array_filter([
                    $bank->title,
                    // Com a banca oculta, buscar pelo nome dela não deve revelar os cadernos.
                    config('questions.show_exam_board') ? $bank->exam_board : null,
                    $bank->exam_name,
                    $bankQuestions->pluck('subject')->unique()->implode(' '),
                    $bankQuestions->pluck('topic')->unique()->implode(' '),
                    $bankQuestions->pluck('subtopic')->unique()->implode(' '),
                ]))),
                'total' => $total,
                'answered' => $answered,
                'correct' => $correct,
                'wrong' => $wrong,
                'progress' => $total > 0 ? (int) round(($answered / $total) * 100) : 0,
                'accuracy' => $answered > 0 ? (int) round(($correct / $answered) * 100) : null,
                'status' => match (true) {
                    $answered === 0 => 'nao-iniciados',
                    $answered < $total => 'em-andamento',
                    default => 'concluidos',
                },
            ];
        })->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $entries
     * @param  array<string, string|null>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function filter(Collection $entries, array $filters): Collection
    {
        $terms = collect(explode(' ', QuestionTaxonomy::key($filters['q'] ?? '')))
            ->filter(fn (string $term) => mb_strlen($term) >= 2);
        $subject = QuestionTaxonomy::key($filters['materia'] ?? '');
        $topic = QuestionTaxonomy::key($filters['assunto'] ?? '');
        $type = $filters['tipo'] ?? '';
        $board = QuestionTaxonomy::key($filters['banca'] ?? '');
        $exam = QuestionTaxonomy::key($filters['concurso'] ?? '');
        $status = $filters['situacao'] ?? '';

        return $entries->filter(function (array $entry) use ($terms, $subject, $topic, $type, $board, $exam, $status): bool {
            if ($terms->isNotEmpty() && $terms->contains(fn (string $term) => ! str_contains($entry['search_text'], $term))) {
                return false;
            }

            if ($subject !== '' && ! in_array($subject, $entry['subject_keys'], true)) {
                return false;
            }

            if ($topic !== '' && ! in_array($topic, $entry['topic_keys'], true)) {
                return false;
            }

            if ($type !== '' && ! in_array($type, $entry['types'], true)) {
                return false;
            }

            if ($board !== '' && QuestionTaxonomy::key($entry['bank']->exam_board) !== $board) {
                return false;
            }

            if ($exam !== '' && QuestionTaxonomy::key($entry['bank']->exam_name) !== $exam) {
                return false;
            }

            return match ($status) {
                'nao-iniciados', 'em-andamento', 'concluidos' => $entry['status'] === $status,
                'com-erros' => $entry['wrong'] > 0,
                default => true,
            };
        })->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return Collection<int, array<string, mixed>>
     */
    public function sort(Collection $entries, ?string $sort): Collection
    {
        $byTitle = fn (array $entry) => QuestionTaxonomy::key($entry['bank']->title);

        return match ($sort) {
            'recentes' => $entries->sortByDesc(fn (array $entry) => $entry['bank']->created_at?->timestamp ?? 0),
            'mais-questoes' => $entries->sortBy([
                fn (array $a, array $b) => $b['total'] <=> $a['total'],
                fn (array $a, array $b) => $byTitle($a) <=> $byTitle($b),
            ]),
            // Cadernos sem resposta vão para o fim.
            'menor-aproveitamento' => $entries->sortBy([
                fn (array $a, array $b) => ($a['accuracy'] ?? 101) <=> ($b['accuracy'] ?? 101),
                fn (array $a, array $b) => $byTitle($a) <=> $byTitle($b),
            ]),
            // Ordem natural: "2 - ..." antes de "10 - ...".
            default => $entries->sort(fn (array $a, array $b) => strnatcmp($byTitle($a), $byTitle($b))),
        };
    }

    /**
     * Agrupa os cadernos (já filtrados e ordenados) por matéria e, dentro dela, por assunto.
     * Cada grupo traz os totais do aluno para o resumo da matéria.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return Collection<int, array<string, mixed>>
     */
    public function group(Collection $entries): Collection
    {
        $groupKey = fn (?string $value, string $fallback): string => QuestionTaxonomy::key($value ?? '') ?: '~'.$fallback;

        return $entries
            ->groupBy(fn (array $entry) => $groupKey($entry['subjects']->first(), 'outras materias'))
            ->map(function (Collection $subjectEntries): array {
                $answered = $subjectEntries->sum('answered');
                $total = $subjectEntries->sum('total');

                return [
                    'subject' => $subjectEntries->first()['subjects']->first() ?? 'Outras matérias',
                    'banks' => $subjectEntries->count(),
                    'total' => $total,
                    'answered' => $answered,
                    'wrong' => $subjectEntries->sum('wrong'),
                    'progress' => $total > 0 ? (int) round(($answered / $total) * 100) : 0,
                    'accuracy' => $answered > 0 ? (int) round(($subjectEntries->sum('correct') / $answered) * 100) : null,
                    'topics' => $subjectEntries
                        ->groupBy(fn (array $entry) => QuestionTaxonomy::key($entry['topics']->first() ?? '') ?: '~outros assuntos')
                        ->map(fn (Collection $topicEntries, string $key) => [
                            'key' => $key,
                            'topic' => $topicEntries->first()['topics']->first() ?? 'Outros assuntos',
                            'entries' => $topicEntries->values(),
                        ])
                        ->sortKeys(SORT_NATURAL)
                        ->values(),
                ];
            })
            ->sortKeys(SORT_NATURAL)
            ->values();
    }

    /**
     * Opções dos filtros, calculadas sobre todos os cadernos acessíveis.
     * Os assuntos respeitam a matéria escolhida para a lista não ficar enorme.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return array<string, Collection<int, array{value: string, label: string, count: int}>>
     */
    public function facets(Collection $entries, ?string $selectedSubject): array
    {
        $subjectKey = QuestionTaxonomy::key($selectedSubject);
        $topicSource = $subjectKey === ''
            ? $entries
            : $entries->filter(fn (array $entry) => in_array($subjectKey, $entry['subject_keys'], true));

        return [
            'subjects' => $this->facetFromLists($entries->pluck('subjects')),
            'topics' => $this->facetFromLists($topicSource->pluck('topics')),
            'boards' => $this->facetFromLists($entries->map(fn (array $entry) => collect([$entry['board']]))),
            'exams' => $this->facetFromLists($entries->map(fn (array $entry) => collect([$entry['bank']->exam_name]))),
            'types' => collect(self::TYPES)
                ->map(fn (string $label, string $value) => [
                    'value' => $value,
                    'label' => $label,
                    'count' => $entries->filter(fn (array $entry) => in_array($value, $entry['types'], true))->count(),
                ])
                ->filter(fn (array $option) => $option['count'] > 0)
                ->values(),
        ];
    }

    /** Banca em maiúsculas ("vunesp" e "VUNESP" viram a mesma opção). */
    protected function boardLabel(?string $board): ?string
    {
        $board = Str::of((string) $board)->squish()->upper()->value();

        return $board !== '' ? $board : null;
    }

    /**
     * Valores distintos (pela chave normalizada), do mais frequente para o menos.
     *
     * @param  Collection<int, string|null>  $values
     * @return Collection<int, string>
     */
    protected function rankedValues(Collection $values): Collection
    {
        return $values->filter()
            ->groupBy(fn (string $value) => QuestionTaxonomy::key($value))
            ->sortByDesc(fn (Collection $group) => $group->count())
            ->map(fn (Collection $group) => $group->first())
            ->values();
    }

    /**
     * @param  Collection<int, Collection<int, string|null>>  $lists
     * @return Collection<int, array{value: string, label: string, count: int}>
     */
    protected function facetFromLists(Collection $lists): Collection
    {
        return $lists->flatten()
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->groupBy(fn (string $value) => QuestionTaxonomy::key($value))
            ->map(fn (Collection $group) => [
                'value' => $group->first(),
                'label' => $group->first(),
                'count' => $group->count(),
            ])
            ->sortBy(fn (array $option) => QuestionTaxonomy::key($option['label']))
            ->values();
    }
}
