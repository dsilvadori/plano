<div class="qb qb-tabs" role="navigation" aria-label="Banco de questões">
    @foreach (\App\Support\QuestionMenu::items() as $item)
        <a href="{{ route($item['route']) }}" @if ($item['active']) aria-current="page" @endif class="qb-tab">{{ $item['label'] }}</a>
    @endforeach
</div>
