<x-question-page title="Simulados dos professores" subtitle="Provas preparadas pela equipe para os seus cursos.">
    @if ($simulations->isEmpty())
        <p class="qb-panel qb-empty">Nenhum simulado disponível para os seus cursos no momento. Enquanto isso, <a class="qb-link" href="{{ route('simulations.create') }}">crie o seu</a>.</p>
    @else
        <ul class="qb-cards">
            @foreach ($simulations as $simulation)
                @include('dashboard.simulations.partials.card')
            @endforeach
        </ul>
        {{ $simulations->links('dashboard.questions.partials.pagination') }}
    @endif
</x-question-page>
