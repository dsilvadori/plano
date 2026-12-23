@php
    use App\Services\Questions\QuestionFilters;
    $query = $filters->toQuery();
    $first = $questions->first();
@endphp

<x-question-page title="Treinamento de questões" subtitle="Filtre, resolva e veja o comentário logo após cada resposta.">
    <x-slot name="actions">
        <a href="{{ route('questions.banks') }}" class="qb-link">Ver listas prontas</a>
    </x-slot>

    <details class="qb-panel qb-filter-panel" open data-qb-collapse="{{ $query === [] ? '' : 'mobile' }}">
        <summary class="qb-filter-toggle">Filtros</summary>

        <form method="GET" action="{{ route('questions.index') }}" data-qb-filter-form data-count-url="{{ route('questions.count') }}">
            <div class="qb-chips" role="radiogroup" aria-label="Situação das questões">
                @foreach (QuestionFilters::SITUATIONS as $value => $label)
                    <label class="qb-chip">
                        <input type="radio" name="situacao" value="{{ $value }}" @checked($filters->get('situacao') === $value)>
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </div>

            <input type="search" name="q" value="{{ $filters->get('q') }}" maxlength="100" autocomplete="off" class="qb-input qb-search"
                   placeholder="Pesquisar por palavra-chave ou número da questão..." aria-label="Palavra-chave">

            @include('dashboard.questions.partials.filters')

            <div class="qb-footer">
                <p aria-live="polite"><strong data-qb-count>{{ number_format($questions->total(), 0, ',', '.') }}</strong> questões encontradas</p>
                <div class="qb-actions">
                    <a href="{{ route('questions.index') }}" class="qb-btn">Limpar filtros</a>
                    <button type="button" class="qb-btn" data-qb-save-filter>Salvar filtro</button>
                    <button type="submit" class="qb-btn" formaction="{{ route('simulations.create') }}">Criar simulado com estes filtros</button>
                    <button type="submit" class="qb-btn qb-btn-primary">Buscar questões</button>
                </div>
            </div>
        </form>

        <form method="POST" action="{{ route('questions.filters.store') }}" class="qb-inline-form" data-qb-save-form hidden>
            @csrf
            <span data-qb-save-fields hidden></span>
            <input type="text" name="name" required maxlength="80" class="qb-input" placeholder="Nome do filtro. Ex.: Português VUNESP" aria-label="Nome do filtro">
            <button type="submit" class="qb-btn qb-btn-primary">Salvar</button>
        </form>

        @if ($savedFilters->isNotEmpty())
            <div class="qb-saved">
                <span class="qb-label">Filtros salvos</span>
                @foreach ($savedFilters as $saved)
                    <span class="qb-saved-item">
                        <a href="{{ route('questions.index', $saved->filters) }}">{{ $saved->name }}</a>
                        <form method="POST" action="{{ route('questions.filters.destroy', $saved) }}" data-confirm="Excluir o filtro &quot;{{ $saved->name }}&quot;?">
                            @csrf @method('DELETE')
                            <button type="submit" aria-label="Excluir filtro {{ $saved->name }}">×</button>
                        </form>
                    </span>
                @endforeach
            </div>
        @endif
    </details>

    <section class="qb-panel" id="resultados">
        <div class="qb-heading">
            <h2 class="qb-subtitle">{{ number_format($questions->total(), 0, ',', '.') }} questões</h2>
            @if ($first)
                <a href="{{ route('questions.solve', [$first->id] + $query) }}" class="qb-btn qb-btn-primary">Resolver em sequência</a>
            @endif
        </div>

        @if ($questions->isEmpty())
            <p class="qb-empty">Nenhuma questão com esses filtros. Remova algum filtro ou <a href="{{ route('questions.index') }}" class="qb-link">comece de novo</a>.</p>
        @else
            <ul class="qb-list">
                @foreach ($questions as $question)
                    @include('dashboard.questions.partials.row', ['url' => route('questions.solve', [$question->id] + $query)])
                @endforeach
            </ul>
            {{ $questions->onEachSide(1)->links('dashboard.questions.partials.pagination') }}
        @endif
    </section>

    <script type="application/json" data-qb-facets>@json($facets)</script>
</x-question-page>
