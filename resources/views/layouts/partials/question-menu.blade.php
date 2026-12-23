@php $questionMenuOpen = \App\Support\QuestionMenu::isOpen(); @endphp
<a href="{{ route('questions.index') }}" class="nav-pill {{ $questionMenuOpen ? 'nav-pill-active' : '' }}">Banco de questões</a>
@if ($questionMenuOpen)
    <div class="ml-4 space-y-1 border-l border-white/10 pl-2">
        @foreach (\App\Support\QuestionMenu::items() as $item)
            <a href="{{ route($item['route']) }}" @if ($item['active']) aria-current="page" @endif
               class="nav-pill !py-2 {{ $item['active'] ? 'font-semibold text-white' : '' }}">{{ $item['label'] }}</a>
        @endforeach
    </div>
@endif
