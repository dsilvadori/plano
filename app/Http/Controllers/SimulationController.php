<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesStudentArea;
use App\Models\Simulation;
use App\Models\User;
use App\Services\Questions\PerformanceReport;
use App\Services\Questions\QuestionFilters;
use App\Services\Questions\QuestionSearch;
use App\Services\Questions\SimulationBuilder;
use App\Services\Questions\SimulationRunner;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SimulationController extends Controller
{
    use AuthorizesStudentArea;

    public function __construct(
        protected SimulationBuilder $builder,
        protected SimulationRunner $runner,
        protected QuestionSearch $search,
    ) {}

    public function index(Request $request): View
    {
        $user = $this->student($request);
        $this->runner->maintain($user);

        return view('dashboard.simulations.index', [
            'simulations' => Simulation::query()
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('user_id', $user->id)->where('kind', 'student'))
                    ->orWhereHas('attempts', fn ($query) => $query->where('user_id', $user->id)))
                ->withCount('questions')
                ->with(['attempts' => fn ($query) => $query->where('user_id', $user->id)->orderByDesc('number')])
                ->latest('id')
                ->paginate(12),
        ]);
    }

    public function teachers(Request $request): View
    {
        $user = $this->student($request);
        $this->runner->maintain($user);

        return view('dashboard.simulations.teachers', [
            'simulations' => Simulation::query()->fromTeachersFor($user)
                ->whereHas('questions')
                ->withCount('questions')
                ->with(['courses:courses.id,courses.name', 'attempts' => fn ($query) => $query->where('user_id', $user->id)->orderByDesc('number')])
                ->orderByDesc('available_from')->latest('id')
                ->paginate(12),
        ]);
    }

    public function create(Request $request): View
    {
        $user = $this->student($request);
        $similar = $request->integer('semelhante') ? Simulation::query()->find($request->integer('semelhante')) : null;

        if ($similar && ! $similar->isVisibleTo($user)) {
            $similar = null;
        }

        return view('dashboard.simulations.create', [
            'facets' => $this->search->facets(),
            // Filtros vindos do treinamento ("Criar simulado com estes filtros") ou de um simulado parecido.
            'prefill' => $similar ? $this->configFrom($similar) : [
                'mode' => 'quick',
                'filters' => QuestionFilters::from($request->query())->toQuery(),
            ],
            'similar' => $similar,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->student($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'target_exam' => ['nullable', 'string', 'max:150'],
            'scheduled_for' => ['nullable', 'date', 'after_or_equal:today'],
            'timed' => ['required', 'boolean'],
            'duration_minutes' => ['nullable', 'required_if:timed,1', 'integer', 'min:1', 'max:600'],
            'can_pause' => ['nullable', 'boolean'],
            'shuffle' => ['nullable', 'boolean'],
            'random' => ['nullable', 'boolean'],
            'favorites' => ['nullable', 'boolean'],
            'pool' => ['nullable', Rule::in(['nao-resolvidas', 'errei'])],
            'mode' => ['required', Rule::in(['quick', 'subjects'])],
            'quantity' => ['nullable', 'required_if:mode,quick', 'integer', 'min:1', 'max:'.Simulation::MAX_QUESTIONS],
            'filters' => ['nullable', 'array'],
            'blocks' => ['nullable', 'required_if:mode,subjects', 'array', 'max:20'],
            'blocks.*.materia' => ['required_if:mode,subjects', 'integer'],
            'blocks.*.quantity' => ['required_if:mode,subjects', 'integer', 'min:1', 'max:'.Simulation::MAX_QUESTIONS],
            'accept_partial' => ['nullable', 'boolean'],
        ], [], [
            'title' => 'nome do simulado', 'duration_minutes' => 'duração', 'quantity' => 'quantidade de questões',
            'blocks' => 'matérias', 'blocks.*.materia' => 'matéria', 'blocks.*.quantity' => 'quantidade', 'scheduled_for' => 'data prevista',
        ]);

        // O PHP lê de $request->input: validate() descarta as chaves aninhadas sem regra (assunto, banca...).
        $blocks = $data['mode'] === 'quick'
            ? [['filters' => QuestionFilters::from((array) $request->input('filters', []))->toQuery(), 'quantity' => (int) $data['quantity']]]
            : collect((array) $request->input('blocks'))->map(fn (array $block): array => [
                'filters' => QuestionFilters::from($block)->toQuery(),
                'quantity' => (int) $block['quantity'],
            ])->values()->all();

        $requested = array_sum(array_column($blocks, 'quantity'));

        if ($requested > Simulation::MAX_QUESTIONS) {
            throw ValidationException::withMessages(['blocks' => 'O simulado pode ter até '.Simulation::MAX_QUESTIONS.' questões; você pediu '.$requested.'.']);
        }

        $options = [
            'pool' => $data['pool'] ?? '',
            'favorites' => (bool) ($data['favorites'] ?? false),
            'random' => (bool) ($data['random'] ?? false),
        ];
        $draw = $this->builder->draw($user, $blocks, $options);
        $found = count($draw['ids']);

        if ($found === 0 || ($found < $requested && ! ($data['accept_partial'] ?? false))) {
            return back()->withInput()
                ->withErrors(['availability' => $this->shortageMessage($draw['blocks'], $blocks, $data['mode'])])
                ->with('available_total', $found);
        }

        $simulation = $this->builder->createFromIds($user, $data['title'], $draw['ids'], [
            'target_exam' => $data['target_exam'] ?? null,
            'scheduled_for' => $data['scheduled_for'] ?? null,
            'duration_minutes' => $data['timed'] ? $data['duration_minutes'] : null,
            'can_pause' => (bool) ($data['can_pause'] ?? false),
            'shuffle' => (bool) ($data['shuffle'] ?? false),
            'config' => ['mode' => $data['mode'], 'blocks' => $blocks, ...$options],
        ]);

        return redirect()->route('simulations.show', $simulation)->with('status', "Simulado criado com {$found} questão(ões).");
    }

    public function show(Request $request, Simulation $simulation): View
    {
        $user = $this->authorizeSimulation($request, $simulation);
        $this->runner->maintain($user);

        return view('dashboard.simulations.show', [
            'simulation' => $simulation->loadCount('questions'),
            'attempts' => $simulation->attempts()->where('user_id', $user->id)->orderByDesc('number')->get()->each->setRelation('simulation', $simulation),
            'subjects' => $simulation->questions()->with('subjectTerm')->get()
                ->countBy(fn ($question) => $question->subjectTerm?->name ?? 'Outras matérias')->sortDesc(),
        ]);
    }

    public function start(Request $request, Simulation $simulation): RedirectResponse
    {
        $user = $this->authorizeSimulation($request, $simulation);

        return redirect()->route('simulations.run', $this->runner->start($simulation, $user));
    }

    public function duplicate(Request $request, Simulation $simulation): RedirectResponse
    {
        $user = $this->authorizeSimulation($request, $simulation);
        abort_if($simulation->isTeacher(), 403);

        $copy = $this->builder->createFromIds(
            $user,
            mb_substr($simulation->title, 0, 140).' (cópia)',
            $simulation->questions()->pluck('questions.id')->all(),
            $simulation->only(['target_exam', 'duration_minutes', 'can_pause', 'shuffle', 'config']),
        );

        return redirect()->route('simulations.show', $copy)->with('status', 'Simulado duplicado.');
    }

    public function destroy(Request $request, Simulation $simulation): RedirectResponse
    {
        $this->authorizeSimulation($request, $simulation);
        abort_if($simulation->isTeacher(), 403);
        $simulation->delete();

        return redirect()->route('simulations.index')->with('status', 'Simulado excluído. As respostas já registradas continuam no seu desempenho.');
    }

    /** Simulado montado com os assuntos em que o aluno mais erra. */
    public function weakPoints(Request $request, PerformanceReport $report): RedirectResponse
    {
        $user = $this->student($request);
        $topics = $report->weakTopics($user)->take(5);

        if ($topics->isEmpty()) {
            throw ValidationException::withMessages(['simulation' => 'Resolva mais questões para identificarmos seus pontos fracos.']);
        }

        $blocks = $topics->map(fn (object $topic): array => ['filters' => ['assunto' => [$topic->id]], 'quantity' => 4])->values()->all();
        // Primeiro o que ainda não acertou; completa com as demais do mesmo assunto.
        $wrong = $this->builder->draw($user, $blocks, ['pool' => 'errei'])['ids'];
        $missing = max(0, 20 - count($wrong));
        $ids = $missing === 0 ? $wrong : [
            ...$wrong,
            ...$this->builder->draw($user, collect($blocks)->map(fn (array $block) => ['quantity' => (int) ceil($missing / count($blocks))] + $block)->all(), ['pool' => 'nao-resolvidas'], $wrong)['ids'],
        ];

        if ($ids === []) {
            throw ValidationException::withMessages(['simulation' => 'Não há questões novas ou erradas nos seus pontos fracos. Continue treinando!']);
        }

        $simulation = $this->builder->createFromIds($user, 'Pontos fracos · '.now('America/Sao_Paulo')->format('d/m/Y'), array_slice($ids, 0, 20));

        return redirect()->route('simulations.show', $simulation)->with('status', 'Simulado criado com os assuntos em que você mais erra.');
    }

    protected function authorizeSimulation(Request $request, Simulation $simulation): User
    {
        $user = $this->student($request);
        abort_unless($simulation->isVisibleTo($user), 404);

        return $user;
    }

    protected function configFrom(Simulation $simulation): array
    {
        $common = [
            'title' => $simulation->title,
            'target_exam' => $simulation->target_exam,
            'duration_minutes' => $simulation->duration_minutes,
            'can_pause' => $simulation->can_pause,
            'shuffle' => $simulation->shuffle,
        ];
        $config = $simulation->config;

        if ($simulation->isTeacher() || ! isset($config['mode'], $config['blocks'])) {
            // Sem receita de sorteio: repete a proporção de questões por matéria.
            return $common + ['mode' => 'subjects', 'blocks' => $simulation->questions()->whereNotNull('subject_id')->pluck('subject_id')
                ->countBy()->map(fn (int $count, int $id) => ['materia' => [$id], 'quantity' => $count])->values()->all()];
        }

        $common += ['pool' => $config['pool'] ?? '', 'favorites' => $config['favorites'] ?? false, 'random' => $config['random'] ?? true];

        return $config['mode'] === 'quick'
            ? $common + ['mode' => 'quick', 'quantity' => $config['blocks'][0]['quantity'], 'filters' => $config['blocks'][0]['filters']]
            : $common + ['mode' => 'subjects', 'blocks' => array_map(fn (array $block) => $block['filters'] + ['quantity' => $block['quantity']], $config['blocks'])];
    }

    protected function shortageMessage(array $result, array $blocks, string $mode): string
    {
        if ($mode === 'quick') {
            return "Com esses critérios há {$result[0]['found']} questão(ões) disponível(is), e você pediu {$result[0]['requested']}.";
        }

        $names = collect($this->search->facets()['materia'])->pluck('label', 'value');

        return 'Não há questões suficientes: '.collect($result)
            ->filter(fn (array $block) => $block['found'] < $block['requested'])
            ->map(fn (array $block, int $index) => ($names[(string) ($blocks[$index]['filters']['materia'][0] ?? '')] ?? 'Matéria').": {$block['found']} de {$block['requested']}")
            ->implode('; ').'.';
    }
}
