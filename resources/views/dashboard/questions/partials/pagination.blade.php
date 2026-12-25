@if ($paginator->hasPages())
    <div class="qb-pagination" role="navigation" aria-label="Páginas">
        @if ($paginator->onFirstPage())
            <span class="qb-btn" aria-disabled="true">Anterior</span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="qb-btn">Anterior</a>
        @endif
        <span class="qb-muted">Página {{ number_format($paginator->currentPage(), 0, ',', '.') }} de {{ number_format($paginator->lastPage(), 0, ',', '.') }}</span>
        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="qb-btn">Próxima</a>
        @else
            <span class="qb-btn" aria-disabled="true">Próxima</span>
        @endif
    </div>
@endif
