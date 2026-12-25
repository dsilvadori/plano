<?php

namespace App\Services\Questions;

use App\Models\QuestionAttempt;
use App\Models\QuestionVersion;
use App\Models\Simulation;
use App\Models\SimulationAttempt;
use App\Models\SimulationAttemptQuestion;
use App\Models\User;
use App\Services\TrialUsageLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Regras da realização da prova: início, tempo, gravação das respostas, correção e registro no histórico. */
class SimulationRunner
{
    public function __construct(protected TrialUsageLimiter $trialLimiter) {}

    /** Continua a prova em andamento ou começa uma nova realização. */
    public function start(Simulation $simulation, User $user): SimulationAttempt
    {
        return DB::transaction(function () use ($simulation, $user): SimulationAttempt {
            // Serializa cliques repetidos em "Iniciar".
            Simulation::query()->whereKey($simulation->id)->lockForUpdate()->first();

            $current = $simulation->attempts()->where('user_id', $user->id)->where('status', 'in_progress')->first();

            if ($current && ! $this->finishIfExpired($current)) {
                return $current;
            }

            if ($simulation->isTeacher() && ! $simulation->isOpen()) {
                throw ValidationException::withMessages(['simulation' => 'Este simulado não está disponível no momento.']);
            }

            // Questões anuladas ou retiradas do ar depois da criação ficam de fora.
            $questions = $simulation->questions()->gradable()->with(['options', 'bank'])->get();

            if ($questions->isEmpty()) {
                throw ValidationException::withMessages(['simulation' => 'As questões deste simulado não estão mais disponíveis.']);
            }

            if (! $this->trialLimiter->allowQuestions($user, $questions->modelKeys())) {
                throw ValidationException::withMessages(['simulation' => sprintf(
                    'No teste grátis você pode responder %d questão(ões) nova(s) por dia, e este simulado passa do que resta hoje. Crie um simulado menor ou libere o acesso completo.',
                    $this->trialLimiter->questionsPerDay(),
                )]);
            }

            $versions = QuestionVersion::currentIds($questions);
            $ordered = $simulation->shuffle ? $questions->shuffle() : $questions;

            $attempt = $simulation->attempts()->create([
                'user_id' => $user->id,
                'number' => (int) $simulation->attempts()->where('user_id', $user->id)->max('number') + 1,
                'duration_minutes' => $simulation->duration_minutes,
                'can_pause' => $simulation->can_pause,
                'started_at' => now(),
                'resumed_at' => now(),
                'last_seen_at' => now(),
                'total' => $ordered->count(),
            ]);

            SimulationAttemptQuestion::query()->insert($ordered->values()->map(fn ($question, int $index): array => [
                'simulation_attempt_id' => $attempt->id,
                'question_id' => $question->id,
                'question_version_id' => $versions[$question->id],
                'position' => $index + 1,
            ])->all());

            return $attempt;
        });
    }

    /** Marca a página como aberta, retomando o cronômetro se a prova estava pausada. */
    public function touch(SimulationAttempt $attempt): void
    {
        $idle = $attempt->last_seen_at?->diffInSeconds(now()) > SimulationAttempt::IDLE_SECONDS;

        if ($attempt->can_pause && (! $attempt->resumed_at || $idle)) {
            $attempt->forceFill(['elapsed_seconds' => $attempt->usedSeconds(), 'resumed_at' => now()]);
        }

        $attempt->forceFill(['last_seen_at' => now()])->save();
    }

    public function pause(SimulationAttempt $attempt): void
    {
        if ($attempt->can_pause && $attempt->resumed_at) {
            $attempt->forceFill(['elapsed_seconds' => $attempt->usedSeconds(), 'resumed_at' => null, 'last_seen_at' => now()])->save();
        }
    }

    public function finishIfExpired(SimulationAttempt $attempt): bool
    {
        if ($attempt->isExpired()) {
            $this->finish($attempt);
        }

        return $attempt->isFinished();
    }

    public function finish(SimulationAttempt $attempt): void
    {
        DB::transaction(function () use ($attempt): void {
            $locked = SimulationAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isFinished()) {
                $used = $locked->usedSeconds();

                if ($locked->duration_minutes) {
                    $used = min($used, $locked->duration_minutes * 60);
                }

                $items = $locked->items()->with('version')->get();
                $correct = 0;
                $blank = 0;

                foreach ($items as $item) {
                    if ($item->answer_label === null) {
                        $blank++;

                        continue;
                    }

                    $item->is_correct = $item->answer_label === $item->version->correctLabel();
                    $correct += $item->is_correct ? 1 : 0;
                    $item->save();
                }

                $locked->forceFill([
                    'status' => 'finished',
                    'finished_at' => now(),
                    'elapsed_seconds' => $used,
                    'resumed_at' => null,
                    'total' => $items->count(),
                    'correct' => $correct,
                    'blank' => $blank,
                    'wrong' => $items->count() - $blank - $correct,
                ])->save();
            }

            $attempt->setRawAttributes($locked->getAttributes(), true);
        });

        $this->recordHistory($attempt);
    }

    /**
     * Leva as respostas para o histórico e as estatísticas do aluno. Só depois da liberação
     * do gabarito, para "Acertei"/"Errei" não revelar o resultado antes da hora.
     */
    public function recordHistory(SimulationAttempt $attempt): void
    {
        if (! $attempt->isFinished() || $attempt->recorded_at || ! $attempt->answersReleased()) {
            return;
        }

        DB::transaction(function () use ($attempt): void {
            $claimed = SimulationAttempt::query()->whereKey($attempt->id)->whereNull('recorded_at')->update(['recorded_at' => now()]);

            if (! $claimed) {
                return;
            }

            $attempt->items()->whereNotNull('answer_label')->get()->each(fn (SimulationAttemptQuestion $item) => QuestionAttempt::query()->create([
                'user_id' => $attempt->user_id,
                'question_id' => $item->question_id,
                'answer_label' => $item->answer_label,
                'is_correct' => $item->is_correct,
                'answered_at' => $item->answered_at ?? $attempt->finished_at,
                'source' => 'simulation',
                'simulation_attempt_id' => $attempt->id,
                'question_version_id' => $item->question_version_id,
                'seconds' => $item->seconds ?: null,
            ]));

            $attempt->refresh();
        });
    }

    /** Encerra provas com tempo esgotado e registra as que tiveram o gabarito liberado. */
    public function maintain(?User $user = null): void
    {
        SimulationAttempt::query()
            ->where('status', 'in_progress')
            ->whereNotNull('duration_minutes')
            ->when($user, fn ($query) => $query->where('user_id', $user->id))
            ->with('simulation')
            ->eachById(fn (SimulationAttempt $attempt) => $this->finishIfExpired($attempt));

        SimulationAttempt::query()
            ->where('status', 'finished')
            ->whereNull('recorded_at')
            ->when($user, fn ($query) => $query->where('user_id', $user->id))
            ->whereHas('simulation', fn ($query) => $query->withTrashed()
                ->where(fn ($query) => $query->whereNull('answers_release_at')->orWhere('answers_release_at', '<=', now())))
            ->with('simulation')
            ->eachById(fn (SimulationAttempt $attempt) => $this->recordHistory($attempt));
    }
}
