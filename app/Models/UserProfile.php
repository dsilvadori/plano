<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class UserProfile extends Model
{
    public const USERNAME_PATTERN = '/^[a-z0-9](?:[a-z0-9._]{1,28}[a-z0-9])$/';

    /** Nomes que não podem virar @usuario (rotas e termos reservados). */
    public const RESERVED_USERNAMES = [
        'admin', 'administrador', 'suporte', 'vencendo', 'vencendoconcursos', 'comunidade',
        'perfil', 'seguir', 'seguindo', 'seguidores', 'editar', 'config', 'api', 'login', 'logout',
    ];

    public const STATES = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA',
        'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
    ];

    protected $fillable = [
        'username',
        'display_name',
        'headline',
        'bio',
        'avatar_path',
        'city',
        'state',
        'target_exam',
        'study_area',
        'instagram',
        'is_public',
        'show_stats',
    ];

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'show_stats' => 'boolean',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'username';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function displayName(): string
    {
        return $this->display_name ?: $this->user?->name ?: '@'.$this->username;
    }

    public function avatarUrl(): ?string
    {
        return $this->avatar_path ? route('public-storage.show', $this->avatar_path) : null;
    }

    public function initials(): string
    {
        return Str::of($this->displayName())
            ->explode(' ')
            ->filter()
            ->take(2)
            ->map(fn (string $part) => Str::upper(Str::substr($part, 0, 1)))
            ->implode('');
    }

    public function location(): ?string
    {
        $location = collect([$this->city, $this->state])->filter()->implode(' - ');

        return $location !== '' ? $location : null;
    }

    public function instagramUrl(): ?string
    {
        return $this->instagram ? 'https://instagram.com/'.rawurlencode($this->instagram) : null;
    }

    public static function suggestUsername(string $name, ?int $ignoreUserId = null): string
    {
        $base = Str::of($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '.')->trim('.')->limit(24, '')->trim('.')->value();

        if (strlen($base) < 3 || in_array($base, self::RESERVED_USERNAMES, true)) {
            $base = 'aluno'.($base !== '' ? '.'.$base : '');
        }

        $candidate = $base;
        $suffix = 1;

        while (self::query()
            ->where('username', $candidate)
            ->when($ignoreUserId, fn ($query) => $query->where('user_id', '!=', $ignoreUserId))
            ->exists()) {
            $suffix++;
            $candidate = Str::limit($base, 26, '').$suffix;
        }

        return $candidate;
    }
}
