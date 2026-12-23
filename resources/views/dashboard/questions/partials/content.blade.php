{{-- Enunciado a partir do conteúdo versionado (QuestionVersion::content / Question::versionContent()). --}}
@php $images = $content['images'] ?? []; @endphp
@if (filled($content['support_text'] ?? null))
    <div class="qb-support question-rich-text">{{ \App\Support\QuestionTextRenderer::render($content['support_text']) }}</div>
@endif
@foreach (['before_statement', 'statement', 'after_statement'] as $part)
    @if ($part === 'statement')
        <div class="qb-statement question-rich-text">{{ \App\Support\QuestionTextRenderer::render($content['statement']) }}</div>
    @elseif (($content['image_position'] ?? 'after_statement') === $part)
        @foreach ($images as $image)
            <img src="{{ $image }}" alt="{{ ($content['image_description'] ?? null) ?: 'Imagem da questão' }}" class="question-image my-4" loading="lazy">
        @endforeach
        @if (filled($content['image_description'] ?? null))
            <p class="qb-muted">{{ $content['image_description'] }}</p>
        @endif
    @endif
@endforeach
