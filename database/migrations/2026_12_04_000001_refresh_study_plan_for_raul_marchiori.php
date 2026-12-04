<?php

use App\Models\StudyPlan;
use App\Models\User;
use App\Services\StudyPlanGenerator;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Regera, a partir da data do deploy, os itens não concluídos dos planos ativos do aluno
     * que estava com a mesma revisão repetida nos dias sem teoria.
     * Itens concluídos e dias anteriores são preservados.
     *
     * O aluno é localizado pelo e-mail (ID 743 nesta plataforma). Sem o aluno ou
     * sem plano ativo, não faz nada.
     */
    public function up(): void
    {
        $student = User::query()->where('email', 'raul.gmarchiori@gmail.com')->first();

        if (! $student) {
            return;
        }

        $generator = app(StudyPlanGenerator::class);
        $today = now()->toDateString();

        StudyPlan::query()
            ->where('user_id', $student->id)
            ->where('status', 'active')
            ->with(['course', 'studyTrack', 'user'])
            ->orderBy('id')
            ->get()
            ->each(function (StudyPlan $plan) use ($generator, $today): void {
                if (! $plan->course) {
                    return;
                }

                $track = $plan->studyTrack ?: $plan->course
                    ->studyTracks()
                    ->where('is_active', true)
                    ->where('name', 'like', 'Trilha Oficial -%')
                    ->orderBy('id')
                    ->first();

                $generator->regenerateFromDate(
                    $plan,
                    $plan->course,
                    $track,
                    $plan->exam_date_confirmed ? $plan->exam_date?->toDateString() : null,
                    $plan->start_date?->toDateString() ?? $today,
                    $plan->available_days ?? [],
                    $plan->available_minutes_by_day ?? [],
                    $plan->intensity ?: 'balanced',
                    $today,
                    false,
                );
            });
    }

    public function down(): void
    {
        //
    }
};
