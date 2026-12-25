@php
    use App\Services\Questions\QuestionFilters;
    // Depois de um erro de validação valem os dados enviados; senão, o preenchimento sugerido.
    $hasOld = old('mode') !== null;
    $value = fn (string $key, $default = null) => $hasOld ? old($key) : ($prefill[$key] ?? $default);
    $mode = $value('mode', 'quick');
    $quickFilters = QuestionFilters::from((array) $value('filters', []));
    $blocks = array_values((array) ($value('blocks') ?: [[]]));
    $timed = $hasOld ? (bool) old('timed') : filled($prefill['duration_minutes'] ?? null);
    $subjects = $facets['materia'];
@endphp

<x-question-page title="Criar simulado" subtitle="Monte sua prova com as questões do banco.">
    <form method="POST" action="{{ route('simulations.store') }}" data-qb-simulation-form data-count-url="{{ route('questions.count') }}" class="qb-stack">
        @csrf

        <section class="qb-panel">
            <h2 class="qb-subtitle">1. Identificação</h2>
            <div class="qb-grid">
                <label class="qb-field"><span class="qb-label">Nome do simulado</span>
                    <input type="text" name="title" required maxlength="150" value="{{ $value('title') }}" class="qb-input" placeholder="Ex.: Revisão geral"></label>
                <label class="qb-field"><span class="qb-label">Concurso (opcional)</span>
                    <input type="text" name="target_exam" maxlength="150" value="{{ $value('target_exam') }}" class="qb-input" placeholder="Para qual concurso você estuda?"></label>
                <label class="qb-field"><span class="qb-label">Data prevista (opcional)</span>
                    <input type="date" name="scheduled_for" min="{{ now()->toDateString() }}" value="{{ $value('scheduled_for') }}" class="qb-input"></label>
            </div>
        </section>

        <section class="qb-panel">
            <h2 class="qb-subtitle">2. Questões</h2>
            <div class="qb-chips" role="radiogroup" aria-label="Modelo do simulado">
                <label class="qb-chip"><input type="radio" name="mode" value="quick" @checked($mode === 'quick')><span>Simulado rápido</span></label>
                <label class="qb-chip"><input type="radio" name="mode" value="subjects" @checked($mode === 'subjects')><span>Personalizado por matéria</span></label>
            </div>

            <div data-qb-mode="quick" @if ($mode !== 'quick') hidden @endif>
                <p class="qb-muted">Escolha os filtros e a quantidade; o sistema sorteia as questões.</p>
                <label class="qb-field qb-field-short"><span class="qb-label">Total de questões</span>
                    <input type="number" name="quantity" min="1" max="200" value="{{ $value('quantity', 20) }}" class="qb-input"></label>
                <input type="hidden" name="filters[q]" value="{{ $quickFilters->get('q') }}">
                <input type="hidden" name="filters[situacao]" value="{{ $quickFilters->get('situacao') }}">
                @if ($quickFilters->get('q') !== '' || $quickFilters->get('situacao') !== 'todas')
                    <p class="qb-muted">Do treinamento: {{ collect([$quickFilters->get('q') !== '' ? '"'.$quickFilters->get('q').'"' : null, $quickFilters->get('situacao') !== 'todas' ? QuestionFilters::SITUATIONS[$quickFilters->get('situacao')] : null])->filter()->implode(' · ') }}</p>
                @endif
                @include('dashboard.questions.partials.filters', ['filters' => $quickFilters, 'prefix' => 'filters'])
                <p class="mt-3" aria-live="polite"><strong data-qb-quick-count>—</strong> questões disponíveis com esses filtros</p>
            </div>

            <div data-qb-mode="subjects" @if ($mode !== 'subjects') hidden @endif>
                <p class="qb-muted">Defina quantas questões quer de cada matéria. Assunto, banca, escolaridade e dificuldade são opcionais.</p>
                <div data-qb-blocks>
                    @foreach ($blocks as $index => $block)
                        @include('dashboard.simulations.partials.block', ['index' => $index, 'block' => $block])
                    @endforeach
                </div>
                <template data-qb-block-template>
                    @include('dashboard.simulations.partials.block', ['index' => '__INDEX__', 'block' => []])
                </template>
                <div class="qb-footer">
                    <button type="button" class="qb-btn" data-qb-add-block>Adicionar matéria</button>
                    <p>Total: <strong data-qb-blocks-total>0</strong> questões</p>
                </div>
            </div>
        </section>

        <section class="qb-panel">
            <h2 class="qb-subtitle">3. Configurações</h2>
            <div class="qb-grid">
                <label class="qb-field"><span class="qb-label">Usar</span>
                    <select name="pool" class="qb-input" data-qb-pool>
                        <option value="">Todas as questões</option>
                        <option value="nao-resolvidas" @selected($value('pool') === 'nao-resolvidas')>Apenas não resolvidas</option>
                        <option value="errei" @selected($value('pool') === 'errei')>Apenas as que errei</option>
                    </select></label>
                <label class="qb-field"><span class="qb-label">Tempo de prova</span>
                    <select name="timed" class="qb-input" data-qb-timed>
                        <option value="0" @selected(! $timed)>Sem limite de tempo</option>
                        <option value="1" @selected($timed)>Com cronômetro</option>
                    </select></label>
                <label class="qb-field" data-qb-duration @if (! $timed) hidden @endif><span class="qb-label">Duração em minutos</span>
                    <input type="number" name="duration_minutes" min="1" max="600" value="{{ $value('duration_minutes', 60) }}" class="qb-input"></label>
            </div>
            <div class="qb-checks">
                <label><input type="checkbox" name="random" value="1" @checked($value('random', true))> Sortear questões aleatoriamente</label>
                <label><input type="checkbox" name="shuffle" value="1" @checked($value('shuffle', true))> Embaralhar a ordem na prova</label>
                <label><input type="checkbox" name="favorites" value="1" @checked($value('favorites', false))> Incluir minhas favoritas primeiro</label>
                <label data-qb-duration @if (! $timed) hidden @endif><input type="checkbox" name="can_pause" value="1" @checked($value('can_pause', true))> Pausar o cronômetro quando eu sair</label>
            </div>
        </section>

        @if (session('available_total'))
            <label class="qb-alert"><input type="checkbox" name="accept_partial" value="1"> Criar mesmo assim, com as {{ session('available_total') }} questões disponíveis</label>
        @endif

        <div class="qb-actions">
            <button type="submit" class="qb-btn qb-btn-primary">Criar simulado</button>
        </div>
    </form>

    <script type="application/json" data-qb-facets>@json($facets)</script>
</x-question-page>
