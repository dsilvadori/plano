<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Simulado: lista de referências a questões do banco central, criada por um aluno (student)
 * ou pela equipe (teacher). Cada realização é uma SimulationAttempt independente.
 */
class Simulation extends Model
{
    use SoftDeletes;

    public const MAX_QUESTIONS = 200;

    protected $attributes = ['kind' => 'student', 'can_pause' => true, 'shuffle' => true, 'status' => 'published'];

    protected $fillable = [
        'user_id', 'kind', 'title', 'description', 'target_exam', 'duration_minutes', 'can_pause', 'shuffle',
        'scheduled_for', 'config', 'status', 'available_from', 'available_until', 'answers_release_at',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'can_pause' => 'boolean',
        'shuffle' => 'boolean',
        'scheduled_for' => 'date',
        'config' => 'array',
        'available_from' => 'datetime',
        'available_until' => 'datetime',
        'answers_release_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'simulation_question')
            ->withPivot('position')
            ->orderBy('simulation_question.position')
            ->orderBy('simulation_question.id');
    }

    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'course_simulation');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(SimulationAttempt::class);
    }

    public function isTeacher(): bool
    {
        return $this->kind === 'teacher';
    }

    public function isOpen(): bool
    {
        return ($this->available_from === null || $this->available_from->isPast())
            && ($this->available_until === null || $this->available_until->isFuture());
    }

    public function answersReleased(): bool
    {
        return $this->answers_release_at === null || $this->answers_release_at->isPast();
    }

    /** Simulados da equipe que o aluno pode ver: publicados, já disponíveis e de curso a que ele tem acesso. */
    public function scopeFromTeachersFor(Builder $query, User $user): void
    {
        $query->where('kind', 'teacher')
            ->where('status', 'published')
            ->where(fn (Builder $query) => $query->whereNull('available_from')->orWhere('available_from', '<=', now()));

        if (! $user->isAdmin()) {
            $courseIds = $user->availableCoursesQuery()->pluck('id');
            $query->where(fn (Builder $query) => $query
                ->whereDoesntHave('courses')
                ->orWhereHas('courses', fn (Builder $query) => $query->whereIn('courses.id', $courseIds)));
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return $this->isTeacher()
            ? self::query()->whereKey($this->id)->fromTeachersFor($user)->exists()
            : $this->user_id === $user->id;
    }

    /** @param  array<int, int>  $questionIds */
    public function syncQuestions(array $questionIds): void
    {
        $this->questions()->sync(collect($questionIds)->unique()->values()
            ->mapWithKeys(fn (int $id, int $index) => [$id => ['position' => $index + 1]])
            ->all());
    }
}
