@php
    use App\Support\QuestionTextRenderer;
    $used = $attempt->elapsed_seconds;
    $tiles = [
        'Aproveitamento' => $attempt->percentage().'%',
        'Questões' => $attempt->total,
        'Acertos' => $attempt->correct,
        'Erros' => $attempt->wrong,
        'Em branco' => $attempt->blank,
        'Tempo utilizado' => sprintf('%d:%02d:%02d', intdiv($used, 3600), intdiv($used % 3600, 60), $used % 60),
    ];
    $tabs = ['todas' => "Todas ({$attempt->total})", 'erros' => "Erros ({$attempt->wrong})", 'brancos' => "Em branco ({$attempt->blank})", 'acertos' => "Acertos ({$attempt->correct})"];
@endphp
<x-question-page :title="'Resultado: '.$attempt->simulation->title" :subtitle="'Tentativa '.$attempt->number.' · '.$attempt->finished_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i')">
    <dl class="qb-tiles">
        @foreach ($tiles as $label => $value)
            <div class="qb-panel"><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
        @endforeach
    </dl>

    <section class="qb-panel">
        <div class="qb-actions">
            @if ($canRepeat)
                <form method="POST" action="{{ route('simulations.start', $attempt->simulation_id) }}">@csrf<button type="submit" class="qb-btn qb-btn-primary">Refazer simulado</button></form>
            @endif
            @if ($attempt->wrong > 0)
                <form method="POST" action="{{ route('simulations.derive', $attempt) }}">@csrf<input type="hidden" name="only" value="wrong"><button type="submit" class="qb-btn">Resolver somente as erradas</button></form>
            @endif
            @if ($attempt->blank > 0)
                <a href="{{ route('simulations.result', [$attempt, 'ver' => 'brancos']) }}#gabarito" class="qb-btn">Revisar em branco</a>
                <form method="POST" action="{{ route('simulations.derive', $attempt) }}">@csrf<input type="hidden" name="only" value="blank"><button type="submit" class="qb-btn">Resolver as em branco</button></form>
            @endif
            @if ($canRepeat)
                <a href="{{ route('simulations.create', ['semelhante' => $attempt->simulation_id]) }}" class="qb-btn">Criar semelhante</a>
            @endif
        </div>
        @if ($attempt->wrong > 0)
            <form method="POST" action="{{ route('simulations.notebook', $attempt) }}" class="qb-inline-form mt-4">
                @csrf
                @if ($notebooks->isNotEmpty())
                    <select name="notebook_id" class="qb-input" aria-label="Caderno">
                        <option value="">Novo caderno</option>
                        @foreach ($notebooks as $notebook)
                            <option value="{{ $notebook->id }}">{{ $notebook->name }}</option>
                        @endforeach
                    </select>
                @endif
                <input type="text" name="name" maxlength="100" class="qb-input" value="Questões que errei" aria-label="Nome do novo caderno">
                <button type="submit" class="qb-btn">Adicionar erradas ao caderno</button>
            </form>
        @endif
    </section>

    <div class="qb-columns">
        @include('dashboard.questions.partials.accuracy', ['title' => 'Desempenho por matéria', 'rows' => $subjects])
        @include('dashboard.questions.partials.accuracy', ['title' => 'Desempenho por assunto', 'rows' => $topics])
    </div>

    <section id="gabarito" class="qb-stack">
        <div class="qb-chips">
            @foreach ($tabs as $key => $label)
                <a href="{{ route('simulations.result', [$attempt] + ($key === 'todas' ? [] : ['ver' => $key])) }}#gabarito" class="qb-chip" @if ($show === $key) aria-current="true" @endif><span>{{ $label }}</span></a>
            @endforeach
        </div>

        @forelse ($items as $item)
            @php
                $content = $item->version->content;
                $correct = $item->version->correctLabel();
                $question = $item->question;
                // O comentário pode ter sido escrito depois da prova; só vale se o gabarito continua o mesmo.
                $current = $question->correctOptionLabel() === $correct ? $question : null;
                $commentary = ($content['commentary'] ?? null) ?: $current?->commentary;
                $teacher = ($content['teacher_commentary'] ?? null) ?: $current?->teacher_commentary;
            @endphp
            <article class="qb-panel">
                <div class="qb-row-meta">
                    <strong>Questão {{ $item->position }}</strong> <span class="qb-muted">#{{ $item->question_id }}</span>
                    {{ collect([$question->subjectTerm?->name, $question->topicTerm?->name])->filter()->implode(' › ') }}
                    @if ($item->answer_label === null)
                        <span class="qb-tag">Em branco</span>
                    @else
                        <span @class(['qb-tag', 'qb-tag-good' => $item->is_correct, 'qb-tag-bad' => ! $item->is_correct])>{{ $item->is_correct ? '✓ Acertou' : '✕ Errou' }}</span>
                    @endif
                </div>
                @include('dashboard.questions.partials.content')
                <div class="qb-options">
                    @foreach ($item->version->options() as $option)
                        @php $isCorrect = $option['label'] === $correct; $isChosen = $option['label'] === $item->answer_label; @endphp
                        <div @class(['qb-option', 'is-correct' => $isCorrect, 'is-wrong' => $isChosen && ! $isCorrect])>
                            <div class="qb-option-static">
                                <span class="qb-letter">{{ mb_strtoupper($option['label']) }}</span>
                                <span class="qb-option-text question-rich-text">{{ QuestionTextRenderer::renderInline($option['text']) }}</span>
                                <span class="qb-option-result">{{ collect([$isCorrect ? '✓ Correta' : null, $isChosen ? 'Sua resposta' : null])->filter()->implode(' · ') }}</span>
                            </div>
                            @if (filled($option['commentary'] ?? null))
                                <div class="qb-option-comment question-rich-text">{{ QuestionTextRenderer::renderInline($option['commentary']) }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
                @if (filled($commentary) || filled($teacher))
                    <details class="qb-history">
                        <summary>Ver comentário</summary>
                        @if (filled($commentary))
                            <div class="question-rich-text question-commentary mt-2">{{ QuestionTextRenderer::renderCommentary($commentary) }}</div>
                        @endif
                        @if (filled($teacher))
                            <p class="qb-label mt-4">Comentário do professor</p>
                            <div class="question-rich-text question-commentary">{{ QuestionTextRenderer::renderCommentary($teacher) }}</div>
                        @endif
                    </details>
                @endif
            </article>
        @empty
            <p class="qb-panel qb-empty">Nenhuma questão aqui.</p>
        @endforelse
    </section>
</x-question-page>
