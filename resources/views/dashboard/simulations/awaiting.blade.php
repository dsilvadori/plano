<x-question-page :title="$attempt->simulation->title" subtitle="Prova entregue">
    <section class="qb-panel">
        <p>Você respondeu <strong>{{ $attempt->total - $attempt->blank }}</strong> de {{ $attempt->total }} questões.</p>
        <p class="mt-2">O gabarito, os comentários e o seu resultado serão liberados em <strong>{{ $attempt->simulation->answers_release_at->timezone('America/Sao_Paulo')->format('d/m/Y \à\s H:i') }}</strong>.</p>
        <a href="{{ route('simulations.index') }}" class="qb-btn mt-4">Meus simulados</a>
    </section>
</x-question-page>
