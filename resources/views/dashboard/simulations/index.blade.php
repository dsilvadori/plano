<x-question-page title="Meus simulados" subtitle="Tudo o que você criou ou realizou.">
    <x-slot name="actions">
        <a href="{{ route('simulations.create') }}" class="qb-btn qb-btn-primary">Criar simulado</a>
    </x-slot>
    @if ($simulations->isEmpty())
        <p class="qb-panel qb-empty">Você ainda não tem simulados. <a class="qb-link" href="{{ route('simulations.create') }}">Crie o primeiro</a> ou veja os <a class="qb-link" href="{{ route('simulations.teachers') }}">simulados dos professores</a>.</p>
    @else
        <ul class="qb-cards">
            @foreach ($simulations as $simulation)
                @include('dashboard.simulations.partials.card')
            @endforeach
        </ul>
        {{ $simulations->links('dashboard.questions.partials.pagination') }}
    @endif
</x-question-page>
