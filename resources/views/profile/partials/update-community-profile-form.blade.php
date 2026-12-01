@php
    $fieldClass = 'mt-1 block w-full rounded-2xl border border-white/10 bg-slate-950/80 px-4 py-3 text-slate-100 placeholder:text-slate-500 focus:border-amber-300 focus:ring-amber-300';
@endphp

<section id="perfil-comunidade">
    <header class="flex flex-col gap-1">
        <h2 class="text-lg font-semibold text-white">Perfil na comunidade</h2>
        <p class="text-sm text-slate-400">Como os outros alunos vão ver você. Seu e-mail e telefone nunca aparecem no perfil.</p>
    </header>

    @if (session('status') === 'community-profile-updated')
        <p class="mt-4 rounded-2xl border border-emerald-400/30 bg-emerald-400/10 px-4 py-3 text-sm text-emerald-100" role="status">Perfil da comunidade salvo.</p>
    @endif

    <form method="POST" action="{{ route('profile.community.update') }}" enctype="multipart/form-data" class="mt-6 grid gap-6 lg:grid-cols-[12rem_minmax(0,1fr)]" x-data="{ preview: null }">
        @csrf
        @method('patch')

        <div class="flex flex-col items-center gap-3 text-center lg:items-start lg:text-left">
            <div class="flex h-32 w-32 items-center justify-center overflow-hidden rounded-full border border-white/10 bg-sky-400/10 text-3xl font-semibold text-sky-100">
                <template x-if="preview"><img :src="preview" alt="" class="h-full w-full object-cover"></template>
                @if ($profile->avatarUrl())
                    <img x-show="! preview" src="{{ $profile->avatarUrl() }}" alt="Sua foto" class="h-full w-full object-cover">
                @else
                    <span x-show="! preview">{{ $profile->initials() }}</span>
                @endif
            </div>
            <label class="cursor-pointer rounded-xl border border-white/10 bg-white/5 px-3 py-2 text-xs font-semibold text-slate-100 hover:border-sky-400/30">
                Trocar foto
                <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" class="sr-only"
                    @change="const f = $event.target.files[0]; preview = f ? URL.createObjectURL(f) : null">
            </label>
            <p class="text-xs text-slate-500">JPG, PNG ou WebP até 2 MB.</p>
            @if ($profile->avatar_path)
                <label class="inline-flex items-center gap-2 text-xs text-slate-300">
                    <input type="checkbox" name="remove_avatar" value="1" class="rounded border-white/20 bg-slate-950 text-amber-300 focus:ring-amber-300">
                    Remover foto
                </label>
            @endif
            <x-input-error :messages="$errors->get('avatar')" class="mt-1" />
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="username" value="Nome de usuário" />
                <div class="mt-1 flex items-center rounded-2xl border border-white/10 bg-slate-950/80 focus-within:border-amber-300">
                    <span class="pl-4 text-slate-500">@</span>
                    <input id="username" name="username" type="text" value="{{ old('username', $profile->username) }}" required maxlength="30" autocomplete="off"
                        class="w-full border-0 bg-transparent px-1 py-3 text-slate-100 focus:ring-0">
                </div>
                <x-input-error :messages="$errors->get('username')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="display_name" value="Nome de exibição" />
                <input id="display_name" name="display_name" type="text" value="{{ old('display_name', $profile->display_name) }}" maxlength="80" placeholder="{{ $user->name }}" class="{{ $fieldClass }}">
                <x-input-error :messages="$errors->get('display_name')" class="mt-2" />
            </div>

            <div class="sm:col-span-2">
                <x-input-label for="headline" value="Frase de apresentação" />
                <input id="headline" name="headline" type="text" value="{{ old('headline', $profile->headline) }}" maxlength="120" placeholder="Ex.: Rumo à aprovação na Prefeitura de Contagem" class="{{ $fieldClass }}">
                <x-input-error :messages="$errors->get('headline')" class="mt-2" />
            </div>

            <div class="sm:col-span-2">
                <x-input-label for="bio" value="Sobre você" />
                <textarea id="bio" name="bio" rows="4" maxlength="600" placeholder="Conte um pouco da sua rotina de estudos, seus objetivos..." class="{{ $fieldClass }}">{{ old('bio', $profile->bio) }}</textarea>
                <x-input-error :messages="$errors->get('bio')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="target_exam" value="Concurso que você estuda" />
                <input id="target_exam" name="target_exam" type="text" value="{{ old('target_exam', $profile->target_exam) }}" maxlength="120" placeholder="Ex.: Assistente Administrativo - Contagem" class="{{ $fieldClass }}">
                <x-input-error :messages="$errors->get('target_exam')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="study_area" value="Área de interesse" />
                <input id="study_area" name="study_area" type="text" value="{{ old('study_area', $profile->study_area) }}" maxlength="80" placeholder="Ex.: Saúde, Administrativa, Educação" class="{{ $fieldClass }}">
                <x-input-error :messages="$errors->get('study_area')" class="mt-2" />
            </div>

            <div>
                <x-input-label for="city" value="Cidade" />
                <input id="city" name="city" type="text" value="{{ old('city', $profile->city) }}" maxlength="80" class="{{ $fieldClass }}">
                <x-input-error :messages="$errors->get('city')" class="mt-2" />
            </div>

            <div class="grid grid-cols-[6rem_minmax(0,1fr)] gap-4">
                <div>
                    <x-input-label for="state" value="UF" />
                    <select id="state" name="state" class="{{ $fieldClass }}">
                        <option value="">—</option>
                        @foreach (\App\Models\UserProfile::STATES as $uf)
                            <option value="{{ $uf }}" @selected(old('state', $profile->state) === $uf)>{{ $uf }}</option>
                        @endforeach
                    </select>
                    <x-input-error :messages="$errors->get('state')" class="mt-2" />
                </div>
                <div>
                    <x-input-label for="instagram" value="Instagram" />
                    <div class="mt-1 flex items-center rounded-2xl border border-white/10 bg-slate-950/80 focus-within:border-amber-300">
                        <span class="pl-4 text-slate-500">@</span>
                        <input id="instagram" name="instagram" type="text" value="{{ old('instagram', $profile->instagram) }}" maxlength="31" autocomplete="off" class="w-full border-0 bg-transparent px-1 py-3 text-slate-100 focus:ring-0">
                    </div>
                    <x-input-error :messages="$errors->get('instagram')" class="mt-2" />
                </div>
            </div>

            <div class="space-y-3 sm:col-span-2">
                <label class="flex items-start gap-3 rounded-2xl border border-white/10 bg-white/5 p-4">
                    <input type="hidden" name="is_public" value="0">
                    <input type="checkbox" name="is_public" value="1" @checked(old('is_public', $profile->is_public)) class="mt-1 rounded border-white/20 bg-slate-950 text-amber-300 focus:ring-amber-300">
                    <span>
                        <span class="block text-sm font-semibold text-white">Aparecer na comunidade</span>
                        <span class="block text-xs text-slate-400">Outros alunos logados poderão encontrar seu perfil e seguir você. Desmarcado, só você vê o seu perfil.</span>
                    </span>
                </label>
                <label class="flex items-start gap-3 rounded-2xl border border-white/10 bg-white/5 p-4">
                    <input type="hidden" name="show_stats" value="0">
                    <input type="checkbox" name="show_stats" value="1" @checked(old('show_stats', $profile->show_stats)) class="mt-1 rounded border-white/20 bg-slate-950 text-amber-300 focus:ring-amber-300">
                    <span>
                        <span class="block text-sm font-semibold text-white">Mostrar meu desempenho</span>
                        <span class="block text-xs text-slate-400">Aulas concluídas, questões resolvidas e aproveitamento aparecem no seu perfil.</span>
                    </span>
                </label>
            </div>

            <div class="sm:col-span-2">
                <x-primary-button>Salvar perfil</x-primary-button>
            </div>
        </div>
    </form>
</section>
