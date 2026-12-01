@props(['profile', 'size' => 'h-12 w-12 text-base'])

<span {{ $attributes->merge(['class' => "inline-flex shrink-0 items-center justify-center overflow-hidden rounded-full border border-white/10 bg-sky-400/10 font-semibold text-sky-100 $size"]) }}>
    @if ($profile->avatarUrl())
        <img src="{{ $profile->avatarUrl() }}" alt="{{ $profile->displayName() }}" class="h-full w-full object-cover" loading="lazy">
    @else
        <span aria-hidden="true">{{ $profile->initials() }}</span>
    @endif
</span>
