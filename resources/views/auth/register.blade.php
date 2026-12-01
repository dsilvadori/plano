<x-guest-layout>
    <div class="mb-6">
        <p class="text-sm uppercase tracking-[0.25em] text-amber-300">Teste grátis por {{ \App\Models\CourseTrial::DURATION_DAYS }} dias</p>
        <h1 class="mt-3 text-2xl font-semibold text-white">Crie sua conta e experimente um curso.</h1>
        @if ($trialCourse)
            <p class="mt-2 text-sm text-slate-300">Ao criar a conta, você começa o teste grátis de <strong class="text-white">{{ $trialCourse->name }}</strong> na hora.</p>
        @else
            <p class="mt-2 text-sm text-slate-300">Depois do cadastro, escolha um curso e toque em <strong class="text-white">Testar {{ \App\Models\CourseTrial::DURATION_DAYS }} dias grátis</strong>.</p>
        @endif
        <ul class="mt-4 space-y-1 text-xs text-slate-400">
            <li>• Aulas, plano de estudos e banco de questões do curso liberados por {{ \App\Models\CourseTrial::DURATION_DAYS }} dias.</li>
            <li>• Download de materiais (PDFs e resumos) só após a matrícula.</li>
            <li>• Um teste por CPF, sem cartão de crédito.</li>
        </ul>
    </div>

    <form method="POST" action="{{ route('register') }}">
        @csrf

        @if ($trialCourse)
            <input type="hidden" name="curso" value="{{ $trialCourse->slug }}">
        @endif

        <div>
            <x-input-label for="name" :value="'Nome'" />
            <x-text-input id="name" class="block mt-1 w-full" type="text" name="name" :value="old('name')" required autofocus autocomplete="name" />
            <x-input-error :messages="$errors->get('name')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="email" :value="'E-mail'" />
            <x-text-input id="email" class="block mt-1 w-full" type="email" name="email" :value="old('email')" required autocomplete="username" />
            <x-input-error :messages="$errors->get('email')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="cpf" :value="'CPF'" />
            <x-cpf-input id="cpf" class="mt-1 w-full" :value="old('cpf')" required />
            <p class="mt-1 text-xs text-slate-500">Usado só para liberar um teste grátis por pessoa.</p>
            <x-input-error :messages="$errors->get('cpf')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="phone" :value="'Telefone/WhatsApp'" />
            <x-phone-input id="phone" class="mt-1 w-full" :value="old('phone')" required />
            <p class="mt-1 text-xs text-slate-500">Para avisos do seu teste e da sua matrícula.</p>
            <x-input-error :messages="$errors->get('phone')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="password" :value="'Senha'" />

            <x-text-input id="password" class="block mt-1 w-full"
                            type="password"
                            name="password"
                            required autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password')" class="mt-2" />
        </div>

        <div class="mt-4">
            <x-input-label for="password_confirmation" :value="'Confirmar senha'" />

            <x-text-input id="password_confirmation" class="block mt-1 w-full"
                            type="password"
                            name="password_confirmation" required autocomplete="new-password" />

            <x-input-error :messages="$errors->get('password_confirmation')" class="mt-2" />
        </div>

        <div class="flex items-center justify-end mt-4">
            <a class="underline text-sm text-slate-300 hover:text-white rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-amber-300" href="{{ route('login') }}">
                Já tem acesso?
            </a>

            <x-primary-button class="ms-4">
                {{ $trialCourse ? 'Criar conta e começar teste' : 'Criar conta' }}
            </x-primary-button>
        </div>
    </form>
</x-guest-layout>
