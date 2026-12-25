<?php

namespace App\Services\Questions;

use App\Models\QuestionTerm;
use App\Models\QuestionUserState;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Estatísticas do aluno sobre o histórico único de respostas (treinamento e simulados). */
class PerformanceReport
{
    public const TIMEZONE = 'America/Sao_Paulo';

    public const PERIODS = ['7' => 'Últimos 7 dias', '30' => 'Últimos 30 dias', '90' => 'Últimos 90 dias', '365' => 'Último ano', 'tudo' => 'Todo o período'];

    public const SOURCES = ['training' => 'Treinamento', 'simulation' => 'Simulados'];

    /** Respostas mínimas para um assunto ser apontado como dificuldade. */
    public const WEAK_MIN_ANSWERS = 5;

    /** @param  array{periodo?: string, materia?: ?int, concurso?: ?int, origem?: ?string}  $filters */
    public function build(User $user, array $filters): array
    {
        $totals = $this->attempts($user, $filters)
            ->selectRaw('count(*) as answered, count(distinct question_attempts.question_id) as distinct_questions, sum(case when question_attempts.is_correct = 1 then 1 else 0 end) as correct, avg(question_attempts.seconds) as avg_seconds')
            ->first();
        $answered = (int) $totals->answered;
        $correct = (int) $totals->correct;
        $daily = $this->daily($user, $filters);
        $days = match ($filters['periodo'] ?? '30') {
            'tudo' => max(1, (int) Carbon::parse($daily->keys()->first() ?? 'now', self::TIMEZONE)->startOfDay()->diffInDays(now(self::TIMEZONE)->startOfDay()) + 1),
            default => (int) ($filters['periodo'] ?? 30),
        };

        return [
            'answered' => $answered,
            'distinct' => (int) $totals->distinct_questions,
            'correct' => $correct,
            'wrong' => $answered - $correct,
            'accuracy' => $answered > 0 ? (int) round($correct / $answered * 100) : null,
            'per_day' => round($answered / $days, 1),
            'avg_seconds' => $totals->avg_seconds !== null ? (int) round((float) $totals->avg_seconds) : null,
            'subjects' => $this->byTerm($user, $filters, 'subject_id'),
            'topics' => $this->byTerm($user, $filters, 'topic_id')->take(15),
            'boards' => config('questions.show_exam_board') ? $this->byTerm($user, $filters, 'board_id')->take(10) : collect(),
            'daily' => $daily,
            'weekly' => $this->evolution($daily, 'week')->take(-12),
            'monthly' => $this->evolution($daily, 'month')->take(-12),
        ];
    }

    /** Assuntos com menor aproveitamento considerando a última resposta de cada questão. */
    public function weakTopics(User $user): Collection
    {
        return QuestionUserState::query()->toBase()
            ->join('questions', 'questions.id', '=', 'question_user_states.question_id')
            ->join('question_terms', 'question_terms.id', '=', 'questions.topic_id')
            ->leftJoin('question_terms as subjects', 'subjects.id', '=', 'questions.subject_id')
            ->where('question_user_states.user_id', $user->id)
            ->whereNotNull('question_user_states.last_is_correct')
            ->whereNull('questions.deleted_at')
            ->groupBy('question_terms.id', 'question_terms.name', 'subjects.name')
            ->selectRaw('question_terms.id as id, question_terms.name as name, subjects.name as subject, count(*) as total, sum(case when question_user_states.last_is_correct = 1 then 1 else 0 end) as correct')
            ->havingRaw('count(*) >= ?', [self::WEAK_MIN_ANSWERS])
            ->get()
            ->each(fn (object $row) => $row->accuracy = (int) round($row->correct / $row->total * 100))
            ->filter(fn (object $row) => $row->accuracy < 70)
            ->sortBy([['accuracy', 'asc'], ['total', 'desc']])
            ->values();
    }

    /** Erradas há mais tempo e não refeitas com acerto, mais as que o aluno marcou para revisão. */
    public function reviewCount(User $user): int
    {
        return QuestionUserState::query()->where('user_id', $user->id)
            ->where(fn ($query) => $query->where('is_marked', true)->orWhere('last_is_correct', false))
            ->whereHas('question', fn ($query) => $query->available())
            ->count();
    }

    protected function attempts(User $user, array $filters): Builder
    {
        $period = $filters['periodo'] ?? '30';

        return DB::table('question_attempts')
            ->join('questions', 'questions.id', '=', 'question_attempts.question_id')
            ->where('question_attempts.user_id', $user->id)
            ->whereNotNull('question_attempts.is_correct')
            ->when($period !== 'tudo', fn (Builder $query) => $query->where(
                'question_attempts.answered_at', '>=',
                now(self::TIMEZONE)->startOfDay()->subDays((int) $period - 1)->setTimezone(config('app.timezone')),
            ))
            ->when($filters['materia'] ?? null, fn (Builder $query, int $id) => $query->where('questions.subject_id', $id))
            ->when($filters['concurso'] ?? null, fn (Builder $query, int $id) => $query->where('questions.exam_id', $id))
            ->when($filters['origem'] ?? null, fn (Builder $query, string $source) => $query->where('question_attempts.source', $source));
    }

    protected function byTerm(User $user, array $filters, string $column): Collection
    {
        $rows = $this->attempts($user, $filters)
            ->whereNotNull("questions.{$column}")
            ->groupBy("questions.{$column}")
            ->selectRaw("questions.{$column} as id, count(*) as total, sum(case when question_attempts.is_correct = 1 then 1 else 0 end) as correct")
            ->orderByRaw('count(*) desc')
            ->limit(50)
            ->get();
        $names = QuestionTerm::query()->whereKey($rows->pluck('id'))->pluck('name', 'id');

        return $rows->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'name' => $names[$row->id] ?? '—',
            'total' => (int) $row->total,
            'correct' => (int) $row->correct,
            'accuracy' => (int) round($row->correct / $row->total * 100),
        ]);
    }

    /** @return Collection<string, array{total: int, correct: int}> por dia no fuso do aluno */
    protected function daily(User $user, array $filters): Collection
    {
        $days = [];

        $this->attempts($user, $filters)
            ->orderBy('question_attempts.answered_at')
            ->select(['question_attempts.answered_at', 'question_attempts.is_correct'])
            ->cursor()
            ->each(function (object $row) use (&$days): void {
                $day = Carbon::parse($row->answered_at, config('app.timezone'))->setTimezone(self::TIMEZONE)->toDateString();
                $days[$day] ??= ['total' => 0, 'correct' => 0];
                $days[$day]['total']++;
                $days[$day]['correct'] += $row->is_correct ? 1 : 0;
            });

        return collect($days);
    }

    protected function evolution(Collection $daily, string $unit): Collection
    {
        return $daily
            ->groupBy(fn (array $day, string $date) => ($unit === 'week'
                ? Carbon::parse($date)->startOfWeek(Carbon::MONDAY)
                : Carbon::parse($date)->startOfMonth())->toDateString())
            ->map(fn (Collection $days, string $start): array => [
                'label' => Carbon::parse($start)->format($unit === 'week' ? 'd/m' : 'm/Y'),
                'total' => $days->sum('total'),
                'accuracy' => (int) round($days->sum('correct') / $days->sum('total') * 100),
            ])
            ->values();
    }
}
