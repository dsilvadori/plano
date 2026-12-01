<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseModuleTrack;
use App\Models\Lesson;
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
 * (matéria, assunto, curso, banca, concurso, situação) e o desempenho do aluno.
 */
class QuestionBankCatalog
{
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

    /** @var array<int, EloquentCollection<int, Course>> */
    protected array $accessibleCourses = [];

    /**
     * @param  EloquentCollection<int, QuestionBank>  $banks  cadernos já filtrados por acesso
     * @return Collection<int, array<string, mixed>>
     */
    public function entries(User $user, EloquentCollection $banks): Collection
    {
        if ($banks->isEmpty()) {
            return collect();
        }

        $banks->load([
            'modules.courses',
            'tracks.courses',
            'tracks.module',
            'lessons.modules.courses',
            'lessons.tracks.courses',
        ]);

        $questions = Question::query()
            ->whereIn('question_bank_id', $banks->modelKeys())
            ->where('status', 'published')
            ->get(['id', 'question_bank_id', 'subject', 'topic', 'subtopic']);

        $latestAttempts = QuestionAttempt::query()
            ->where('user_id', $user->id)
            ->whereIn('question_id', $questions->modelKeys())
            ->orderBy('answered_at')
            ->orderBy('id')
            ->get(['question_id', 'is_correct'])
            ->keyBy('question_id');

        $questionsByBank = $questions->groupBy('question_bank_id');
        $courses = $this->accessibleCourses($user)->keyBy('id');

        return $banks->map(function (QuestionBank $bank) use ($questionsByBank, $latestAttempts, $courses): array {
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
            $courseIds = $this->courseIdsForBank($bank)->filter(fn (int $id) => $courses->has($id))->values();

            return [
                'bank' => $bank,
                'subjects' => $subjects,
                'topics' => $topics,
                'subject_keys' => $subjects->map(fn (string $s) => QuestionTaxonomy::key($s))->all(),
                'topic_keys' => $topics->map(fn (string $t) => QuestionTaxonomy::key($t))->all(),
                'course_ids' => $courseIds->all(),
                'course_names' => $courseIds->map(fn (int $id) => $courses->get($id)->name)->all(),
                'context' => $bank->modules->pluck('name')
                    ->merge($bank->tracks->pluck('name'))
                    ->merge($bank->lessons->pluck('title'))
                    ->filter()
                    ->unique()
                    ->values(),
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
        $course = (int) ($filters['curso'] ?? 0);
        $board = QuestionTaxonomy::key($filters['banca'] ?? '');
        $exam = QuestionTaxonomy::key($filters['concurso'] ?? '');
        $status = $filters['situacao'] ?? '';

        return $entries->filter(function (array $entry) use ($terms, $subject, $topic, $course, $board, $exam, $status): bool {
            if ($terms->isNotEmpty() && $terms->contains(fn (string $term) => ! str_contains($entry['search_text'], $term))) {
                return false;
            }

            if ($subject !== '' && ! in_array($subject, $entry['subject_keys'], true)) {
                return false;
            }

            if ($topic !== '' && ! in_array($topic, $entry['topic_keys'], true)) {
                return false;
            }

            if ($course > 0 && ! in_array($course, $entry['course_ids'], true)) {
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
            default => $entries->sortBy($byTitle),
        };
    }

    /**
     * Opções dos filtros, calculadas sobre todos os cadernos acessíveis.
     * Os assuntos respeitam a matéria escolhida para a lista não ficar enorme.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return array<string, Collection<int, array{value: string, label: string, count: int}>>
     */
    public function facets(Collection $entries, ?string $selectedSubject, User $user): array
    {
        $subjectKey = QuestionTaxonomy::key($selectedSubject);
        $topicSource = $subjectKey === ''
            ? $entries
            : $entries->filter(fn (array $entry) => in_array($subjectKey, $entry['subject_keys'], true));

        $courses = $this->accessibleCourses($user)->keyBy('id');

        return [
            'subjects' => $this->facetFromLists($entries->pluck('subjects')),
            'topics' => $this->facetFromLists($topicSource->pluck('topics')),
            'boards' => $this->facetFromLists($entries->map(fn (array $entry) => collect([Str::upper((string) $entry['bank']->exam_board)]))),
            'exams' => $this->facetFromLists($entries->map(fn (array $entry) => collect([$entry['bank']->exam_name]))),
            'courses' => $entries->flatMap(fn (array $entry) => $entry['course_ids'])
                ->countBy()
                ->map(fn (int $count, int $id) => [
                    'value' => (string) $id,
                    'label' => $courses->get($id)?->name ?? '',
                    'count' => $count,
                ])
                ->filter(fn (array $option) => $option['label'] !== '')
                ->sortBy(fn (array $option) => QuestionTaxonomy::key($option['label']))
                ->values(),
        ];
    }

    /**
     * @return EloquentCollection<int, Course>
     */
    protected function accessibleCourses(User $user): EloquentCollection
    {
        return $this->accessibleCourses[$user->id] ??= $user->availableCoursesQuery()
            ->where('status', 'published')
            ->get(['courses.id', 'courses.name']);
    }

    /**
     * @return Collection<int, int>
     */
    protected function courseIdsForBank(QuestionBank $bank): Collection
    {
        $fromModules = $bank->modules->flatMap(fn (CourseModule $module) => $module->courses->pluck('id')->push($module->course_id));
        $fromTracks = $bank->tracks->flatMap(fn (CourseModuleTrack $track) => $track->courses->pluck('id')->push($track->module?->course_id));
        $fromLessons = $bank->lessons->flatMap(fn (Lesson $lesson) => collect([$lesson->course_id])
            ->merge($lesson->modules->flatMap(fn (CourseModule $module) => $module->courses->pluck('id')))
            ->merge($lesson->tracks->flatMap(fn (CourseModuleTrack $track) => $track->courses->pluck('id'))));

        return $fromModules->merge($fromTracks)->merge($fromLessons)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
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
