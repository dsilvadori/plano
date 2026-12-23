<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesStudentArea;
use App\Models\Question;
use App\Models\QuestionNotebook;
use App\Models\Simulation;
use App\Models\User;
use App\Services\Questions\SimulationBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class QuestionNotebookController extends Controller
{
    use AuthorizesStudentArea;

    public function index(Request $request): View
    {
        $user = $this->student($request);

        return view('dashboard.questions.notebooks', [
            'notebooks' => QuestionNotebook::query()->where('user_id', $user->id)
                ->withCount('questions')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $notebook = self::createFor($this->student($request), $request->validate(['name' => ['required', 'string', 'max:100']])['name']);

        if ($request->expectsJson()) {
            return response()->json($notebook->only(['id', 'name']), 201);
        }

        return redirect()->route('notebooks.show', $notebook)->with('status', 'Caderno criado.');
    }

    public function show(Request $request, QuestionNotebook $notebook): View
    {
        $user = $this->authorizeNotebook($request, $notebook);

        return view('dashboard.questions.notebook', [
            'notebook' => $notebook,
            'questions' => $notebook->questions()->available()
                ->with(['subjectTerm', 'topicTerm', 'boardTerm', 'institutionTerm', 'states' => fn ($query) => $query->where('user_id', $user->id)])
                ->orderByDesc('question_notebook_items.id')
                ->paginate(20),
        ]);
    }

    public function update(Request $request, QuestionNotebook $notebook): RedirectResponse
    {
        $this->authorizeNotebook($request, $notebook);
        $notebook->update($request->validate(['name' => ['required', 'string', 'max:100']]));

        return back()->with('status', 'Caderno renomeado.');
    }

    public function destroy(Request $request, QuestionNotebook $notebook): RedirectResponse
    {
        $this->authorizeNotebook($request, $notebook);
        $notebook->delete();

        return redirect()->route('notebooks.index')->with('status', 'Caderno excluído. As questões continuam no banco.');
    }

    /** Adiciona ou remove a questão do caderno. */
    public function toggle(Request $request, QuestionNotebook $notebook, Question $question): JsonResponse|RedirectResponse
    {
        $this->authorizeNotebook($request, $notebook);
        $add = $request->validate(['add' => ['required', 'boolean']])['add'];

        if ($add) {
            $this->ensureAvailable($question);
            $notebook->questions()->syncWithoutDetaching([$question->id]);
        } else {
            $notebook->questions()->detach($question->id);
        }

        return $request->expectsJson()
            ? response()->json(['has_question' => (bool) $add])
            : back()->with('status', $add ? 'Questão adicionada.' : 'Questão removida do caderno.');
    }

    public function simulate(Request $request, QuestionNotebook $notebook, SimulationBuilder $builder): RedirectResponse
    {
        $user = $this->authorizeNotebook($request, $notebook);
        $data = $request->validate([
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.Simulation::MAX_QUESTIONS],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
        ]);
        $ids = $notebook->questions()->gradable()->pluck('questions.id')->shuffle()
            ->take($data['quantity'] ?? Simulation::MAX_QUESTIONS)->all();

        if ($ids === []) {
            throw ValidationException::withMessages(['simulation' => 'Este caderno ainda não tem questões para um simulado.']);
        }

        $simulation = $builder->createFromIds($user, 'Caderno: '.$notebook->name, $ids, ['duration_minutes' => $data['duration_minutes'] ?? null]);

        return redirect()->route('simulations.show', $simulation)->with('status', 'Simulado criado a partir do caderno.');
    }

    public static function createFor(User $user, string $name): QuestionNotebook
    {
        if (QuestionNotebook::query()->where('user_id', $user->id)->count() >= 200) {
            throw ValidationException::withMessages(['name' => 'Você atingiu o limite de 200 cadernos.']);
        }

        return QuestionNotebook::query()->create(['user_id' => $user->id, 'name' => trim($name)]);
    }

    protected function authorizeNotebook(Request $request, QuestionNotebook $notebook): User
    {
        $user = $this->student($request);
        abort_unless($notebook->user_id === $user->id, 404);

        return $user;
    }
}
