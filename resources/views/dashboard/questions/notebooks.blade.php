<x-question-page title="Meus cadernos" subtitle="Organize questões do banco do seu jeito. A mesma questão pode estar em vários cadernos.">
    <form method="POST" action="{{ route('notebooks.store') }}" class="qb-panel qb-inline-form">
        @csrf
        <input type="text" name="name" required maxlength="100" value="{{ old('name') }}" class="qb-input" placeholder="Nome do caderno. Ex.: Matemática — questões difíceis" aria-label="Nome do caderno">
        <button type="submit" class="qb-btn qb-btn-primary">Criar caderno</button>
    </form>

    @if ($notebooks->isEmpty())
        <p class="qb-panel qb-empty">Você ainda não tem cadernos. Crie um acima e adicione questões pelo botão "Cadernos" durante o <a class="qb-link" href="{{ route('questions.index') }}">treinamento</a>.</p>
    @else
        <ul class="qb-cards">
            @foreach ($notebooks as $notebook)
                <li class="qb-panel">
                    <a href="{{ route('notebooks.show', $notebook) }}" class="qb-subtitle">{{ $notebook->name }}</a>
                    <p class="qb-muted">{{ $notebook->questions_count }} questão(ões)</p>
                </li>
            @endforeach
        </ul>
    @endif
</x-question-page>
