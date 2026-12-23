<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesStudentArea;
use App\Models\QuestionNotebook;
use App\Models\SimulationAttempt;
use App\Models\SimulationAttemptQuestion;
use App\Services\Questions\SimulationBuilder;
use App\Services\Questions\SimulationRunner;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SimulationAttemptController extends Controller
{
    use AuthorizesStudentArea;

    public function __construct(protected SimulationRunner $runner) {}

    public function run(Request $request, SimulationAttempt $attempt): View|RedirectResponse
    {
        $this->authorizeAttempt($request, $attempt);

        if ($this->runner->finishIfExpired($attempt)) {
            return redirect()->route('simulations.result', $attempt);
        }

        $this->runner->touch($attempt);

        return view('dashboard.simulations.run', [
            'attempt' => $attempt,
            'items' => $attempt->items()->with(['version', 'question.subjectTerm', 'question.boardTerm'])->get(),
        ]);
    }

    /** Salvamento automático: respostas alteradas desde o último envio. Também serve de sinal de presença. */
    public function save(Request $request, SimulationAttempt $attempt): JsonResponse
    {
        $this->authorizeAttempt($request, $attempt);
        $data = $request->validate([
            'items' => ['present', 'array', 'max:200'],
            'items.*.id' => ['required', 'integer'],
            'items.*.answer' => ['nullable', 'string', 'max:5'],
            'items.*.marked' => ['required', 'boolean'],
            'items.*.seconds' => ['required', 'integer', 'min:0', 'max:86400'],
        ]);

        if ($this->runner->finishIfExpired($attempt)) {
            return response()->json(['finished' => true, 'url' => route('simulations.result', $attempt)]);
        }

        $items = $attempt->items()->whereKey(array_column($data['items'], 'id'))->with('version')->get()->keyBy('id');

        foreach ($data['items'] as $row) {
            $item = $items->get($row['id']);
            $answer = $row['answer'] ?? null;

            if (! $item || ($answer !== null && ! in_array($answer, array_column($item->version->options(), 'label'), true))) {
                continue;
            }

            if ($item->answer_label !== $answer) {
                $item->answered_at = $answer !== null ? now() : null;
            }

            $item->fill(['answer_label' => $answer, 'is_marked' => $row['marked'], 'seconds' => max($item->seconds, $row['seconds'])])->save();
        }

        $this->runner->touch($attempt);

        return response()->json(['finished' => false, 'remaining' => $attempt->remainingSeconds()]);
    }

    public function pause(Request $request, SimulationAttempt $attempt): RedirectResponse|JsonResponse
    {
        $this->authorizeAttempt($request, $attempt);

        if (! $this->runner->finishIfExpired($attempt)) {
            $this->runner->pause($attempt);
        }

        return $request->expectsJson()
            ? response()->json(['ok' => true])
            : redirect()->route('simulations.show', $attempt->simulation_id)->with('status', 'Suas respostas estão salvas. Continue quando quiser.');
    }

    public function finish(Request $request, SimulationAttempt $attempt): RedirectResponse
    {
        $this->authorizeAttempt($request, $attempt);
        $this->runner->finish($attempt);

        return redirect()->route('simulations.result', $attempt);
    }

    public function result(Request $request, SimulationAttempt $attempt): View|RedirectResponse
    {
        $user = $this->authorizeAttempt($request, $attempt);

        if (! $this->runner->finishIfExpired($attempt)) {
            return redirect()->route('simulations.run', $attempt);
        }

        $this->runner->recordHistory($attempt);

        if (! $attempt->answersReleased()) {
            return view('dashboard.simulations.awaiting', ['attempt' => $attempt]);
        }

        $items = $attempt->items()->with(['version', 'question.subjectTerm', 'question.topicTerm', 'question.boardTerm'])->get();
        $group = fn (string $relation, string $fallback) => $items
            ->groupBy(fn (SimulationAttemptQuestion $item) => $item->question->{$relation}?->name ?? $fallback)
            ->map(fn ($group) => ['total' => $group->count(), 'correct' => $group->where('is_correct', true)->count()])
            ->sortKeys();
        $show = $request->query('ver');
        $show = in_array($show, ['acertos', 'erros', 'brancos'], true) ? $show : 'todas';

        return view('dashboard.simulations.result', [
            'attempt' => $attempt,
            'canRepeat' => ! $attempt->simulation->trashed() && $attempt->simulation->isVisibleTo($user),
            'show' => $show,
            'items' => $items->filter(fn (SimulationAttemptQuestion $item) => match ($show) {
                'acertos' => $item->is_correct === true,
                'erros' => $item->is_correct === false,
                'brancos' => $item->answer_label === null,
                default => true,
            })->values(),
            'subjects' => $group('subjectTerm', 'Outras matérias'),
            'topics' => $group('topicTerm', 'Outros assuntos'),
            'notebooks' => QuestionNotebook::query()->where('user_id', $user->id)->orderBy('name')->get(),
        ]);
    }

    /** Novo simulado só com as questões erradas ou em branco desta realização. */
    public function derive(Request $request, SimulationAttempt $attempt, SimulationBuilder $builder): RedirectResponse
    {
        $user = $this->authorizeAttempt($request, $attempt);
        $only = $request->validate(['only' => ['required', Rule::in(['wrong', 'blank'])]])['only'];
        $ids = $this->questionIds($attempt, $only);
        $title = ($only === 'wrong' ? 'Erradas: ' : 'Em branco: ').$attempt->simulation->title;

        $simulation = $builder->createFromIds($user, $title, $ids);

        return redirect()->route('simulations.run', $this->runner->start($simulation, $user));
    }

    public function addToNotebook(Request $request, SimulationAttempt $attempt): RedirectResponse
    {
        $user = $this->authorizeAttempt($request, $attempt);
        $data = $request->validate([
            'notebook_id' => ['nullable', 'integer'],
            'name' => ['nullable', 'required_without:notebook_id', 'string', 'max:100'],
        ], ['name.required_without' => 'Escolha um caderno ou dê nome a um novo.']);
        $ids = $this->questionIds($attempt, 'wrong');

        $notebook = filled($data['notebook_id'] ?? null)
            ? QuestionNotebook::query()->where('user_id', $user->id)->findOrFail($data['notebook_id'])
            : QuestionNotebookController::createFor($user, $data['name']);
        $notebook->questions()->syncWithoutDetaching($ids);

        return back()->with('status', count($ids).' questão(ões) errada(s) no caderno "'.$notebook->name.'".');
    }

    /** @return array<int, int> */
    protected function questionIds(SimulationAttempt $attempt, string $only): array
    {
        abort_unless($attempt->isFinished() && $attempt->answersReleased(), 403);

        $ids = $attempt->items()
            ->when($only === 'wrong', fn ($query) => $query->where('is_correct', false), fn ($query) => $query->whereNull('answer_label'))
            ->pluck('question_id')->all();

        if ($ids === []) {
            throw ValidationException::withMessages(['simulation' => $only === 'wrong' ? 'Você não errou nenhuma questão.' : 'Nenhuma questão ficou em branco.']);
        }

        return $ids;
    }

    protected function authorizeAttempt(Request $request, SimulationAttempt $attempt): \App\Models\User
    {
        $user = $this->student($request);
        abort_unless($attempt->user_id === $user->id, 404);

        return $user;
    }
}
