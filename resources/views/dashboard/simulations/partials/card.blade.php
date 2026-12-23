@php
    $attempt = $simulation->attempts->first();
    $attempt?->setRelation('simulation', $simulation);
    $running = $attempt && ! $attempt->isFinished();
    $status = $running ? 'Em andamento' : ($attempt ? 'Concluído' : 'Não iniciado');
    $done = $simulation->attempts->filter->isFinished();
@endphp
<li class="qb-panel">
    <div class="qb-row-tags">
        <span class="qb-tag">{{ $status }}</span>
        @if ($simulation->isTeacher()) <span class="qb-tag">Professor</span> @endif
        @if ($simulation->trashed()) <span class="qb-tag">Encerrado</span> @endif
    </div>
    <a href="{{ route('simulations.show', $simulation) }}" class="qb-subtitle mt-2 block">{{ $simulation->title }}</a>
    <p class="qb-muted">
        {{ $simulation->questions_count }} questões · {{ $simulation->duration_minutes ? $simulation->duration_minutes.' min' : 'sem limite de tempo' }}
        · {{ $simulation->isTeacher() ? 'disponível desde' : 'criado em' }} {{ ($simulation->isTeacher() ? ($simulation->available_from ?? $simulation->created_at) : $simulation->created_at)->timezone('America/Sao_Paulo')->format('d/m/Y') }}
    </p>
    @if ($simulation->scheduled_for && ! $attempt)
        <p class="qb-muted">Previsto para {{ $simulation->scheduled_for->format('d/m/Y') }}</p>
    @endif
    @if ($done->isNotEmpty())
        <p class="mt-2">
            @if ($simulation->answersReleased())
                <strong>{{ $done->first()->percentage() }}%</strong> de aproveitamento
            @else
                Gabarito em {{ $simulation->answers_release_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}
            @endif
            <span class="qb-muted">· {{ $done->count() }} {{ $done->count() === 1 ? 'tentativa' : 'tentativas' }}</span>
        </p>
    @endif
    <div class="qb-actions mt-3">
        @if ($running)
            <a href="{{ route('simulations.run', $attempt) }}" class="qb-btn qb-btn-primary">Continuar</a>
        @elseif ($attempt)
            <a href="{{ route('simulations.result', $attempt) }}" class="qb-btn">Ver resultado</a>
        @else
            <form method="POST" action="{{ route('simulations.start', $simulation) }}">@csrf<button type="submit" class="qb-btn qb-btn-primary" @disabled($simulation->isTeacher() && ! $simulation->isOpen())>Iniciar</button></form>
        @endif
        @unless ($simulation->isTeacher())
            <form method="POST" action="{{ route('simulations.duplicate', $simulation) }}">@csrf<button type="submit" class="qb-btn">Duplicar</button></form>
            <form method="POST" action="{{ route('simulations.destroy', $simulation) }}" data-confirm="Excluir o simulado &quot;{{ $simulation->title }}&quot;?">@csrf @method('DELETE')<button type="submit" class="qb-btn qb-btn-danger">Excluir</button></form>
        @endunless
    </div>
</li>
