{{-- Campos compartilhados pelo treinamento e pelo simulado rápido. $prefix: '' ou 'filters'. --}}
@php
    use App\Services\Questions\QuestionFilters;
    $prefix ??= '';
    $field = fn (string $key) => $prefix === '' ? $key.'[]' : "{$prefix}[{$key}][]";
    $visible = collect(QuestionFilters::LABELS)->filter(fn ($label, $key) => ! empty($facets[$key]));
    $parents = ['assunto' => 'materia', 'subassunto' => 'assunto'];
@endphp

<div class="qb-grid">
    @foreach ($visible->only(QuestionFilters::SIMPLE) as $key => $label)
        @include('dashboard.questions.partials.multi-select', ['facet' => $key, 'name' => $field($key), 'label' => $label, 'selected' => $filters->get($key), 'parent' => $parents[$key] ?? null])
    @endforeach
</div>

<details class="qb-advanced" @if ($filters->usesAdvanced()) open @endif>
    <summary>
        <span class="qb-advanced-closed">Mostrar filtros avançados</span>
        <span class="qb-advanced-open">Mostrar filtro simples</span>
    </summary>
    <div class="qb-grid">
        @foreach ($visible->except(QuestionFilters::SIMPLE) as $key => $label)
            @include('dashboard.questions.partials.multi-select', ['facet' => $key, 'name' => $field($key), 'label' => $label, 'selected' => $filters->get($key), 'parent' => $parents[$key] ?? null])
        @endforeach
    </div>
    <fieldset class="qb-checks">
        <legend>Excluir questões</legend>
        {{-- Vazio: diferencia "nada excluído" do padrão (anuladas e desatualizadas fora). --}}
        <input type="hidden" name="{{ $field('excluir') }}" value="">
        @foreach (QuestionFilters::EXCLUDES as $value => $label)
            <label><input type="checkbox" name="{{ $field('excluir') }}" value="{{ $value }}" @checked(in_array($value, $filters->get('excluir'), true)) @disabled($prefix !== '' && $value === 'anuladas')> {{ $label }}</label>
        @endforeach
    </fieldset>
    <fieldset class="qb-checks">
        <legend>Somente questões com</legend>
        @foreach (QuestionFilters::REQUIRES as $value => $label)
            <label><input type="checkbox" name="{{ $field('com') }}" value="{{ $value }}" @checked(in_array($value, $filters->get('com'), true))> {{ $label }}</label>
        @endforeach
    </fieldset>
</details>
