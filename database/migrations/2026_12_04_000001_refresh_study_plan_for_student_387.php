<?php

use App\Models\StudyPlan;
use App\Services\ActiveStudyPlanRefresher;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Regera, a partir de hoje, os itens não concluídos dos planos ativos do aluno 387,
     * que estava com a mesma revisão repetida nos últimos dias do plano.
     * Itens concluídos e dias anteriores são preservados. Sem o aluno, não faz nada.
     */
    public function up(): void
    {
        $refresher = app(ActiveStudyPlanRefresher::class);

        StudyPlan::query()
            ->where('user_id', 387)
            ->where('status', 'active')
            ->orderBy('id')
            ->get()
            ->each(fn (StudyPlan $plan): bool => $refresher->refreshPlanFromDate($plan, now()->toDateString()));
    }

    public function down(): void
    {
        //
    }
};
