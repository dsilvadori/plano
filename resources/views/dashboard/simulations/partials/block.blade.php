@php
    $subject = (string) (((array) ($block['materia'] ?? []))[0] ?? '');
    $select = fn (string $key) => array_values((array) ($block[$key] ?? []));
@endphp
<div class="qb-block" data-qb-block>
    <label class="qb-field"><span class="qb-label">Matéria</span>
        <select name="blocks[{{ $index }}][materia]" class="qb-input" data-qb-block-subject>
            <option value="">Escolha</option>
            @foreach ($subjects as $option)
                <option value="{{ $option['value'] }}" @selected($subject === $option['value'])>{{ $option['label'] }}</option>
            @endforeach
        </select></label>
    <label class="qb-field"><span class="qb-label">Quantidade</span>
        <input type="number" min="1" max="200" name="blocks[{{ $index }}][quantity]" value="{{ $block['quantity'] ?? 10 }}" class="qb-input" data-qb-block-quantity></label>
    @foreach (['assunto' => 'Assuntos', 'banca' => 'Bancas', 'escolaridade' => 'Escolaridade', 'dificuldade' => 'Dificuldade'] as $facet => $label)
        @if (! empty($facets[$facet]))
            @include('dashboard.questions.partials.multi-select', ['facet' => $facet, 'name' => "blocks[{$index}][{$facet}][]", 'label' => $label, 'selected' => $select($facet), 'parent' => $facet === 'assunto' ? 'materia' : null, 'id' => $facet.'-'.$index])
        @endif
    @endforeach
    <div class="qb-block-end">
        <span class="qb-muted" data-qb-block-count></span>
        <button type="button" class="qb-link" data-qb-remove-block>Remover</button>
    </div>
</div>
