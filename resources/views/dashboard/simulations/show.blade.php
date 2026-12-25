@php
    $running = $attempts->first(fn ($attempt) => ! $attempt->isFinished());
    $time = fn (int $seconds) => sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
@endphp
<x-question-page :title="$simulation->title" :subtitle="$simulation->target_exam">
    <section class="qb-panel">
        @if ($simulation->description)
            <p class="mb-4 whitespace-pre-line">{{ $simulation->description }}</p>
        @endif
        <dl class="qb-details">
            <div><dt>Questões</dt><dd>{{ $simulation->questions_count }}</dd></div>
            <div><dt>Tempo</dt><dd>{{ $simulation->duration_minutes ? $simulation->duration_minutes.' minutos' : 'Sem limite' }}</dd></div>
            @if ($simulation->duration_minutes)
                <div><dt>Ao sair</dt><dd>{{ $simulation->can_pause ? 'O cronômetro pausa' : 'O cronômetro continua' }}</dd></div>
            @endif
            @if ($simulation->available_until)
                <div><dt>Disponível até</dt><dd>{{ $simulation->available_until->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</dd></div>
            @endif
            @if ($simulation->answers_release_at)
                <div><dt>Gabarito</dt><dd>{{ $simulation->answers_release_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</dd></div>
            @endif
        </dl>
        <p class="qb-muted mt-3">{{ $subjects->map(fn ($count, $name) => "{$name} ({$count})")->implode(' · ') }}</p>

        <div class="qb-actions mt-5">
            @if ($running)
                <a href="{{ route('simulations.run', $running) }}" class="qb-btn qb-btn-primary">Continuar prova</a>
            @else
                <form method="POST" action="{{ route('simulations.start', $simulation) }}">@csrf
                    <button type="submit" class="qb-btn qb-btn-primary" @disabled($simulation->isTeacher() && ! $simulation->isOpen())>{{ $attempts->isEmpty() ? 'Iniciar simulado' : 'Refazer simulado' }}</button>
                </form>
            @endif
            <a href="{{ route('simulations.create', ['semelhante' => $simulation->id]) }}" class="qb-btn">Criar semelhante</a>
            @unless ($simulation->isTeacher())
                <form method="POST" action="{{ route('simulations.duplicate', $simulation) }}">@csrf<button type="submit" class="qb-btn">Duplicar</button></form>
                <form method="POST" action="{{ route('simulations.destroy', $simulation) }}" data-confirm="Excluir este simulado?">@csrf @method('DELETE')<button type="submit" class="qb-btn qb-btn-danger">Excluir</button></form>
            @endunless
        </div>
    </section>

    @if ($attempts->isNotEmpty())
        <section class="qb-panel overflow-x-auto">
            <h2 class="qb-subtitle">Tentativas</h2>
            <table class="qb-table">
                <thead><tr><th>Nº</th><th>Início</th><th>Tempo usado</th><th>Aproveitamento</th><th></th></tr></thead>
                <tbody>
                    @foreach ($attempts as $attempt)
                        <tr>
                            <td>{{ $attempt->number }}</td>
                            <td>{{ $attempt->started_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</td>
                            <td>{{ $time($attempt->usedSeconds()) }}</td>
                            <td>{{ ! $attempt->isFinished() ? 'Em andamento' : ($simulation->answersReleased() ? $attempt->percentage().'%' : 'Aguardando gabarito') }}</td>
                            <td><a class="qb-link" href="{{ route($attempt->isFinished() ? 'simulations.result' : 'simulations.run', $attempt) }}">{{ $attempt->isFinished() ? 'Resultado' : 'Continuar' }}</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif
</x-question-page>
