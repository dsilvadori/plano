<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Models\QuestionAttempt;
use App\Models\QuestionBank;
use App\Models\QuestionVersion;
use App\Models\StudyPlan;
use App\Services\QuestionBankCatalog;
use App\Services\TrialUsageLimiter;
use App\Support\QuestionTaxonomy;
use App\Support\QuestionTextRenderer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            // Banca oculta (config questions.show_exam_board): ignora o filtro vindo da URL.
            'banca' => $showExamBoard ? $this->stringFilter($request, 'banca') : '',
            'concurso' => $this->stringFilter($request, 'concurso'),
            'tipo' => array_key_exists((string) $request->query('tipo'), QuestionBankCatalog::TYPES)
                ? (string) $request->query('tipo')
                : '',
            'situacao' => array_key_exists((string) $request->query('situacao'), QuestionBankCatalog::STATUSES)
                ? (string) $request->query('situacao')
                : '',
            'ordem' => array_key_exists((string) $request->query('ordem'), QuestionBankCatalog::SORTS)
                ? (string) $request->query('ordem')
                : 'titulo',
        ];

        // Todo caderno publicado fica disponível para qualquer aluno: quem escolhe o que
        // resolver é o próprio aluno, pelos filtros (matéria, assunto, banca, concurso...).
        $banks = QuestionBank::query()
            ->where('status', 'published')
            ->whereHas('questions', fn ($query) => $query->where('status', 'published'))
            ->get();

        $entries = $catalog->entries($user, $banks);
        $filtered = $catalog->sort($catalog->filter($entries, $filters), $filters['ordem'])->values();

        $activeFilters = collect($filters)
            ->except('ordem')
            ->filter(fn ($value) => filled($value));

        return view('dashboard.questions.index', [
            'showExamBoard' => $showExamBoard,
            'groups' => $catalog->group($filtered),
            'resultsCount' => $filtered->count(),
            'filters' => $filters,
            'activeFilters' => $activeFilters,
            'facets' => $catalog->facets($entries, $filters['materia']),
            'statuses' => QuestionBankCatalog::STATUSES,
            'types' => QuestionBankCatalog::TYPES,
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

        $questionBank->load(['modules', 'tracks', 'lessons']);
        $query = $questionBank->questions()
            ->with(['options', 'attempts' => fn ($query) => $query
                ->where('user_id', $user->id)
                ->latest('answered_at')])
            ->where('status', 'published')
            ->where('is_annulled', false)
            ->where('is_outdated', false);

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
        abort_unless($question->bank?->status === 'published', 404);

        $data = $request->validate([
            'question_option_id' => ['required', 'integer', 'exists:question_options,id'],
            'seconds' => ['nullable', 'integer', 'min:0'],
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
            // Questão anulada não conta como acerto nem como erro.
            'is_correct' => $question->is_annulled ? null : $option->is_correct,
            'answered_at' => now(),
            'question_version_id' => QuestionVersion::currentIds($question->newCollection([$question]))[$question->id],
            // Aba esquecida aberta não deve distorcer o tempo médio.
            'seconds' => isset($data['seconds']) ? min((int) $data['seconds'], 1800) : null,
        ]);

        if ($request->expectsJson()) {
            $question->load('options');

            return response()->json([
                'question_id' => $question->id,
                'selected_option_id' => $option->id,
                'is_correct' => (bool) $option->is_correct,
                'is_annulled' => $question->is_annulled,
                'teacher_commentary_html' => filled($question->teacher_commentary)
                    ? (string) QuestionTextRenderer::renderCommentary($question->teacher_commentary)
                    : null,
                'option_commentaries' => $question->options
                    ->filter(fn ($option) => filled($option->commentary))
                    ->mapWithKeys(fn ($option) => [$option->id => (string) QuestionTextRenderer::renderInline($option->commentary)]),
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
}
