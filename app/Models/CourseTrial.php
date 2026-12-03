<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseTrial extends Model
{
    /** Duração do teste grátis de um curso. */
    public const DURATION_DAYS = 7;

    protected $fillable = [
        'user_id',
        'course_id',
        'cpf',
        'started_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function usages(): HasMany
    {
        return $this->hasMany(CourseTrialUsage::class);
    }

    public function isActive(): bool
    {
        return $this->isPermanent() || $this->expires_at->isFuture();
    }

    /**
     * Teste da conta de demonstração: nunca vence.
     */
    public function isPermanent(): bool
    {
        return (bool) $this->user?->isTrialDemo();
    }

    public function isExpired(): bool
    {
        return ! $this->isActive();
    }

    public function daysLeft(): int
    {
        if ($this->isExpired()) {
            return 0;
        }

        if (! $this->expires_at->isFuture()) {
            // Teste permanente já passou da data: mostra o prazo cheio, como um teste novo.
            return self::DURATION_DAYS;
        }

        return max(1, (int) ceil(now()->diffInHours($this->expires_at) / 24));
    }

    /**
     * O aluno comprou (ou recebeu acesso pago a) o curso que testou.
     */
    public function hasConverted(): bool
    {
        if (! $this->user || ! $this->course) {
            return false;
        }

        return $this->user->hasPaidAccessToCourse($this->course);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('course_trials.expires_at', '>', now());
    }
}
