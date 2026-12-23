@php
    $selectClass = 'mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-100 focus:border-sky-400/40 focus:ring-0';
    $overallAccuracy = $totals['answered'] > 0 ? (int) round(($totals['correct'] / $totals['answered']) * 100) : null;
    $filterLabels = [
        'q' => 'Busca',
        'materia' => 'Matéria',
        'assunto' => 'Assunto',
        ...($showExamBoard ? ['banca' => 'Banca'] : []),
        'concurso' => 'Concurso',
        'tipo' => 'Tipo',
        'situacao' => 'Situação',
    ];
    $displayValue = function (string $key, string $value) use ($statuses, $types): string {
        return match ($key) {
            'tipo' => $types[$value] ?? $value,
            'situacao' => $statuses[$value] ?? $value,
            default => $value,
        };
    };
    $urlWithout = fn (string ...$keys) => route('questions.banks', collect($filters)->except([...$keys, 'page'])->filter(fn ($v, $k) => filled($v) && ! ($k === 'ordem' && $v === 'titulo'))->all());
    $urlWith = fn (array $changes) => route('questions.banks', collect($filters)->merge($changes)->filter(fn ($v, $k) => filled($v) && ! ($k === 'ordem' && $v === 'titulo'))->all());
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="hero-panel">
            <p class="text-sm uppercase tracking-[0.25em] text-amber-300">Banco de questões</p>
            <h1 class="mt-2 text-3xl font-semibold text-white">Encontre o caderno certo e pratique.</h1>
            <p class="mt-3 max-w-2xl text-sm text-slate-300">Filtre por matéria, assunto{{ $showExamBoard ? ', banca' : '' }}, concurso, tipo de questão ou pelo que você ainda não resolveu.</p>

            <dl class="mt-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div class="rounded-2xl border border-white/10 bg-white/5 px-4 py-3">
                    <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Cadernos</dt>
                    <dd class="mt-1 text-2xl font-semibold text-white">{{ $totals['banks'] }}</dd>
                </div>
                <div class="rounded-2xl border border-white/10 bg-white/5 px-4 py-3">
                    <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Resolvidas</dt>
                    <dd class="mt-1 text-2xl font-semibold text-white">{{ $totals['answered'] }}<span class="text-sm font-normal text-slate-400"> / {{ $totals['questions'] }}</span></dd>
                </div>
                <div class="rounded-2xl border border-white/10 bg-white/5 px-4 py-3">
                    <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Aproveitamento</dt>
                    <dd class="mt-1 text-2xl font-semibold text-white">{{ $overallAccuracy !== null ? $overallAccuracy.'%' : '—' }}</dd>
                </div>
                <a href="{{ $urlWith(['situacao' => 'com-erros']) }}" class="rounded-2xl border border-rose-400/20 bg-rose-400/10 px-4 py-3 transition hover:bg-rose-400/20">
                    <dt class="text-xs uppercase tracking-[0.18em] text-rose-200">Para revisar</dt>
                    <dd class="mt-1 text-2xl font-semibold text-white">{{ $totals['wrong'] }}</dd>
                </a>
            </dl>
        </div>
    </x-slot>

    <x-question-tabs />

    <form method="GET" action="{{ route('questions.banks') }}" class="card-panel mt-5" data-question-filters>
        <div class="flex flex-col gap-3 lg:flex-row lg:items-end">
            <div class="flex-1">
                <label for="questions-search" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Buscar</label>
                <div class="mt-1 flex items-center gap-2 rounded-xl border border-white/10 bg-slate-950 px-3 py-2 focus-within:border-sky-400/40">
                    <svg class="h-4 w-4 shrink-0 text-slate-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 3.47 9.77l3.13 3.13a.75.75 0 1 0 1.06-1.06l-3.13-3.13A5.5 5.5 0 0 0 9 3.5ZM5 9a4 4 0 1 1 8 0 4 4 0 0 1-8 0Z" clip-rule="evenodd" />
                    </svg>
                    <input id="questions-search" type="search" name="q" value="{{ $filters['q'] }}" maxlength="100" autocomplete="off"
                        placeholder="Ex.: crase, regra de três, Windows 10"
                        class="w-full min-w-0 border-0 bg-transparent p-0 text-sm text-slate-100 placeholder:text-slate-500 focus:outline-none focus:ring-0">
                </div>
            </div>
            <div class="lg:w-56">
                <label for="filter-ordem" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Ordenar por</label>
                <select id="filter-ordem" name="ordem" class="{{ $selectClass }}" data-auto-submit>
                    @foreach ($sorts as $value => $label)
                        <option value="{{ $value }}" @selected($filters['ordem'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="rounded-xl bg-amber-300 px-5 py-2.5 text-sm font-semibold text-slate-950">Filtrar</button>
        </div>

        @if ($facets['subjects']->isNotEmpty())
            <div class="mt-4 flex flex-wrap gap-2" aria-label="Matérias">
                <a href="{{ $urlWithout('materia', 'assunto') }}" @class([
                    'rounded-full border px-3 py-1.5 text-xs font-semibold transition',
                    'border-amber-300/50 bg-amber-300 text-slate-950' => $filters['materia'] === '',
                    'border-white/10 bg-white/5 text-slate-200 hover:border-sky-400/30' => $filters['materia'] !== '',
                ])>Todas as matérias</a>
                @foreach ($facets['subjects'] as $option)
                    @php $isActive = \App\Support\QuestionTaxonomy::key($filters['materia']) === \App\Support\QuestionTaxonomy::key($option['value']); @endphp
                    <a href="{{ $urlWith(['materia' => $option['value'], 'assunto' => '', 'page' => null]) }}" @class([
                        'rounded-full border px-3 py-1.5 text-xs font-semibold transition',
                        'border-amber-300/50 bg-amber-300 text-slate-950' => $isActive,
                        'border-white/10 bg-white/5 text-slate-200 hover:border-sky-400/30' => ! $isActive,
                    ])>{{ $option['label'] }} <span class="opacity-70">({{ $option['count'] }})</span></a>
                @endforeach
            </div>
        @endif

        <input type="hidden" name="materia" value="{{ $filters['materia'] }}">

        <div class="mt-4">
            <div @class(['grid gap-3 sm:grid-cols-2', 'lg:grid-cols-5' => $showExamBoard, 'lg:grid-cols-4' => ! $showExamBoard])>
                @if ($showExamBoard)
                <div>
                    <label for="filter-banca" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Banca</label>
                    <select id="filter-banca" name="banca" class="{{ $selectClass }}" data-auto-submit>
                        <option value="">Todas</option>
                        @foreach ($facets['boards'] as $option)
                            <option value="{{ $option['value'] }}" @selected(\App\Support\QuestionTaxonomy::key($filters['banca']) === \App\Support\QuestionTaxonomy::key($option['value']))>{{ $option['label'] }} ({{ $option['count'] }})</option>
                        @endforeach
                    </select>
                </div>
                @endif
                <div>
                    <label for="filter-concurso" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Concurso</label>
                    <select id="filter-concurso" name="concurso" class="{{ $selectClass }}" data-auto-submit>
                        <option value="">Todos</option>
                        @foreach ($facets['exams'] as $option)
                            <option value="{{ $option['value'] }}" @selected(\App\Support\QuestionTaxonomy::key($filters['concurso']) === \App\Support\QuestionTaxonomy::key($option['value']))>{{ $option['label'] }} ({{ $option['count'] }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filter-tipo" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Tipo de questão</label>
                    <select id="filter-tipo" name="tipo" class="{{ $selectClass }}" data-auto-submit>
                        <option value="">Todos</option>
                        @foreach ($facets['types'] as $option)
                            <option value="{{ $option['value'] }}" @selected($filters['tipo'] === $option['value'])>{{ $option['label'] }} ({{ $option['count'] }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filter-assunto" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Assunto</label>
                    <select id="filter-assunto" name="assunto" class="{{ $selectClass }}" data-auto-submit>
                        <option value="">Todos</option>
                        @foreach ($facets['topics'] as $option)
                            <option value="{{ $option['value'] }}" @selected(\App\Support\QuestionTaxonomy::key($filters['assunto']) === \App\Support\QuestionTaxonomy::key($option['value']))>{{ $option['label'] }} ({{ $option['count'] }})</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filter-situacao" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Situação</label>
                    <select id="filter-situacao" name="situacao" class="{{ $selectClass }}" data-auto-submit>
                        <option value="">Todas</option>
                        @foreach ($statuses as $value => $label)
                            <option value="{{ $value }}" @selected($filters['situacao'] === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>
    </form>

    <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-sm text-slate-300" data-results-count>
            <strong class="text-white">{{ $resultsCount }}</strong> caderno(s) encontrado(s)@if ($groups->count() > 1) em {{ $groups->count() }} matérias @endif
        </p>
        @if ($activeFilters->isNotEmpty())
            <div class="flex flex-wrap items-center gap-2">
                @foreach ($activeFilters as $key => $value)
                    <a href="{{ $key === 'materia' ? $urlWithout('materia', 'assunto') : $urlWithout($key) }}" class="inline-flex items-center gap-1 rounded-full border border-sky-400/20 bg-sky-400/10 px-3 py-1 text-xs font-semibold text-sky-100 hover:bg-sky-400/20" title="Remover filtro">
                        {{ $filterLabels[$key] }}: {{ $displayValue($key, $value) }}
                        <span aria-hidden="true">×</span>
                    </a>
                @endforeach
                <a href="{{ route('questions.banks') }}" class="text-xs font-semibold text-slate-300 underline hover:text-white">Limpar filtros</a>
            </div>
        @endif
    </div>

    @php
        // Com algum filtro ativo (ou uma matéria só), as matérias já abrem expandidas.
        $openGroups = $activeFilters->isNotEmpty() || $groups->count() === 1;
    @endphp

    <div class="mt-4 space-y-4">
        @forelse ($groups as $group)
            <details class="card-panel group/subject" data-question-subject="{{ \App\Support\QuestionTaxonomy::key($group['subject']) }}" @if ($openGroups) open @endif>
                <summary class="flex cursor-pointer select-none list-none flex-col gap-3 sm:flex-row sm:items-center sm:justify-between [&::-webkit-details-marker]:hidden">
                    <div class="flex items-center gap-3">
                        <svg class="h-4 w-4 shrink-0 text-amber-300 transition group-open/subject:rotate-90" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                            <path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.17 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd" />
                        </svg>
                        <div>
                            <h2 class="text-lg font-semibold text-white">{{ $group['subject'] }}</h2>
                            <p class="text-xs text-slate-400">
                                {{ $group['topics']->count() }} assunto(s) · {{ $group['banks'] }} caderno(s) · {{ $group['total'] }} questões
                                @if ($group['wrong'] > 0)
                                    · <span class="text-rose-200">{{ $group['wrong'] }} erro(s) para revisar</span>
                                @endif
                            </p>
                        </div>
                    </div>
                    <div class="w-full sm:w-56">
                        <div class="mb-1 flex items-center justify-between text-xs text-slate-300">
                            <span>{{ $group['answered'] }} / {{ $group['total'] }}</span>
                            @if ($group['accuracy'] !== null)
                                <span>{{ $group['accuracy'] }}% de acerto</span>
                            @endif
                        </div>
                        <div class="h-1.5 overflow-hidden rounded-full bg-slate-800">
                            <div class="h-full rounded-full bg-sky-400" style="width: {{ $group['progress'] }}%"></div>
                        </div>
                    </div>
                </summary>

                <div class="mt-5 space-y-5 border-t border-white/5 pt-4">
                    @foreach ($group['topics'] as $topicGroup)
                        <section data-question-topic="{{ $topicGroup['key'] }}">
                            <div class="flex items-baseline justify-between gap-3">
                                <h3 class="text-sm font-semibold uppercase tracking-[0.14em] text-sky-200">{{ $topicGroup['topic'] }}</h3>
                                <span class="text-xs text-slate-400">{{ $topicGroup['entries']->count() }} caderno(s)</span>
                            </div>

                            <div class="mt-2 grid gap-2 lg:grid-cols-2">
                                @foreach ($topicGroup['entries'] as $entry)
                                    @php $bank = $entry['bank']; @endphp
                                    <article class="flex flex-col gap-3 rounded-2xl border border-white/10 bg-white/[0.03] p-4" data-question-bank-card="{{ $bank->id }}">
                                        <div class="flex items-start justify-between gap-3">
                                            <h4 class="font-semibold text-white">{{ trim(preg_replace('/\.pdf$/i', '', $bank->title)) }}</h4>
                                            @if ($entry['status'] === 'concluidos')
                                                <span class="shrink-0 rounded-full border border-emerald-400/30 bg-emerald-400/10 px-2.5 py-0.5 text-xs font-semibold text-emerald-100">Concluído</span>
                                            @elseif ($entry['status'] === 'em-andamento')
                                                <span class="shrink-0 rounded-full border border-sky-400/30 bg-sky-400/10 px-2.5 py-0.5 text-xs font-semibold text-sky-100">Em andamento</span>
                                            @endif
                                        </div>

                                        <div class="flex flex-wrap items-center gap-1.5 text-xs">
                                            @foreach ($entry['types'] as $type)
                                                <span class="rounded-full border border-violet-400/30 bg-violet-400/10 px-2.5 py-0.5 font-semibold text-violet-100">{{ $types[$type] }}</span>
                                            @endforeach
                                            @if ($showExamBoard && $entry['board'])
                                                <span class="rounded-full border border-white/10 bg-white/5 px-2.5 py-0.5 font-semibold uppercase text-slate-200">{{ $entry['board'] }}</span>
                                            @endif
                                            @if ($bank->exam_year)
                                                <span class="rounded-full border border-white/10 bg-white/5 px-2.5 py-0.5 font-semibold text-slate-200">{{ $bank->exam_year }}</span>
                                            @endif
                                            @if ($bank->exam_name)
                                                <span class="text-slate-400">{{ $bank->exam_name }}</span>
                                            @endif
                                        </div>

                                        <div>
                                            <div class="mb-1 flex items-center justify-between text-xs text-slate-300">
                                                <span>{{ $entry['answered'] }} de {{ $entry['total'] }} resolvida(s)</span>
                                                @if ($entry['accuracy'] !== null)
                                                    <span>{{ $entry['accuracy'] }}% de acerto</span>
                                                @endif
                                            </div>
                                            <div class="h-1.5 overflow-hidden rounded-full bg-slate-800">
                                                <div class="h-full rounded-full bg-sky-400" style="width: {{ $entry['progress'] }}%"></div>
                                            </div>
                                        </div>

                                        <div class="flex flex-wrap gap-2 sm:mt-auto">
                                            @if ($entry['status'] === 'em-andamento')
                                                <a href="{{ route('questions.show', [$bank, 'mostrar' => 'nao-respondidas']) }}" class="rounded-xl bg-amber-300 px-4 py-1.5 text-sm font-semibold text-slate-950">Continuar</a>
                                            @else
                                                <a href="{{ route('questions.show', $bank) }}" class="rounded-xl {{ $entry['status'] === 'concluidos' ? 'border border-sky-400/20 bg-sky-400/10 text-sky-100' : 'bg-amber-300 text-slate-950' }} px-4 py-1.5 text-sm font-semibold">
                                                    {{ $entry['status'] === 'concluidos' ? 'Ver questões' : 'Resolver' }}
                                                </a>
                                            @endif
                                            @if ($entry['wrong'] > 0)
                                                <a href="{{ route('questions.show', [$bank, 'mostrar' => 'erradas']) }}" class="rounded-xl border border-rose-400/30 bg-rose-400/10 px-4 py-1.5 text-sm font-semibold text-rose-100">Revisar {{ $entry['wrong'] }} erro(s)</a>
                                            @endif
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>
            </details>
        @empty
            <div class="card-panel">
                @if ($activeFilters->isNotEmpty())
                    <p class="text-sm text-slate-300">Nenhum caderno encontrado com esses filtros.</p>
                    <a href="{{ route('questions.banks') }}" class="mt-3 inline-flex rounded-xl border border-white/10 bg-white/5 px-4 py-2 text-sm font-semibold text-slate-100">Limpar filtros</a>
                @else
                    <p class="text-sm text-slate-300">Ainda não há bancos de questões publicados.</p>
                @endif
            </div>
        @endforelse
    </div>

    <script>
        (() => {
            const form = document.querySelector('[data-question-filters]');

            form?.querySelectorAll('[data-auto-submit]').forEach((select) => {
                select.addEventListener('change', () => form.requestSubmit ? form.requestSubmit() : form.submit());
            });

            // Não envia campos vazios: a URL fica limpa e fácil de compartilhar.
            form?.addEventListener('submit', () => {
                form.querySelectorAll('input[name], select[name]').forEach((field) => {
                    if (field.value === '' || (field.name === 'ordem' && field.value === 'titulo')) {
                        field.disabled = true;
                    }
                });
            });
        })();
    </script>
</x-app-layout>
