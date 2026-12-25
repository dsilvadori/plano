@php
    use App\Services\Questions\PerformanceReport;
    $seconds = fn (?int $value) => $value === null ? '—' : ($value >= 60 ? intdiv($value, 60).' min '.($value % 60).' s' : $value.' s');
    $number = fn ($value) => number_format($value, 0, ',', '.');
    $tiles = [
        'Questões resolvidas' => $number($report['answered']),
        'Questões distintas' => $number($report['distinct']),
        'Acertos' => $number($report['correct']),
        'Erros' => $number($report['wrong']),
        'Aproveitamento' => $report['accuracy'] === null ? '—' : $report['accuracy'].'%',
        'Média por dia' => number_format($report['per_day'], 1, ',', '.'),
        'Tempo por questão' => $seconds($report['avg_seconds']),
    ];
@endphp

<x-question-page title="Meu desempenho" subtitle="Treinamento e simulados juntos, ou separados pelo filtro de modalidade.">
    <form method="GET" class="qb-panel qb-grid" data-qb-autosubmit>
        <label class="qb-field"><span class="qb-label">Período</span>
            <select name="periodo" class="qb-input">
                @foreach (PerformanceReport::PERIODS as $value => $label)
                    <option value="{{ $value }}" @selected($filters['periodo'] === (string) $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="qb-field"><span class="qb-label">Matéria</span>
            <select name="materia" class="qb-input">
                <option value="">Todas</option>
                @foreach ($facets['materia'] as $option)
                    <option value="{{ $option['value'] }}" @selected((string) $filters['materia'] === $option['value'])>{{ $option['label'] }}</option>
                @endforeach
            </select>
        </label>
        <label class="qb-field"><span class="qb-label">Concurso</span>
            <select name="concurso" class="qb-input">
                <option value="">Todos</option>
                @foreach ($facets['concurso'] as $option)
                    <option value="{{ $option['value'] }}" @selected((string) $filters['concurso'] === $option['value'])>{{ $option['label'] }}</option>
                @endforeach
            </select>
        </label>
        <label class="qb-field"><span class="qb-label">Modalidade</span>
            <select name="origem" class="qb-input">
                <option value="">Treinamento e simulados</option>
                @foreach (PerformanceReport::SOURCES as $value => $label)
                    <option value="{{ $value }}" @selected($filters['origem'] === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
    </form>

    <dl class="qb-tiles">
        @foreach ($tiles as $label => $value)
            <div class="qb-panel"><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>

    <section class="qb-panel">
        <h2 class="qb-subtitle">Principais dificuldades e revisão</h2>
        @if ($weakTopics->isEmpty())
            <p class="qb-muted mt-1">Quando você resolver ao menos {{ PerformanceReport::WEAK_MIN_ANSWERS }} questões de um assunto e ficar abaixo de 70%, ele aparece aqui com sugestões de treino.</p>
        @else
            <p class="qb-muted mt-1">Assuntos abaixo de 70%, pela sua última resposta em cada questão.</p>
            <ul class="qb-list">
                @foreach ($weakTopics as $topic)
                    <li class="qb-row">
                        <span><strong>{{ $topic->name }}</strong> <span class="qb-muted">{{ $topic->subject }} · {{ $topic->correct }} de {{ $topic->total }} certas ({{ $topic->accuracy }}%)</span></span>
                        <span class="qb-actions">
                            <a class="qb-link" href="{{ route('questions.index', ['assunto' => [$topic->id], 'situacao' => 'errei']) }}">Rever erradas</a>
                            <a class="qb-link" href="{{ route('questions.index', ['assunto' => [$topic->id], 'situacao' => 'nao-resolvidas']) }}">Treinar novas</a>
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
        <div class="qb-actions mt-4">
            @if ($weakTopics->isNotEmpty())
                <form method="POST" action="{{ route('simulations.weak-points') }}">@csrf<button type="submit" class="qb-btn qb-btn-primary">Criar simulado dos pontos fracos</button></form>
            @endif
            @if ($reviewCount > 0)
                <a href="{{ route('questions.index', ['situacao' => 'errei']) }}" class="qb-btn">Rever questões erradas</a>
                <a href="{{ route('questions.index', ['situacao' => 'revisar']) }}" class="qb-btn">Rever as marcadas</a>
            @endif
        </div>
    </section>

    @if ($report['answered'] === 0)
        <p class="qb-panel qb-empty">Nenhuma resposta neste período. <a class="qb-link" href="{{ route('questions.index') }}">Resolver questões</a></p>
    @else
        <div class="qb-columns">
            @foreach (['weekly' => 'Evolução semanal', 'monthly' => 'Evolução mensal'] as $key => $title)
                <section class="qb-panel">
                    <h2 class="qb-subtitle">{{ $title }}</h2>
                    <p class="qb-muted">Percentual de acertos {{ $key === 'weekly' ? 'por semana (data da segunda-feira)' : 'por mês' }}.</p>
                    <div class="qb-chart" role="list">
                        @foreach ($report[$key] as $point)
                            <div class="qb-chart-col" role="listitem" tabindex="0" data-tip="{{ $point['accuracy'] }}% de acerto em {{ $point['total'] }} {{ $point['total'] === 1 ? 'questão' : 'questões' }}"
                                 aria-label="{{ $point['label'] }}: {{ $point['accuracy'] }}% de acerto em {{ $point['total'] }} questões">
                                <span class="qb-chart-value">{{ $point['accuracy'] }}%</span>
                                <span class="qb-chart-track"><span style="height: {{ round(max(1, $point['accuracy']) * .08, 2) }}rem"></span></span>
                                <span class="qb-chart-label">{{ $point['label'] }}</span>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>

        <div class="qb-columns">
            @include('dashboard.questions.partials.accuracy', ['title' => 'Por matéria', 'rows' => $report['subjects']])
            @include('dashboard.questions.partials.accuracy', ['title' => 'Por assunto', 'rows' => $report['topics']])
            @if ($report['boards']->isNotEmpty())
                @include('dashboard.questions.partials.accuracy', ['title' => 'Por banca', 'rows' => $report['boards']])
            @endif
            <section class="qb-panel">
                <h2 class="qb-subtitle">Questões por dia</h2>
                <table class="qb-table">
                    <thead><tr><th>Dia</th><th>Resolvidas</th><th>Acerto</th></tr></thead>
                    <tbody>
                        @foreach ($report['daily']->reverse()->take(14) as $day => $row)
                            <tr><td>{{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}</td><td>{{ $row['total'] }}</td><td>{{ (int) round($row['correct'] / $row['total'] * 100) }}%</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        </div>
    @endif

    <section class="qb-panel">
        <h2 class="qb-subtitle">Histórico de simulados</h2>
        @if ($simulationAttempts->isEmpty())
            <p class="qb-muted mt-1">Nenhum simulado concluído ainda. <a class="qb-link" href="{{ route('simulations.create') }}">Criar simulado</a></p>
        @else
            <div class="overflow-x-auto">
                <table class="qb-table">
                    <thead><tr><th>Simulado</th><th>Data</th><th>Acertos</th><th>Aproveitamento</th></tr></thead>
                    <tbody>
                        @foreach ($simulationAttempts as $attempt)
                            <tr>
                                <td><a class="qb-link" href="{{ route('simulations.result', $attempt) }}">{{ $attempt->simulation->title }}</a></td>
                                <td>{{ $attempt->finished_at->timezone('America/Sao_Paulo')->format('d/m/Y') }}</td>
                                <td>{{ $attempt->correct }}/{{ $attempt->total }}</td>
                                <td>{{ $attempt->percentage() }}%</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</x-question-page>
