<?php

namespace App\Providers;

use App\Models\StudyPlan;
use App\Services\Questions\QuestionIndexer;
use App\Policies\StudyPlanPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // scoped: guarda em memória os itens de classificação durante a requisição ou o job.
        $this->app->scoped(QuestionIndexer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(StudyPlan::class, StudyPlanPolicy::class);
    }
}
