<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseTrial;
use App\Models\Lesson;
use App\Models\Question;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Limites diários do teste grátis: aulas novas abertas e questões novas respondidas.
 * Só vale para quem está em teste sem acesso pago; rever o que já foi liberado é livre.
 */
class TrialUsageLimiter
{
    public const LESSON = 'lesson';

    public const QUESTION = 'question';

    /**
     * Teste ativo que limita esta aula, ou null se o aluno tem acesso pago ao curso.
     */
    public function lessonTrial(User $user, Course $course): ?CourseTrial
    {
        $trial = $user->courseTrial;

        if (! $trial?->isActive() || ! $user->isTrialOnlyForCourse($course)) {
            return null;
        }

        return $trial;
    }

    /**
     * Teste ativo que limita as questões: conta em teste e sem nenhum curso pago.
     */
    public function questionTrial(User $user): ?CourseTrial
    {
        return $this->accountTrial($user);
    }

    /**
     * Teste ativo de uma conta que ainda não comprou nada (quem recebe os avisos de
     * limite e de fim de teste com a oferta de acesso completo).
     */
    public function accountTrial(User $user): ?CourseTrial
    {
        $trial = $user->courseTrial;

        if (! $trial?->isActive() || $user->isAdmin() || $user->availableCoursesQuery(includeTrial: false)->exists()) {
            return null;
        }

        return $trial;
    }

    /**
     * Libera a aula (registrando o uso) ou retorna false se o limite de hoje acabou.
     */
    public function allowLesson(User $user, Course $course, Lesson $lesson): bool
    {
        $trial = $this->lessonTrial($user, $course);

        return ! $trial || $this->consume($trial, self::LESSON, $lesson->id, $this->lessonsPerDay());
    }

    /**
     * A aula já foi aberta no teste (ou não há limite para este aluno).
     */
    public function lessonUnlocked(User $user, Course $course, Lesson $lesson): bool
    {
        $trial = $this->lessonTrial($user, $course);

        return ! $trial || $this->alreadyUsed($trial, self::LESSON, $lesson->id);
    }

    public function allowQuestion(User $user, Question $question): bool
    {
        $trial = $this->questionTrial($user);

        return ! $trial || $this->consume($trial, self::QUESTION, $question->id, $this->questionsPerDay());
    }

    /**
     * Libera um conjunto de questões (simulado) de uma vez, ou nenhuma se passar do limite de hoje.
     *
     * @param  array<int, int>  $questionIds
     */
    public function allowQuestions(User $user, array $questionIds): bool
    {
        $trial = $this->questionTrial($user);
        $limit = $this->questionsPerDay();

        if (! $trial || $limit === 0) {
            return true;
        }

        $known = DB::table('course_trial_usages')
            ->where('course_trial_id', $trial->id)
            ->where('kind', self::QUESTION)
            ->whereIn('item_id', $questionIds)
            ->pluck('item_id')
            ->all();
        $new = array_diff($questionIds, $known);

        if ($this->usedToday($trial, self::QUESTION) + count($new) > $limit) {
            return false;
        }

        foreach ($new as $questionId) {
            $this->consume($trial, self::QUESTION, $questionId, $limit);
        }

        return true;
    }

    public function lessonsLeftToday(CourseTrial $trial): ?int
    {
        return $this->leftToday($trial, self::LESSON, $this->lessonsPerDay());
    }

    public function questionsLeftToday(CourseTrial $trial): ?int
    {
        return $this->leftToday($trial, self::QUESTION, $this->questionsPerDay());
    }

    public function lessonsPerDay(): int
    {
        return max(0, (int) config('trial.lessons_per_day'));
    }

    public function questionsPerDay(): int
    {
        return max(0, (int) config('trial.questions_per_day'));
    }

    public function lessonLimitMessage(): string
    {
        return sprintf(
            'Você já abriu as %d aula(s) nova(s) de hoje do teste grátis. As aulas que você já abriu continuam liberadas e amanhã novas aulas são liberadas. Não quer esperar? Libere o acesso completo agora e estude sem limite.',
            $this->lessonsPerDay(),
        );
    }

    public function questionLimitMessage(): string
    {
        return sprintf(
            'Você já respondeu as %d questão(ões) nova(s) de hoje do teste grátis. Amanhã você pode continuar. Não quer esperar? Libere o acesso completo agora e resolva sem limite.',
            $this->questionsPerDay(),
        );
    }

    protected function consume(CourseTrial $trial, string $kind, int $itemId, int $limit): bool
    {
        if ($limit === 0 || $this->alreadyUsed($trial, $kind, $itemId)) {
            return true;
        }

        if ($this->usedToday($trial, $kind) >= $limit) {
            return false;
        }

        try {
            DB::table('course_trial_usages')->insert([
                'course_trial_id' => $trial->id,
                'kind' => $kind,
                'item_id' => $itemId,
                'used_on' => $this->today(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException) {
            // Mesmo item registrado em paralelo: já está liberado.
        }

        return true;
    }

    protected function leftToday(CourseTrial $trial, string $kind, int $limit): ?int
    {
        return $limit === 0 ? null : max(0, $limit - $this->usedToday($trial, $kind));
    }

    protected function alreadyUsed(CourseTrial $trial, string $kind, int $itemId): bool
    {
        return DB::table('course_trial_usages')
            ->where('course_trial_id', $trial->id)
            ->where('kind', $kind)
            ->where('item_id', $itemId)
            ->exists();
    }

    protected function usedToday(CourseTrial $trial, string $kind): int
    {
        return DB::table('course_trial_usages')
            ->where('course_trial_id', $trial->id)
            ->where('kind', $kind)
            ->where('used_on', $this->today())
            ->count();
    }

    protected function today(): string
    {
        return now(config('trial.timezone'))->toDateString();
    }
}
