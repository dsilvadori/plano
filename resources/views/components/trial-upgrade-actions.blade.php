@props(['course' => null])

{{-- Botões para quem está no teste liberar o acesso completo: checkout do curso atual
     (ou do curso em que o teste começou) e a assinatura Premium anual (todos os cursos). --}}
@php
    $upgradeCourse = $course ?? auth()->user()?->courseTrial?->course;
    $courseCheckoutUrl = $upgradeCourse?->checkout_url;
    $premiumCheckoutUrl = config('trial.premium_checkout_url');
@endphp

@if ($courseCheckoutUrl || $premiumCheckoutUrl)
    <div {{ $attributes->merge(['class' => 'flex flex-wrap gap-3']) }} data-trial-upgrade>
        @if ($premiumCheckoutUrl)
            <a href="{{ $premiumCheckoutUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex flex-col rounded-2xl bg-amber-300 px-5 py-3 text-sm font-semibold text-slate-950 shadow-lg shadow-amber-400/20" data-trial-upgrade-premium>
                <span>Assinar Premium anual</span>
                <span class="text-xs font-medium text-slate-800">Acesso completo a todos os cursos, na hora</span>
            </a>
        @endif
        @if ($courseCheckoutUrl)
            <a href="{{ $courseCheckoutUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex flex-col rounded-2xl border border-amber-300/40 bg-amber-300/10 px-5 py-3 text-sm font-semibold text-amber-100" data-trial-upgrade-course>
                <span>Liberar só {{ $upgradeCourse->name }}</span>
                <span class="text-xs font-medium text-amber-100/80">Acesso completo a este curso, na hora</span>
            </a>
        @endif
    </div>
@endif
