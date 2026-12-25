@php
    use App\Models\QuestionReport;
    $query = $filters->toQuery();
    $showBoard = (bool) config('questions.show_exam_board');
    $details = collect([
        'Banca' => $showBoard ? $question->boardTerm?->name : null,
        'Ano' => $question->effective_year,
        'Órgão' => $question->institutionTerm?->name,
        'Cargo' => $question->positionTerm?->name,
        'Concurso' => $question->examTerm?->name,
        'Dificuldade' => \App\Services\Questions\QuestionIndexer::DIFFICULTIES[$question->difficulty] ?? null,
    ])->filter();
@endphp

<x-question-page title="Treinamento de questões">
    <x-slot name="actions">
        <a href="{{ route('questions.index', $query) }}" class="qb-btn">Alterar filtros</a>
    </x-slot>

    @if ($trialQuestionsLeft !== null)
        <div class="qb-alert" data-qb-trial>
            <p data-qb-trial-message>
                @if ($trialQuestionsLeft > 0)
                    Teste grátis: hoje você ainda pode responder <strong>{{ $trialQuestionsLeft }}</strong> questão(ões) nova(s).
                @else
                    {{ app(\App\Services\TrialUsageLimiter::class)->questionLimitMessage() }}
                @endif
            </p>
            <x-trial-upgrade-actions class="mt-3" />
        </div>
    @endif

    <div class="qb-solve-bar">
        <p>
            <strong>Questão {{ number_format(min($position, max(1, $total)), 0, ',', '.') }}</strong>
            <span class="qb-muted">de {{ number_format($total, 0, ',', '.') }}{{ $summary !== [] ? ' · '.implode(' · ', $summary) : '' }}</span>
        </p>
        <div class="qb-actions">
            @if ($previousId)
                <a href="{{ route('questions.solve', [$previousId] + $query) }}" rel="prev" class="qb-btn">Anterior</a>
            @else
                <span class="qb-btn" aria-disabled="true">Anterior</span>
            @endif
            @if ($nextId)
                <a href="{{ route('questions.solve', [$nextId] + $query) }}" rel="next" class="qb-btn">Próxima</a>
            @else
                <span class="qb-btn" aria-disabled="true">Próxima</span>
            @endif
        </div>
    </div>

    <article class="qb-panel" data-qb-question="{{ $question->id }}"
             data-state-url="{{ route('questions.state', $question) }}">
        <div class="qb-row-meta">
            <strong>#{{ $question->id }}</strong>
            {{ collect([$question->subjectTerm?->name, $question->topicTerm?->name, $question->subtopic])->filter()->implode(' › ') }}
            @if ($question->origin === 'authored') <span class="qb-tag">Inédita</span> @endif
            @if ($question->is_annulled) <span class="qb-tag">Anulada</span> @endif
            @if ($question->is_outdated) <span class="qb-tag">Desatualizada</span> @endif
        </div>
        @if ($details->isNotEmpty())
            <dl class="qb-details">
                @foreach ($details as $label => $value)
                    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
                @endforeach
            </dl>
        @endif

        @include('dashboard.questions.partials.content', ['content' => $question->versionContent()])

        <form method="POST" action="{{ route('questions.answer', $question) }}" data-qb-answer-form>
            @csrf
            <fieldset class="qb-options">
                <legend class="sr-only">Alternativas</legend>
                @foreach ($question->options as $option)
                    <div class="qb-option" data-option="{{ $option->id }}">
                        <label>
                            <input type="radio" name="question_option_id" value="{{ $option->id }}" required>
                            <span class="qb-letter">{{ mb_strtoupper($option->label) }}</span>
                            <span class="qb-option-text question-rich-text">{{ \App\Support\QuestionTextRenderer::renderInline($option->text) }}</span>
                            <span class="qb-option-result" data-option-result></span>
                        </label>
                        <div class="qb-option-comment question-rich-text" data-option-comment hidden></div>
                    </div>
                @endforeach
            </fieldset>
            <div class="qb-actions mt-4">
                <button type="submit" class="qb-btn qb-btn-primary">Responder</button>
                <button type="button" class="qb-btn" data-qb-retry hidden>Responder de novo</button>
                @if ($nextId)
                    <a href="{{ route('questions.solve', [$nextId] + $query) }}" class="qb-btn qb-btn-primary" data-qb-next hidden>Próxima questão</a>
                @endif
            </div>
        </form>

        <div data-qb-feedback hidden aria-live="polite" class="qb-feedback">
            <p data-qb-verdict class="qb-verdict"></p>
            <h2 class="qb-subtitle">Comentário</h2>
            <div data-qb-commentary class="question-rich-text question-commentary"></div>
            <div data-qb-teacher hidden>
                <h2 class="qb-subtitle mt-4">Comentário do professor</h2>
                <div data-qb-teacher-text class="question-rich-text question-commentary"></div>
            </div>
            @if ($question->bank->lessons->isNotEmpty())
                <p class="mt-4"><span class="qb-muted">Aula relacionada:</span>
                    @foreach ($question->bank->lessons->take(3) as $lesson)
                        <a class="qb-link" href="{{ route('courses.search', ['q' => $lesson->title]) }}">{{ $lesson->title }}</a>{{ $loop->last ? '' : ',' }}
                    @endforeach
                </p>
            @endif
        </div>

        <div class="qb-tools">
            <button type="button" class="qb-btn" data-qb-toggle="is_favorite" aria-pressed="{{ $state->is_favorite ? 'true' : 'false' }}">★ Favorita</button>
            <button type="button" class="qb-btn" data-qb-toggle="is_marked" aria-pressed="{{ $state->is_marked ? 'true' : 'false' }}">Marcar para revisão</button>

            <details class="qb-tool">
                <summary class="qb-btn">Cadernos</summary>
                <div class="qb-pop" data-qb-notebooks data-store-url="{{ route('notebooks.store') }}" data-toggle-url="{{ route('notebooks.toggle', ['NOTEBOOK', $question]) }}">
                    <div data-qb-notebook-list>
                        @foreach ($notebooks as $notebook)
                            <label class="qb-pop-check"><input type="checkbox" value="{{ $notebook->id }}" @checked($notebook->has_question)> {{ $notebook->name }}</label>
                        @endforeach
                    </div>
                    <form class="qb-inline-form" data-qb-notebook-new>
                        <input type="text" name="name" required maxlength="100" class="qb-input" placeholder="Novo caderno" aria-label="Nome do novo caderno">
                        <button type="submit" class="qb-btn">Criar</button>
                    </form>
                </div>
            </details>

            <details class="qb-tool" @if (filled($state->note)) open @endif>
                <summary class="qb-btn">Anotação</summary>
                <div class="qb-pop qb-pop-wide">
                    <label class="qb-label" for="qb-note">Só você vê esta anotação</label>
                    <textarea id="qb-note" rows="4" maxlength="5000" class="qb-input" data-qb-note>{{ $state->note }}</textarea>
                    <p class="qb-muted" data-qb-note-status aria-live="polite">Salva automaticamente.</p>
                </div>
            </details>

            <details class="qb-tool">
                <summary class="qb-btn">Reportar erro</summary>
                <form class="qb-pop qb-pop-wide" action="{{ route('questions.report', $question) }}" data-qb-report>
                    <label class="qb-label" for="qb-reason">O que está errado?</label>
                    <select id="qb-reason" name="reason" class="qb-input">
                        @foreach (QuestionReport::REASONS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <textarea name="message" rows="3" maxlength="2000" class="qb-input mt-2" placeholder="Explique em poucas palavras (opcional)" aria-label="Detalhes"></textarea>
                    <button type="submit" class="qb-btn qb-btn-primary mt-2">Enviar</button>
                    <p class="qb-muted" data-qb-report-status aria-live="polite"></p>
                </form>
            </details>
        </div>

        @if ($attempts->isNotEmpty())
            <details class="qb-history">
                <summary>Seu histórico nesta questão ({{ $state->attempts_count }} {{ $state->attempts_count == 1 ? 'tentativa' : 'tentativas' }})</summary>
                <ul>
                    @foreach ($attempts as $attempt)
                        <li>{{ $attempt->answered_at?->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }} · {{ $attempt->is_correct === null ? 'Anulada' : ($attempt->is_correct ? '✓ Acertei' : '✕ Errei') }} · {{ $attempt->source === 'simulation' ? 'Simulado' : 'Treinamento' }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    </article>
</x-question-page>
