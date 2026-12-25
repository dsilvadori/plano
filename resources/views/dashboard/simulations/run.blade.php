<x-app-layout>
    <div class="qb qb-exam" data-qb-exam
         data-save-url="{{ route('simulations.save', $attempt) }}"
         data-pause-url="{{ route('simulations.pause', $attempt) }}"
         data-remaining="{{ $attempt->remainingSeconds() ?? '' }}"
         data-used="{{ $attempt->usedSeconds() }}">
        <div class="qb-exam-bar">
            <div class="min-w-0">
                <h1 class="qb-subtitle truncate">{{ $attempt->simulation->title }}</h1>
                <p class="qb-muted"><span data-qb-answered>0</span> de {{ $items->count() }} respondidas · <span data-qb-save-status aria-live="polite">Salvo</span></p>
            </div>
            <p class="qb-clock" role="timer" aria-label="{{ $attempt->duration_minutes ? 'Tempo restante' : 'Tempo decorrido' }}" data-qb-clock>--:--</p>
            <div class="qb-actions">
                <form method="POST" action="{{ route('simulations.pause', $attempt) }}" data-qb-leave>@csrf<button type="submit" class="qb-btn">{{ $attempt->can_pause ? 'Pausar e sair' : 'Sair' }}</button></form>
                <form method="POST" action="{{ route('simulations.finish', $attempt) }}" data-qb-finish>@csrf<button type="submit" class="qb-btn qb-btn-primary">Finalizar</button></form>
            </div>
        </div>

        <div class="qb-exam-body">
            <div>
                @foreach ($items as $item)
                    @php $content = $item->version->content; @endphp
                    <article class="qb-panel" data-qb-item="{{ $item->id }}" data-seconds="{{ $item->seconds }}" @if (! $loop->first) hidden @endif>
                        <div class="qb-row-meta">
                            <strong>Questão {{ $item->position }}</strong> {{ $item->question->subjectTerm?->name }}
                            @if (config('questions.show_exam_board') && $item->question->boardTerm)
                                <span class="qb-muted">{{ collect([$item->question->boardTerm->name, $item->question->effective_year])->filter()->implode(' · ') }}</span>
                            @endif
                        </div>
                        @include('dashboard.questions.partials.content')
                        <fieldset class="qb-options">
                            <legend class="sr-only">Alternativas da questão {{ $item->position }}</legend>
                            @foreach ($item->version->options() as $option)
                                <div class="qb-option"><label>
                                    <input type="radio" name="item-{{ $item->id }}" value="{{ $option['label'] }}" @checked($item->answer_label === $option['label'])>
                                    <span class="qb-letter">{{ mb_strtoupper($option['label']) }}</span>
                                    <span class="qb-option-text question-rich-text">{{ \App\Support\QuestionTextRenderer::renderInline($option['text']) }}</span>
                                </label></div>
                            @endforeach
                        </fieldset>
                        <div class="qb-footer">
                            <div class="qb-actions">
                                <button type="button" class="qb-btn" data-qb-mark aria-pressed="{{ $item->is_marked ? 'true' : 'false' }}">Marcar para revisão</button>
                                <button type="button" class="qb-btn" data-qb-clear>Limpar resposta</button>
                            </div>
                            <div class="qb-actions">
                                <button type="button" class="qb-btn" data-qb-go="-1" @disabled($loop->first)>Anterior</button>
                                <button type="button" class="qb-btn qb-btn-primary" data-qb-go="1" @disabled($loop->last)>Próxima</button>
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>

            <details class="qb-panel qb-exam-map" open>
                <summary class="qb-subtitle">Questões</summary>
                <div class="qb-map">
                    @foreach ($items as $item)
                        <button type="button" data-qb-jump="{{ $loop->index }}">{{ $item->position }}</button>
                    @endforeach
                </div>
                <p class="qb-muted mt-3">Preenchida: respondida. Com ponto: marcada para revisão.</p>
            </details>
        </div>
    </div>
</x-app-layout>
