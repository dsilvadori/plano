@props(['title', 'subtitle' => null])

<x-app-layout>
    <x-question-tabs />

    <div class="qb qb-page">
        <div class="qb-heading">
            <div class="min-w-0">
                <h1 class="qb-title">{{ $title }}</h1>
                @if ($subtitle)
                    <p class="qb-muted mt-1">{{ $subtitle }}</p>
                @endif
            </div>
            @isset($actions)
                <div class="qb-actions">{{ $actions }}</div>
            @endisset
        </div>

        @if (session('status'))
            <p class="qb-alert qb-alert-good" role="status">{{ session('status') }}</p>
        @endif

        @if ($errors->any())
            <div class="qb-alert qb-alert-bad" role="alert">
                @foreach (collect($errors->all())->unique() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        {{ $slot }}
    </div>
</x-app-layout>
