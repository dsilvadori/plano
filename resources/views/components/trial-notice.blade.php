@php
    $trialUser = auth()->user();
    $trial = $trialUser?->isStudent() ? $trialUser->courseTrial : null;
    $onCoursePage = request()->routeIs('courses.show', 'courses.modules.index');
    $noticeCourse = $trial?->course;

    // Teste ativo de quem ainda não comprou nada: recebe os avisos de limite e de fim do teste.
    $limiter = app(\App\Services\TrialUsageLimiter::class);
    $upsellTrial = $trial && ! $onCoursePage ? $limiter->accountTrial($trialUser) : null;
    $lessonsLeft = $upsellTrial ? $limiter->lessonsLeftToday($upsellTrial) : null;
    $lessonLimitReached = $lessonsLeft === 0;
    $endingSoon = $upsellTrial && $upsellTrial->daysLeft() <= config('trial.ending_soon_days');

    $showExpired = $trial && $trial->isExpired() && ! $onCoursePage
        && ! $trialUser->availableCoursesQuery(includeTrial: false)->exists();
@endphp

@if (session('trial_welcome') && $trialUser && ! $trial)
    <div class="mb-6 rounded-2xl border border-sky-400/20 bg-sky-400/10 px-5 py-4 text-sm text-sky-100" role="status">
        <p class="font-semibold">Conta criada! Agora escolha um curso para testar.</p>
        <p class="mt-1">No curso que quiser, toque em <strong>Testar {{ \App\Models\CourseTrial::DURATION_DAYS }} dias grátis</strong>. Você pode testar um curso.</p>
    </div>
@endif

@if (session('trial_error') && ! $onCoursePage)
    <div class="mb-6 rounded-2xl border border-rose-400/30 bg-rose-400/10 px-5 py-4 text-sm text-rose-100" role="alert">
        {{ session('trial_error') }}
    </div>
@endif

@if ($lessonLimitReached || $endingSoon)
    <div class="mb-6 rounded-2xl border border-amber-400/30 bg-amber-400/10 px-5 py-4 text-sm text-amber-100" role="status" data-trial-urgency>
        @if ($lessonLimitReached)
            <p class="font-semibold text-white">Você já abriu as {{ config('trial.lessons_per_day') }} aulas de hoje do teste grátis.</p>
            <p class="mt-1">As aulas que você já abriu continuam liberadas e amanhã novas aulas são liberadas.
                @if ($endingSoon)
                    Mas atenção: seu teste acaba em {{ $upsellTrial->daysLeft() }} dia(s), em {{ $upsellTrial->expires_at->timezone(config('trial.timezone'))->format('d/m \à\s H:i') }}.
                @endif
                Não quer esperar? Libere o acesso completo agora e estude sem limite.
            </p>
        @else
            <p class="font-semibold text-white">Seu teste grátis está acabando: falta(m) {{ $upsellTrial->daysLeft() }} dia(s).</p>
            <p class="mt-1">O teste termina em {{ $upsellTrial->expires_at->timezone(config('trial.timezone'))->format('d/m/Y \à\s H:i') }}. Libere o acesso completo agora para não parar seus estudos. Seu progresso continua salvo.</p>
        @endif
        <x-trial-upgrade-actions :course="$noticeCourse" class="mt-4" />
    </div>
@endif

@if ($showExpired)
    <div class="mb-6 rounded-2xl border border-amber-400/20 bg-amber-400/10 px-5 py-4 text-sm text-amber-100" role="status">
        <p class="font-semibold">Seu teste grátis terminou</p>
        <p class="mt-1">
            O teste de {{ $noticeCourse?->name }} acabou em {{ $trial->expires_at->timezone(config('trial.timezone'))->format('d/m/Y') }}. Seu progresso continua salvo.
            Libere o acesso completo para continuar de onde parou.
        </p>
        <x-trial-upgrade-actions :course="$noticeCourse" class="mt-3" />
    </div>
@endif
