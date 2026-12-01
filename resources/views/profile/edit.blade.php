<x-app-layout>
    <x-slot name="header">
        <div class="hero-panel flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-sm uppercase tracking-[0.25em] text-amber-300">Perfil</p>
                <h1 class="mt-2 text-3xl font-semibold text-white">Sua conta e seu perfil na comunidade.</h1>
            </div>
            <a href="{{ route('community.show', $profile) }}" class="inline-flex rounded-2xl border border-sky-400/20 bg-sky-400/10 px-4 py-3 text-sm font-semibold text-sky-100">
                Ver meu perfil público
            </a>
        </div>
    </x-slot>

    <div class="space-y-6">
        <div class="card-panel">
            @include('profile.partials.update-community-profile-form')
        </div>

        <div class="card-panel">
            <div class="max-w-xl">
                @include('profile.partials.update-profile-information-form')
            </div>
        </div>

        <div class="card-panel">
            <div class="max-w-xl">
                @include('profile.partials.update-password-form')
            </div>
        </div>
    </div>
</x-app-layout>
