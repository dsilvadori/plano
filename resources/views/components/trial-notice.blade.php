@php
    $trialUser = auth()->user();
    $trial = $trialUser?->isStudent() ? $trialUser->courseTrial : null;
    $trialCourse = $trial?->course;
    $showExpired = $trial && $trialCourse && $trial->isExpired()
        && ! request()->routeIs('courses.show', 'courses.modules.index')
        && ! $trialUser->hasPaidAccessToCourse($trialCourse);
@endphp

@if (session('trial_welcome') && $trialUser && ! $trial)
    <div class="mb-6 rounded-2xl border border-sky-400/20 bg-sky-400/10 px-5 py-4 text-sm text-sky-100" role="status">
        <p class="font-semibold">Conta criada! Agora escolha um curso para testar.</p>
        <p class="mt-1">No curso que quiser, toque em <strong>Testar {{ \App\Models\CourseTrial::DURATION_DAYS }} dias grátis</strong>. Você pode testar um curso.</p>
    </div>
@endif

@if (session('trial_error') && ! request()->routeIs('courses.show', 'courses.modules.index'))
    <div class="mb-6 rounded-2xl border border-rose-400/30 bg-rose-400/10 px-5 py-4 text-sm text-rose-100" role="alert">
        {{ session('trial_error') }}
    </div>
@endif

@if ($showExpired)
    <div class="mb-6 rounded-2xl border border-amber-400/20 bg-amber-400/10 px-5 py-4 text-sm text-amber-100" role="status">
        <p class="font-semibold">Seu teste grátis terminou</p>
        <p class="mt-1">
            O teste de <a href="{{ route('courses.show', $trialCourse->slug) }}" class="font-semibold underline">{{ $trialCourse->name }}</a>
            acabou em {{ $trial->expires_at->timezone('America/Sao_Paulo')->format('d/m/Y') }}. Seu progresso continua salvo.
        </p>
        @if ($trialCourse->checkout_url)
            <a href="{{ $trialCourse->checkout_url }}" target="_blank" rel="noopener noreferrer" class="mt-3 inline-flex rounded-xl bg-amber-300 px-4 py-2 font-semibold text-slate-950">Fazer matrícula</a>
        @endif
    </div>
@endif
