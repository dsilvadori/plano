<x-question-page :title="$notebook->name" :subtitle="$questions->total().' questão(ões)'">
    <x-slot name="actions">
        <a href="{{ route('notebooks.index') }}" class="qb-btn">Todos os cadernos</a>
    </x-slot>

    <div class="qb-panel qb-notebook-tools">
        <form method="POST" action="{{ route('notebooks.simulate', $notebook) }}" class="qb-inline-form">
            @csrf
            <input type="number" name="quantity" min="1" max="200" class="qb-input" placeholder="Questões (todas)" aria-label="Quantidade de questões">
            <input type="number" name="duration_minutes" min="1" max="600" class="qb-input" placeholder="Minutos (sem limite)" aria-label="Duração em minutos">
            <button type="submit" class="qb-btn qb-btn-primary" @disabled($questions->total() === 0)>Gerar simulado</button>
        </form>
        <form method="POST" action="{{ route('notebooks.update', $notebook) }}" class="qb-inline-form">
            @csrf @method('PATCH')
            <input type="text" name="name" value="{{ $notebook->name }}" required maxlength="100" class="qb-input" aria-label="Nome do caderno">
            <button type="submit" class="qb-btn">Renomear</button>
        </form>
        <form method="POST" action="{{ route('notebooks.destroy', $notebook) }}" data-confirm="Excluir este caderno? As questões continuam no banco.">
            @csrf @method('DELETE')
            <button type="submit" class="qb-btn qb-btn-danger">Excluir caderno</button>
        </form>
    </div>

    <section class="qb-panel">
        @if ($questions->isEmpty())
            <p class="qb-empty">Nenhuma questão aqui. No <a class="qb-link" href="{{ route('questions.index') }}">treinamento</a>, use o botão "Cadernos" para adicionar.</p>
        @else
            <ul class="qb-list">
                @foreach ($questions as $question)
                    @component('dashboard.questions.partials.row', ['question' => $question, 'url' => route('questions.solve', $question)])
                        <form method="POST" action="{{ route('notebooks.toggle', [$notebook, $question]) }}">
                            @csrf
                            <input type="hidden" name="add" value="0">
                            <button type="submit" class="qb-link">Remover</button>
                        </form>
                    @endcomponent
                @endforeach
            </ul>
            {{ $questions->links('dashboard.questions.partials.pagination') }}
        @endif
    </section>
</x-question-page>
