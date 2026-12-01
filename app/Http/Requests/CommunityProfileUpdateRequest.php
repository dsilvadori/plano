<?php

namespace App\Http\Requests;

use App\Models\UserProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CommunityProfileUpdateRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'username' => strtolower(ltrim(trim((string) $this->input('username')), '@')),
            'instagram' => $this->filled('instagram')
                ? strtolower(ltrim(trim((string) $this->input('instagram')), '@'))
                : null,
            'state' => $this->filled('state') ? strtoupper((string) $this->input('state')) : null,
            'is_public' => $this->boolean('is_public'),
            'show_stats' => $this->boolean('show_stats'),
        ]);
    }

    public function rules(): array
    {
        return [
            'username' => [
                'required',
                'string',
                'min:3',
                'max:30',
                'regex:'.UserProfile::USERNAME_PATTERN,
                'not_regex:/\.\.|__|\._|_\./',
                Rule::notIn(UserProfile::RESERVED_USERNAMES),
                Rule::unique('user_profiles', 'username')->ignore($this->user()->id, 'user_id'),
            ],
            'display_name' => ['nullable', 'string', 'max:80'],
            'headline' => ['nullable', 'string', 'max:120'],
            'bio' => ['nullable', 'string', 'max:600'],
            'city' => ['nullable', 'string', 'max:80'],
            'state' => ['nullable', Rule::in(UserProfile::STATES)],
            'target_exam' => ['nullable', 'string', 'max:120'],
            'study_area' => ['nullable', 'string', 'max:80'],
            'instagram' => ['nullable', 'string', 'max:30', 'regex:/^[a-z0-9._]{1,30}$/'],
            'is_public' => ['boolean'],
            'show_stats' => ['boolean'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=64,min_height=64,max_width=4000,max_height=4000'],
            'remove_avatar' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'username' => 'nome de usuário',
            'display_name' => 'nome de exibição',
            'headline' => 'frase de apresentação',
            'bio' => 'sobre você',
            'city' => 'cidade',
            'state' => 'UF',
            'target_exam' => 'concurso que você estuda',
            'study_area' => 'área de interesse',
            'instagram' => 'Instagram',
            'avatar' => 'foto',
        ];
    }

    public function messages(): array
    {
        return [
            'username.regex' => 'Use de 3 a 30 caracteres: letras minúsculas, números, ponto ou sublinhado, começando e terminando com letra ou número.',
            'username.not_regex' => 'O nome de usuário não pode ter pontos ou sublinhados seguidos.',
            'username.not_in' => 'Este nome de usuário é reservado. Escolha outro.',
            'username.unique' => 'Este nome de usuário já está em uso.',
            'instagram.regex' => 'Informe só o usuário do Instagram, sem link.',
        ];
    }
}
