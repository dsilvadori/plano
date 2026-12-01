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
     * Motivo pelo qual o usuário não pode iniciar o teste neste curso, ou null se pode.
     */
    public function blockReason(User $user, Course $course): ?string
    {
        if (! $user->isStudent()) {
            return 'O teste grátis é exclusivo para contas de aluno.';
        }

        if (! $course->is_active || $course->status !== 'published' || ! $course->allows_trial) {
            return 'Este curso não está disponível para teste grátis.';
        }

        if ($user->hasPaidAccessToCourse($course)) {
            return 'Você já tem acesso a este curso.';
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

        if ($this->cpfAlreadyUsed($cpf)) {
            return self::CPF_USED_MESSAGE;
        }

        return null;
    }

    public function cpfAlreadyUsed(string $cpf): bool
    {
        return CourseTrial::query()->where('cpf', Cpf::normalize($cpf))->exists();
    }

    public function canStart(User $user, Course $course): bool
    {
        return $this->blockReason($user, $course) === null;
    }

    /**
     * Inicia o teste. Usa o CPF já salvo na conta ou o informado (que passa a ficar
     * salvo na conta). Retorna null quando não é permitido (veja blockReason e cpfProblem).
     */
    public function start(User $user, Course $course, ?string $cpf = null): ?CourseTrial
    {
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
}
