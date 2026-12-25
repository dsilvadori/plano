{{-- Montado pelo questions.js a partir das opções em [data-qb-facets]. --}}
<div class="qb-field" data-ms="{{ $facet }}" data-ms-name="{{ $name }}" data-ms-selected='@json(array_map('strval', $selected))'
     @isset($parent) data-ms-parent="{{ $parent }}" @endisset>
    <span class="qb-label" id="ms-{{ $id ?? $facet }}">{{ $label }}</span>
</div>
