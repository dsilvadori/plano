<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseTrial;
use App\Models\User;
use App\Support\Cpf;
use Illuminate\Database\QueryException;

class CourseTrialStarter
{
    public const CPF_USED_MESSAGE = 'Este CPF já usou o teste grátis. Cada CPF pode testar um curso uma única vez.';

    /**
     * Motivo pelo qual o usuário não pode iniciar o teste grátis, ou null se pode.
     * Sem $course, confere só a conta (usado nos cartões do catálogo, uma vez por página).
     */
    public function blockReason(User $user, ?Course $course = null): ?string
    {
        if (! $user->isStudent()) {
            return 'O teste grátis é exclusivo para contas de aluno.';
        }

        // Quem já comprou algum curso não entra no teste (nem precisa informar CPF).
        if ($user->availableCoursesQuery(includeTrial: false)->exists()) {
            return 'O teste grátis é para quem ainda não tem curso. Para incluir este curso, faça a matrícula.';
        }

        if ($course && (! $course->is_active || $course->status !== 'published')) {
            return 'Este curso não está disponível para teste grátis.';
        }

        if ($course && $user->hasPaidAccessToCourse($course)) {
            return 'Você já tem acesso a este curso.';
        }

        // Conta de demonstração pode começar o teste de novo em outro curso (troca o curso).
        if ($user->isTrialDemo()) {
            return null;
        }

        if ($user->hasUsedTrial()) {
            return 'Você já usou o seu teste grátis. Cada conta pode testar um curso uma única vez.';
        }

        if ($user->cpf && $this->cpfAlreadyUsed($user->cpf)) {
            return self::CPF_USED_MESSAGE;
        }

        return null;
    }

    /**
     * Problema com o CPF informado para o teste, ou null se ele pode ser usado.
     */
    public function cpfProblem(?string $cpf, ?User $user = null): ?string
    {
        if ($problem = $this->cpfAccountProblem($cpf, $user)) {
            return $problem;
        }

        if ($this->cpfAlreadyUsed(Cpf::normalize($cpf))) {
            return self::CPF_USED_MESSAGE;
        }

        return null;
    }

    /**
     * Problema para salvar o CPF na conta (inválido ou já em outra conta), sem olhar o teste.
     */
    public function cpfAccountProblem(?string $cpf, ?User $user = null): ?string
    {
        if (! Cpf::isValid($cpf)) {
            return 'Informe um CPF válido.';
        }

        $cpf = Cpf::normalize($cpf);

        $takenByOtherAccount = User::query()
            ->where('cpf', $cpf)
            ->when($user, fn ($query) => $query->whereKeyNot($user->getKey()))
            ->exists();

        if ($takenByOtherAccount) {
            return 'Este CPF já está cadastrado em outra conta. Entre com ela ou fale com o suporte.';
        }

        return null;
    }

    public function cpfAlreadyUsed(string $cpf): bool
    {
        return CourseTrial::query()->where('cpf', Cpf::normalize($cpf))->exists();
    }

    public function canStart(User $user, ?Course $course = null): bool
    {
        return $this->blockReason($user, $course) === null;
    }

    /**
     * Inicia o teste grátis do curso. Usa o CPF já salvo na conta ou o informado (que passa
     * a ficar salvo na conta). Retorna null quando não é permitido (veja blockReason e cpfProblem).
     */
    public function start(User $user, Course $course, ?string $cpf = null): ?CourseTrial
    {
        if ($user->isTrialDemo() && $user->courseTrial) {
            return $this->switchDemoCourse($user->courseTrial, $user, $course);
        }

        $cpf = Cpf::normalize($user->cpf ?: $cpf);

        if (! $this->canStart($user, $course) || $this->cpfProblem($cpf, $user)) {
            return null;
        }

        try {
            if (! $user->cpf) {
                $user->forceFill(['cpf' => $cpf])->save();
            }

            $trial = $user->courseTrial()->create([
                'course_id' => $course->id,
                'cpf' => $cpf,
                'started_at' => now(),
                'expires_at' => now()->addDays(CourseTrial::DURATION_DAYS),
            ]);
        } catch (QueryException) {
            // Dois cliques simultâneos: unique(user_id) e unique(cpf) garantem um teste só.
            $user->unsetRelation('courseTrial');

            return null;
        }

        $user->setRelation('courseTrial', $trial);

        return $trial;
    }

    /**
     * Conta de demonstração: move o teste para outro curso e recomeça como um teste novo
     * (prazo cheio e limites do dia zerados).
     */
    protected function switchDemoCourse(CourseTrial $trial, User $user, Course $course): ?CourseTrial
    {
        if (! $this->canStart($user, $course)) {
            return null;
        }

        $trial->usages()->delete();
        $trial->forceFill([
            'course_id' => $course->id,
            'started_at' => now(),
            'expires_at' => now()->addDays(CourseTrial::DURATION_DAYS),
        ])->save();
        $trial->unsetRelation('course');

        return $trial;
    }
}
