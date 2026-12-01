<x-app-layout>
    <x-slot name="header">
        <div class="hero-panel flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <p class="text-sm uppercase tracking-[0.25em] text-amber-300">Comunidade</p>
                <h1 class="mt-2 text-3xl font-semibold text-white">Encontre quem estuda com você.</h1>
                <p class="mt-3 max-w-2xl text-sm text-slate-300">Conheça alunos que se preparam para o mesmo concurso, da mesma cidade ou da mesma área.</p>
            </div>
            <a href="{{ route('profile.edit') }}#perfil-comunidade" class="inline-flex rounded-2xl border border-sky-400/20 bg-sky-400/10 px-4 py-3 text-sm font-semibold text-sky-100">
                Editar meu perfil
            </a>
        </div>
    </x-slot>

    @if (session('status'))
        <div class="mb-6 rounded-2xl border border-emerald-400/30 bg-emerald-400/10 px-5 py-3 text-sm text-emerald-100" role="status">{{ session('status') }}</div>
    @endif

    @if (! $viewerProfile?->is_public)
        <section class="mb-6 rounded-3xl border border-amber-400/20 bg-amber-400/10 p-6">
            <h2 class="text-lg font-semibold text-white">Seu perfil ainda não aparece aqui.</h2>
            <p class="mt-2 text-sm text-amber-100/90">Complete seu perfil e ative “Aparecer na comunidade” para que outros alunos encontrem você.</p>
            <a href="{{ route('profile.edit') }}#perfil-comunidade" class="mt-4 inline-flex rounded-2xl bg-amber-300 px-4 py-2 text-sm font-semibold text-slate-950">Montar meu perfil</a>
        </section>
    @endif

    <form method="GET" action="{{ route('community.index') }}" class="card-panel flex flex-col gap-3 sm:flex-row sm:items-end">
        <div class="flex-1">
            <label for="community-search" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">Buscar</label>
            <input id="community-search" type="search" name="q" value="{{ $term }}" maxlength="80" placeholder="Nome, @usuario, concurso ou cidade"
                class="mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-100 placeholder:text-slate-500 focus:border-sky-400/40 focus:ring-0">
        </div>
        <div class="sm:w-28">
            <label for="community-state" class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400">UF</label>
            <select id="community-state" name="uf" class="mt-1 w-full rounded-xl border border-white/10 bg-slate-950 px-3 py-2 text-sm text-slate-100">
                <option value="">Todas</option>
                @foreach ($states as $uf)
                    <option value="{{ $uf }}" @selected($state === $uf)>{{ $uf }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="rounded-xl bg-amber-300 px-5 py-2.5 text-sm font-semibold text-slate-950">Buscar</button>
    </form>

    <p class="mt-6 text-sm text-slate-300"><strong class="text-white">{{ $profiles->total() }}</strong> aluno(s) na comunidade</p>

    <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @forelse ($profiles as $member)
            <article class="card-panel flex flex-col" data-community-member="{{ $member->username }}">
                <a href="{{ route('community.show', $member) }}" class="flex items-center gap-3">
                    <x-user-avatar :profile="$member" />
                    <span class="min-w-0">
                        <span class="block truncate font-semibold text-white">{{ $member->displayName() }}</span>
                        <span class="block truncate text-sm text-slate-400">{{ '@'.$member->username }}</span>
                    </span>
                </a>
                @if ($member->headline)
                    <p class="mt-3 text-sm text-slate-200">{{ $member->headline }}</p>
                @endif
                <div class="mt-3 flex flex-wrap gap-2 text-xs">
                    @if ($member->target_exam)
                        <span class="rounded-full border border-amber-300/30 bg-amber-300/10 px-3 py-1 font-semibold text-amber-100">{{ $member->target_exam }}</span>
                    @endif
                    @if ($member->location())
                        <span class="rounded-full border border-white/10 bg-white/5 px-3 py-1 font-semibold text-slate-200">{{ $member->location() }}</span>
                    @endif
                </div>
                <div class="mt-4 flex items-center justify-between gap-3 sm:mt-auto sm:pt-4">
                    <span class="text-xs text-slate-400">{{ (int) ($followerCounts[$member->user_id] ?? 0) }} seguidor(es)</span>
                    @if ($member->user_id !== auth()->id())
                        @if ($followingIds->contains($member->user_id))
                            <form method="POST" action="{{ route('community.unfollow', $member) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="rounded-xl border border-white/10 bg-white/5 px-3 py-1.5 text-xs font-semibold text-slate-100">Seguindo</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('community.follow', $member) }}">
                                @csrf
                                <button type="submit" class="rounded-xl bg-sky-400/20 px-3 py-1.5 text-xs font-semibold text-sky-100 hover:bg-sky-400/30">Seguir</button>
                            </form>
                        @endif
                    @endif
                </div>
            </article>
        @empty
            <div class="card-panel sm:col-span-2 xl:col-span-3">
                <p class="text-sm text-slate-300">
                    {{ $term !== '' || $state !== '' ? 'Ninguém encontrado com essa busca.' : 'Ainda não há perfis públicos. Seja o primeiro!' }}
                </p>
            </div>
        @endforelse
    </div>

    @if ($profiles->hasPages())
        <nav class="mt-6 flex items-center justify-center gap-2" aria-label="Paginação">
            @if (! $profiles->onFirstPage())
                <a href="{{ $profiles->previousPageUrl() }}" class="rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-sm font-semibold text-slate-100">Anterior</a>
            @endif
            <span class="px-3 py-2 text-sm text-slate-400">Página {{ $profiles->currentPage() }} de {{ $profiles->lastPage() }}</span>
            @if ($profiles->hasMorePages())
                <a href="{{ $profiles->nextPageUrl() }}" class="rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-sm font-semibold text-slate-100">Próxima</a>
            @endif
        </nav>
    @endif
</x-app-layout>
