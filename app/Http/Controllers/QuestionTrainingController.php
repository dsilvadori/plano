<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesStudentArea;
use App\Models\Question;
use App\Models\QuestionNotebook;
use App\Models\QuestionReport;
use App\Models\QuestionSavedFilter;
use App\Models\QuestionUserState;
use App\Services\Questions\QuestionFilters;
use App\Services\Questions\QuestionSearch;
use App\Services\TrialUsageLimiter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class QuestionTrainingController extends Controller
{
    use AuthorizesStudentArea;

    public function __construct(protected QuestionSearch $search) {}

    public function index(Request $request): View
    {
        $user = $this->student($request);
        $filters = QuestionFilters::from($request->query());

        $questions = $this->search->query($user, $filters)
            ->with(['subjectTerm', 'topicTerm', 'boardTerm', 'institutionTerm', 'states' => fn ($query) => $query->where('user_id', $user->id)])
            ->orderBy('questions.id')
            ->paginate(10)
            ->appends($filters->toQuery());

        return view('dashboard.questions.training', [
            'filters' => $filters,
            'facets' => $this->search->facets(),
            'questions' => $questions,
            'savedFilters' => QuestionSavedFilter::query()->where('user_id', $user->id)->orderBy('name')->get(),
        ]);
    }

    public function count(Request $request): JsonResponse
    {
        $user = $this->student($request);

        return response()->json(['count' => $this->search->query($user, QuestionFilters::from($request->query()))->count()]);
    }

    public function solve(Request $request, Question $question, TrialUsageLimiter $trialLimiter): View
    {
        $user = $this->student($request);
        $this->ensureAvailable($question);

        $filters = QuestionFilters::from($request->query());
        $question->load(['options', 'bank.lessons:lessons.id,lessons.title', 'subjectTerm', 'topicTerm', 'boardTerm', 'institutionTerm', 'positionTerm', 'examTerm']);

        // Anterior/próxima pelo id: responder uma questão não desloca a fila, mesmo em "Não resolvidas".
        $list = fn () => $this->search->query($user, $filters);
        $trial = $trialLimiter->questionTrial($user);

        return view('dashboard.questions.solve', [
            'question' => $question,
            'filters' => $filters,
            'summary' => $this->search->summary($filters),
            'total' => $list()->count(),
            'position' => $list()->where('questions.id', '<', $question->id)->count() + 1,
            'previousId' => $list()->where('questions.id', '<', $question->id)->max('questions.id'),
            'nextId' => $list()->where('questions.id', '>', $question->id)->min('questions.id'),
            'state' => QuestionUserState::query()->firstOrNew(['user_id' => $user->id, 'question_id' => $question->id]),
            'attempts' => $question->attempts()->where('user_id', $user->id)->latest('answered_at')->latest('id')->limit(10)->get(),
            'notebooks' => QuestionNotebook::query()->where('user_id', $user->id)
                ->withExists(['questions as has_question' => fn ($query) => $query->whereKey($question->id)])
                ->orderBy('name')->get(),
            'trialQuestionsLeft' => $trial ? $trialLimiter->questionsLeftToday($trial) : null,
        ]);
    }

    /** Favorita, marcação para revisão e anotação pessoal. */
    public function state(Request $request, Question $question): JsonResponse
    {
        $user = $this->student($request);
        $this->ensureAvailable($question);

        $data = $request->validate([
            'is_favorite' => ['sometimes', 'boolean'],
            'is_marked' => ['sometimes', 'boolean'],
            'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        if (array_key_exists('note', $data)) {
            $data['note'] = filled($data['note']) ? trim($data['note']) : null;
        }

        $state = QuestionUserState::query()->createOrFirst(['user_id' => $user->id, 'question_id' => $question->id]);
        $state->update($data);

        return response()->json($state->refresh()->only(['is_favorite', 'is_marked', 'note']));
    }

    public function report(Request $request, Question $question): JsonResponse
    {
        $user = $this->student($request);
        $this->ensureAvailable($question);

        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(QuestionReport::REASONS))],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        QuestionReport::query()->updateOrCreate(
            ['user_id' => $user->id, 'question_id' => $question->id, 'reason' => $data['reason'], 'status' => 'open'],
            ['message' => $data['message'] ?? null],
        );

        return response()->json(['message' => 'Obrigado! Nossa equipe vai conferir a questão.']);
    }

    public function saveFilter(Request $request): RedirectResponse
    {
        $user = $this->student($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:80']]);
        $filters = QuestionFilters::from($request->except(['name', '_token']));

        if (QuestionSavedFilter::query()->where('user_id', $user->id)->where('name', '!=', $data['name'])->count() >= 50) {
            return back()->withErrors(['name' => 'Você já tem 50 filtros salvos. Exclua algum para salvar outro.']);
        }

        QuestionSavedFilter::query()->updateOrCreate(
            ['user_id' => $user->id, 'name' => $data['name']],
            ['filters' => $filters->toQuery()],
        );

        return redirect()->route('questions.index', $filters->toQuery())->with('status', 'Filtro salvo.');
    }

    public function deleteFilter(Request $request, QuestionSavedFilter $filter): RedirectResponse
    {
        abort_unless($filter->user_id === $this->student($request)->id, 404);
        $filter->delete();

        return back()->with('status', 'Filtro excluído.');
    }
}
