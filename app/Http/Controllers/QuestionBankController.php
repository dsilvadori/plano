<?php

namespace App\Http\Controllers;

use App\Models\CourseModule;
use App\Models\CourseModuleTrack;
use App\Models\Lesson;
use App\Models\Question;
use App\Models\QuestionAttempt;
use App\Models\QuestionBank;
use App\Models\StudyPlan;
use App\Services\QuestionBankCatalog;
use App\Services\TrialUsageLimiter;
use App\Support\QuestionTaxonomy;
use App\Support\QuestionTextRenderer;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class QuestionBankController extends Controller
{
    public const SHOW_FILTERS = [
        'todas' => 'Todas',
        'nao-respondidas' => 'Não respondidas',
        'erradas' => 'Erradas',
        'acertadas' => 'Acertadas',
    ];

    public function index(Request $request, QuestionBankCatalog $catalog): View
    {
        $user = $request->user();

        abort_unless($user->canAccessStudentArea(), 403);

        $showExamBoard = (bool) config('questions.show_exam_board');

        $filters = [
            'q' => Str::of((string) $request->query('q', ''))->squish()->substr(0, 100)->value(),
            'materia' => $this->stringFilter($request, 'materia'),
            'assunto' => $this->stringFilter($request, 'assunto'),
            'curso' => $this->stringFilter($request, 'curso'),
            // Banca oculta (config questions.show_exam_board): ignora o filtro vindo da URL.
            'banca' => $showExamBoard ? $this->stringFilter($request, 'banca') : '',
            'concurso' => $this->stringFilter($request, 'concurso'),
            'situacao' => array_key_exists((string) $request->query('situacao'), QuestionBankCatalog::STATUSES)
                ? (string) $request->query('situacao')
                : '',
            'ordem' => array_key_exists((string) $request->query('ordem'), QuestionBankCatalog::SORTS)
                ? (string) $request->query('ordem')
                : 'titulo',
        ];

        $banks = QuestionBank::query()
            ->with(['modules', 'tracks', 'lessons'])
            ->where('status', 'published')
            ->whereHas('questions', fn ($query) => $query->where('status', 'published'))
            ->where(function (Builder $query) use ($user): void {
                if ($user->isAdmin()) {
                    return;
                }

                $this->scopeAccessibleBanks($query, $user);
            })
            ->get();

        $entries = $catalog->entries($user, $banks);
        $filtered = $catalog->sort($catalog->filter($entries, $filters), $filters['ordem'])->values();

        $perPage = 24;
        $page = max(1, $request->integer('page', 1));
        $paginator = new LengthAwarePaginator(
            $filtered->forPage($page, $perPage)->values(),
            $filtered->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => array_filter($request->query(), fn ($value, $key) => $key !== 'page' && filled($value), ARRAY_FILTER_USE_BOTH)],
        );

        $activeFilters = collect($filters)
            ->except('ordem')
            ->filter(fn ($value) => filled($value));

        return view('dashboard.questions.index', [
            'showExamBoard' => $showExamBoard,
            'entries' => $paginator,
            'filters' => $filters,
            'activeFilters' => $activeFilters,
            'facets' => $catalog->facets($entries, $filters['materia'], $user),
            'statuses' => QuestionBankCatalog::STATUSES,
            'sorts' => QuestionBankCatalog::SORTS,
            'totals' => [
                'banks' => $entries->count(),
                'questions' => $entries->sum('total'),
                'answered' => $entries->sum('answered'),
                'correct' => $entries->sum('correct'),
                'wrong' => $entries->sum('wrong'),
            ],
        ]);
    }

    protected function stringFilter(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? Str::of($value)->squish()->substr(0, 255)->value() : '';
    }

    public function show(Request $request, QuestionBank $questionBank): View
    {
        $user = $request->user();

        abort_unless($user->canAccessStudentArea(), 403);
        abort_unless($questionBank->status === 'published', 404);
        abort_unless($this->userCanAccessBank($user, $questionBank), 403);

        $questionBank->load(['modules', 'tracks', 'lessons']);
        $query = $questionBank->questions()
            ->with(['options', 'attempts' => fn ($query) => $query
                ->where('user_id', $user->id)
                ->latest('answered_at')])
            ->where('status', 'published');

        $allQuestions = $query->get();
        $show = array_key_exists((string) $request->query('mostrar'), self::SHOW_FILTERS)
            ? (string) $request->query('mostrar')
            : 'todas';
        $topic = $this->stringFilter($request, 'assunto');
        $topicKey = QuestionTaxonomy::key($topic);

        $questions = $allQuestions->filter(function (Question $question) use ($show, $topicKey): bool {
            $attempt = $question->attempts->first();

            if ($topicKey !== '' && QuestionTaxonomy::key(QuestionTaxonomy::topic($question->topic)) !== $topicKey) {
                return false;
            }

            return match ($show) {
                'nao-respondidas' => ! $attempt,
                'erradas' => $attempt && ! $attempt->is_correct,
                'acertadas' => $attempt && $attempt->is_correct,
                default => true,
            };
        })->values();

        $answeredQuestions = $allQuestions->filter(fn (Question $question) => $question->attempts->isNotEmpty());
        $correctCount = $answeredQuestions->filter(fn (Question $question) => $question->attempts->first()->is_correct)->count();
        $stats = [
            'total' => $allQuestions->count(),
            'answered' => $answeredQuestions->count(),
            'correct' => $correctCount,
            'wrong' => $answeredQuestions->count() - $correctCount,
            'unanswered' => $allQuestions->count() - $answeredQuestions->count(),
        ];

        $topics = $allQuestions
            ->map(fn (Question $question) => QuestionTaxonomy::topic($question->topic))
            ->filter()
            ->groupBy(fn (string $value) => QuestionTaxonomy::key($value))
            ->map(fn ($group) => ['label' => $group->first(), 'count' => $group->count()])
            ->sortBy(fn (array $option) => QuestionTaxonomy::key($option['label']))
            ->values();

        $returnPlan = null;

        if ($request->integer('plan_id')) {
            $returnPlan = StudyPlan::query()
                ->whereKey($request->integer('plan_id'))
                ->where('user_id', $user->id)
                ->first();
        }

        $trialLimiter = app(TrialUsageLimiter::class);
        $limitedTrial = $trialLimiter->questionTrial($user);

        return view('dashboard.questions.show', [
            'trialQuestionsLeft' => $limitedTrial ? $trialLimiter->questionsLeftToday($limitedTrial) : null,
            'bank' => $questionBank,
            'questions' => $questions,
            'returnPlan' => $returnPlan,
            'show' => $show,
            'showFilters' => self::SHOW_FILTERS,
            'topic' => $topic,
            'topics' => $topics,
            'stats' => $stats,
        ]);
    }

    public function answer(Request $request, Question $question, TrialUsageLimiter $trialLimiter): RedirectResponse|JsonResponse
    {
        $user = $request->user();

        abort_unless($user->canAccessStudentArea(), 403);

        $question->load('bank');

        abort_unless($question->status === 'published', 404);
        abort_unless($question->bank && $this->userCanAccessBank($user, $question->bank), 403);

        $data = $request->validate([
            'question_option_id' => ['required', 'integer', 'exists:question_options,id'],
        ]);

        $option = $question->options()->whereKey($data['question_option_id'])->firstOrFail();

        // Teste grátis: limite diário de questões novas (refazer uma já respondida é livre).
        if (! $trialLimiter->allowQuestion($user, $question)) {
            $message = $trialLimiter->questionLimitMessage();

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'trial_limit' => true], 429);
            }

            return redirect()->back()->with('trial_error', $message);
        }

        QuestionAttempt::query()->create([
            'user_id' => $user->id,
            'question_id' => $question->id,
            'question_option_id' => $option->id,
            'answer_label' => $option->label,
            'is_correct' => $option->is_correct,
            'answered_at' => now(),
        ]);

        if ($request->expectsJson()) {
            $question->load('options');

            return response()->json([
                'question_id' => $question->id,
                'selected_option_id' => $option->id,
                'is_correct' => (bool) $option->is_correct,
                'answer_key' => $question->answer_key ? strtoupper($question->answer_key) : null,
                'commentary' => $question->commentary ?: 'Comentário em preparação.',
                'commentary_html' => (string) QuestionTextRenderer::renderCommentary($question->commentary ?: 'Comentário em preparação.'),
                'correct_option_ids' => $question->options
                    ->where('is_correct', true)
                    ->pluck('id')
                    ->values(),
            ]);
        }

        $returnUrl = (string) $request->input('return_url', url()->previous());
        $previousUrl = strtok(str_starts_with($returnUrl, url('/')) ? $returnUrl : url()->previous(), '#');

        return redirect()
            ->to($previousUrl)
            ->with('answered_question_id', $question->id);
    }

    protected function userCanAccessBank($user, QuestionBank $bank): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        $bank->loadMissing(['modules', 'tracks']);

        if ($bank->modules->isEmpty() && $bank->tracks->isEmpty() && $bank->lessons->isEmpty()) {
            return true;
        }

        $moduleIds = $this->accessibleModuleIds($user);
        $trackIds = $this->accessibleTrackIds($user);
        $lessonIds = $this->accessibleLessonIds($user);

        return $bank->modules->pluck('id')->intersect($moduleIds)->isNotEmpty()
            || $bank->tracks->pluck('id')->intersect($trackIds)->isNotEmpty()
            || $bank->lessons->pluck('id')->intersect($lessonIds)->isNotEmpty();
    }

    protected function scopeAccessibleBanks(Builder $query, $user): void
    {
        $moduleIds = $this->accessibleModuleIds($user);
        $trackIds = $this->accessibleTrackIds($user);
        $lessonIds = $this->accessibleLessonIds($user);

        $query->where(function (Builder $query) use ($moduleIds, $trackIds, $lessonIds): void {
            $query->whereDoesntHave('modules')
                ->whereDoesntHave('tracks')
                ->whereDoesntHave('lessons')
                ->orWhereHas('modules', fn (Builder $query) => $query->whereIn('course_modules.id', $moduleIds))
                ->orWhereHas('tracks', fn (Builder $query) => $query->whereIn('course_module_tracks.id', $trackIds))
                ->orWhereHas('lessons', fn (Builder $query) => $query->whereIn('lessons.id', $lessonIds));
        });
    }

    protected function accessibleModuleIds($user): array
    {
        $courseIds = $user->availableCoursesQuery()->pluck('courses.id');

        return CourseModule::query()
            ->whereIn('course_id', $courseIds)
            ->orWhereHas('courses', fn (Builder $query) => $query->whereIn('courses.id', $courseIds))
            ->pluck('id')
            ->all();
    }

    protected function accessibleTrackIds($user): array
    {
        $courseIds = $user->availableCoursesQuery()->pluck('courses.id');

        return CourseModuleTrack::query()
            ->whereHas('module', fn (Builder $query) => $query->whereIn('course_id', $courseIds))
            ->orWhereHas('courses', fn (Builder $query) => $query->whereIn('courses.id', $courseIds))
            ->pluck('id')
            ->all();
    }

    protected function accessibleLessonIds($user): array
    {
        $courseIds = $user->availableCoursesQuery()->pluck('courses.id');

        return Lesson::query()
            ->whereIn('course_id', $courseIds)
            ->orWhereHas('modules.courses', fn (Builder $query) => $query->whereIn('courses.id', $courseIds))
            ->orWhereHas('tracks.courses', fn (Builder $query) => $query->whereIn('courses.id', $courseIds))
            ->pluck('id')
            ->all();
    }
}
