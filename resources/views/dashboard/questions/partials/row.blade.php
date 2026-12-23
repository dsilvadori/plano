@php
    $state = $question->states->first();
    $meta = collect([
        config('questions.show_exam_board') ? $question->boardTerm?->name : null,
        $question->effective_year,
        $question->institutionTerm?->name,
    ])->filter();
@endphp
<li class="qb-row">
    <a href="{{ $url }}" class="qb-row-link">
        <span class="qb-row-meta">
            <strong>#{{ $question->id }}</strong>
            {{ collect([$question->subjectTerm?->name, $question->topicTerm?->name])->filter()->implode(' › ') }}
            @if ($meta->isNotEmpty()) <span class="qb-muted">{{ $meta->implode(' · ') }}</span> @endif
        </span>
        <span class="qb-row-text">{{ \Illuminate\Support\Str::limit(\App\Support\QuestionTextRenderer::toExcerpt($question->statement), 180) }}</span>
    </a>
    <span class="qb-row-tags">
        @if ($question->is_annulled) <span class="qb-tag">Anulada</span> @endif
        @if ($question->is_outdated) <span class="qb-tag">Desatualizada</span> @endif
        @if ($state?->is_favorite) <span class="qb-tag">★ Favorita</span> @endif
        @if ($state?->is_marked) <span class="qb-tag">Revisar</span> @endif
        @if ($state?->last_is_correct !== null)
            <span @class(['qb-tag', 'qb-tag-good' => $state->last_is_correct, 'qb-tag-bad' => ! $state->last_is_correct])>{{ $state->last_is_correct ? '✓ Acertei' : '✕ Errei' }}</span>
        @endif
        {{ $slot ?? '' }}
    </span>
</li>
