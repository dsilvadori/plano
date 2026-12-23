<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Uma realização do simulado, com a própria cópia das questões, respostas e regras de tempo. */
class SimulationAttempt extends Model
{
    /** Sem sinal da página por este tempo, a prova com pausa é considerada interrompida. */
    public const IDLE_SECONDS = 90;

    protected $attributes = ['status' => 'in_progress', 'elapsed_seconds' => 0, 'can_pause' => true];

    protected $fillable = [
        'simulation_id', 'user_id', 'number', 'status', 'duration_minutes', 'can_pause', 'started_at',
        'elapsed_seconds', 'resumed_at', 'last_seen_at', 'finished_at', 'total', 'correct', 'wrong', 'blank', 'recorded_at',
    ];

    protected $casts = [
        'can_pause' => 'boolean',
        'duration_minutes' => 'integer',
        'started_at' => 'datetime',
        'resumed_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'finished_at' => 'datetime',
        'recorded_at' => 'datetime',
    ];

    public function simulation(): BelongsTo
    {
        return $this->belongsTo(Simulation::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SimulationAttemptQuestion::class)->orderBy('position');
    }

    public function isFinished(): bool
    {
        return $this->status === 'finished';
    }

    /**
     * Tempo de prova já usado. Com pausa, conta só enquanto a página está aberta;
     * sem pausa, conta desde o início, como em uma prova real.
     */
    public function usedSeconds(): int
    {
        if ($this->isFinished()) {
            return (int) $this->elapsed_seconds;
        }

        if (! $this->can_pause) {
            return (int) max(0, $this->started_at->diffInSeconds(now()));
        }

        if (! $this->resumed_at) {
            return (int) $this->elapsed_seconds;
        }

        $seen = $this->last_seen_at ?? $this->resumed_at;
        $until = $seen->diffInSeconds(now()) > self::IDLE_SECONDS ? $seen : now();

        return (int) $this->elapsed_seconds + (int) max(0, $this->resumed_at->diffInSeconds($until));
    }

    public function remainingSeconds(): ?int
    {
        return $this->duration_minutes ? max(0, $this->duration_minutes * 60 - $this->usedSeconds()) : null;
    }

    public function isExpired(): bool
    {
        return ! $this->isFinished() && $this->remainingSeconds() === 0;
    }

    public function percentage(): int
    {
        return $this->total > 0 ? (int) round($this->correct / $this->total * 100) : 0;
    }

    public function answersReleased(): bool
    {
        return $this->simulation->answersReleased();
    }
}
