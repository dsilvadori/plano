<x-app-layout>
    <x-slot name="header">
        <div class="hero-panel flex flex-col gap-6 sm:flex-row sm:items-center">
            <x-user-avatar :profile="$profile" size="h-24 w-24 text-3xl" />
            <div class="min-w-0 flex-1">
                <p class="text-sm uppercase tracking-[0.25em] text-amber-300">{{ '@'.$profile->username }}</p>
                <h1 class="mt-1 text-3xl font-semibold text-white">{{ $profile->displayName() }}</h1>
                @if ($profile->headline)
                    <p class="mt-2 text-sm text-slate-300">{{ $profile->headline }}</p>
                @endif
                <p class="mt-3 text-sm text-slate-400">
                    <strong class="text-white">{{ $member->followers_count }}</strong> seguidor(es) ·
                    <strong class="text-white">{{ $member->following_count }}</strong> seguindo
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($isOwner)
                    <a href="{{ route('profile.edit') }}#perfil-comunidade" class="rounded-2xl border border-sky-400/20 bg-sky-400/10 px-4 py-3 text-sm font-semibold text-sky-100">Editar perfil</a>
                @elseif ($profile->is_public)
                    @if ($isFollowing)
                        <form method="POST" action="{{ route('community.unfollow', $profile) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="rounded-2xl border border-white/10 bg-white/5 px-4 py-3 text-sm font-semibold text-slate-100">Deixar de seguir</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('community.follow', $profile) }}">
                            @csrf
                            <button type="submit" class="rounded-2xl bg-amber-300 px-4 py-3 text-sm font-semibold text-slate-950">Seguir</button>
                        </form>
                    @endif
                @endif
            </div>
        </div>
    </x-slot>

    @if (session('status'))
        <div class="mb-6 rounded-2xl border border-emerald-400/30 bg-emerald-400/10 px-5 py-3 text-sm text-emerald-100" role="status">{{ session('status') }}</div>
    @endif

    @if ($isOwner && ! $profile->is_public)
        <div class="mb-6 rounded-2xl border border-amber-400/20 bg-amber-400/10 px-5 py-4 text-sm text-amber-100">
            Seu perfil está <strong>privado</strong>: só você vê esta página. Ative “Aparecer na comunidade” em
            <a href="{{ route('profile.edit') }}#perfil-comunidade" class="font-semibold underline">Perfil</a> para que outros alunos encontrem você.
        </div>
    @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <section class="card-panel">
            <h2 class="text-lg font-semibold text-white">Sobre</h2>
            @if ($profile->bio)
                <p class="mt-3 whitespace-pre-line text-sm leading-6 text-slate-200">{{ $profile->bio }}</p>
            @else
                <p class="mt-3 text-sm text-slate-400">{{ $isOwner ? 'Você ainda não escreveu sobre você.' : 'Este aluno ainda não escreveu sobre si.' }}</p>
            @endif

            <dl class="mt-6 grid gap-4 sm:grid-cols-2">
                @if ($profile->target_exam)
                    <div>
                        <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Estudando para</dt>
                        <dd class="mt-1 text-sm font-semibold text-white">{{ $profile->target_exam }}</dd>
                    </div>
                @endif
                @if ($profile->study_area)
                    <div>
                        <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Área de interesse</dt>
                        <dd class="mt-1 text-sm font-semibold text-white">{{ $profile->study_area }}</dd>
                    </div>
                @endif
                @if ($profile->location())
                    <div>
                        <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Cidade</dt>
                        <dd class="mt-1 text-sm font-semibold text-white">{{ $profile->location() }}</dd>
                    </div>
                @endif
                @if ($profile->instagramUrl())
                    <div>
                        <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Instagram</dt>
                        <dd class="mt-1 text-sm font-semibold"><a href="{{ $profile->instagramUrl() }}" target="_blank" rel="noopener noreferrer nofollow" class="text-sky-200 underline">{{ '@'.$profile->instagram }}</a></dd>
                    </div>
                @endif
                <div>
                    <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Na plataforma desde</dt>
                    <dd class="mt-1 text-sm font-semibold text-white">{{ $member->created_at?->translatedFormat('F \d\e Y') ?? '—' }}</dd>
                </div>
            </dl>
        </section>

        <aside class="card-panel">
            <h2 class="text-lg font-semibold text-white">Desempenho</h2>
            @if ($stats)
                @if ($isOwner && ! $profile->show_stats)
                    <p class="mt-1 text-xs text-slate-400">Só você vê estes números.</p>
                @endif
                <dl class="mt-4 space-y-3">
                    <div class="rounded-2xl border border-white/10 bg-white/5 px-4 py-3">
                        <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Aulas concluídas</dt>
                        <dd class="mt-1 text-2xl font-semibold text-white">{{ $stats['lessons_completed'] }}</dd>
                    </div>
                    <div class="rounded-2xl border border-white/10 bg-white/5 px-4 py-3">
                        <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Questões resolvidas</dt>
                        <dd class="mt-1 text-2xl font-semibold text-white">{{ $stats['questions_answered'] }}</dd>
                    </div>
                    <div class="rounded-2xl border border-white/10 bg-white/5 px-4 py-3">
                        <dt class="text-xs uppercase tracking-[0.18em] text-slate-400">Aproveitamento</dt>
                        <dd class="mt-1 text-2xl font-semibold text-white">{{ $stats['accuracy'] !== null ? $stats['accuracy'].'%' : '—' }}</dd>
                    </div>
                </dl>
            @else
                <p class="mt-3 text-sm text-slate-400">Este aluno preferiu não mostrar o desempenho.</p>
            @endif
        </aside>
    </div>
</x-app-layout>
