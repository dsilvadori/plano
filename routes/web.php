<?php

use App\Http\Controllers\Admin\UserImpersonationController;
use App\Http\Controllers\CommunityController;
use App\Http\Controllers\CommunityProfileController;
use App\Http\Controllers\CourseCatalogController;
use App\Http\Controllers\CourseTrialController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\IntegrationWebhookController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicStorageController;
use App\Http\Controllers\QuestionBankController;
use App\Http\Controllers\QuestionNotebookController;
use App\Http\Controllers\QuestionPerformanceController;
use App\Http\Controllers\QuestionTrainingController;
use App\Http\Controllers\SimulationAttemptController;
use App\Http\Controllers\SimulationController;
use App\Http\Controllers\StudyPlanController;
use App\Http\Controllers\ThumbnailController;
use App\Http\Controllers\TutoryWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (! auth()->check()) {
        return redirect('/login');
    }

    return redirect(auth()->user()->homeUrl());
})->name('home');

Route::post('/webhooks/tutory/{secret?}', TutoryWebhookController::class)
    ->where('secret', '[^/]+')
    ->name('webhooks.tutory');

Route::post('/webhooks/in/{token}', IntegrationWebhookController::class)
    ->where('token', '[A-Za-z0-9]+')
    ->name('webhooks.endpoint');

Route::middleware('auth')->group(function () {
    Route::post('/admin/users/{user}/impersonate', [UserImpersonationController::class, 'start'])
        ->name('admin.users.impersonate');
    Route::post('/admin/impersonation/stop', [UserImpersonationController::class, 'stop'])
        ->name('admin.impersonation.stop');

    Route::get('/media/thumbnails/{path}', ThumbnailController::class)
        ->where('path', '.*')
        ->name('media.thumbnails.show');

    Route::get('/media/public/{path}', PublicStorageController::class)
        ->where('path', '.*')
        ->name('public-storage.show');

    Route::get('/dashboard', [CourseCatalogController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/plano-de-estudos', DashboardController::class)->name('study-plans.dashboard');
    Route::get('/dashboard/cursos', [CourseCatalogController::class, 'index'])->name('courses.index');
    Route::get('/dashboard/meus-cursos', [CourseCatalogController::class, 'mine'])->name('courses.mine');
    Route::get('/dashboard/busca', [CourseCatalogController::class, 'search'])->name('courses.search');
    Route::get('/dashboard/cursos/{course:slug}', [CourseCatalogController::class, 'show'])->name('courses.show');
    Route::post('/dashboard/cursos/{course:slug}/teste-gratis', [CourseTrialController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('courses.trial.store');
    Route::get('/dashboard/cursos/{course:slug}/modulos', [CourseCatalogController::class, 'modules'])->name('courses.modules.index');
    Route::get('/dashboard/cursos/{course:slug}/modulos/{module}/trilhas', [CourseCatalogController::class, 'moduleTracks'])->name('courses.modules.tracks.index');
    Route::get('/dashboard/cursos/{course:slug}/modulos/{module}/trilhas/{track}/aulas', [CourseCatalogController::class, 'trackLessons'])->name('courses.modules.tracks.lessons.index');
    Route::get('/dashboard/cursos/{course:slug}/aulas/{lesson}', [CourseCatalogController::class, 'lesson'])->name('courses.lessons.show');
    Route::get('/dashboard/cursos/{course:slug}/aulas/{lesson}/livro-digital', [CourseCatalogController::class, 'showLessonDigitalBook'])->name('courses.lessons.digital-book.show');
    Route::get('/dashboard/cursos/{course:slug}/aulas/{lesson}/livro-digital/baixar', [CourseCatalogController::class, 'downloadLessonDigitalBook'])->name('courses.lessons.digital-book.download');
    Route::get('/dashboard/cursos/{course:slug}/aulas/{lesson}/resumo.pdf', [CourseCatalogController::class, 'downloadLessonSummary'])->name('courses.lessons.summary.pdf');
    Route::post('/dashboard/cursos/{course:slug}/aulas/{lesson}/ia/panda', [CourseCatalogController::class, 'syncPandaAi'])->name('courses.lessons.ai.panda');
    Route::post('/dashboard/cursos/{course:slug}/aulas/{lesson}/concluir', [CourseCatalogController::class, 'completeLesson'])->name('courses.lessons.complete');
    Route::post('/dashboard/cursos/{course:slug}/aulas/{lesson}/comentarios', [CourseCatalogController::class, 'storeComment'])->name('courses.lessons.comments.store');
    Route::get('/dashboard/questoes', [QuestionTrainingController::class, 'index'])->name('questions.index');
    Route::get('/dashboard/questoes/contagem', [QuestionTrainingController::class, 'count'])->name('questions.count');
    Route::get('/dashboard/questoes/resolver/{question}', [QuestionTrainingController::class, 'solve'])->whereNumber('question')->name('questions.solve');
    Route::post('/dashboard/questoes/{question}/situacao', [QuestionTrainingController::class, 'state'])->name('questions.state');
    Route::post('/dashboard/questoes/{question}/reportar', [QuestionTrainingController::class, 'report'])
        ->middleware('throttle:20,1')
        ->name('questions.report');
    Route::post('/dashboard/questoes/filtros', [QuestionTrainingController::class, 'saveFilter'])->name('questions.filters.store');
    Route::delete('/dashboard/questoes/filtros/{filter}', [QuestionTrainingController::class, 'deleteFilter'])->name('questions.filters.destroy');
    // Listas prontas (cadernos importados pela equipe), também abertas a partir das aulas.
    Route::get('/dashboard/questoes/listas', [QuestionBankController::class, 'index'])->name('questions.banks');
    Route::get('/dashboard/questoes/{questionBank}', [QuestionBankController::class, 'show'])->whereNumber('questionBank')->name('questions.show');
    Route::post('/dashboard/questoes/responder/{question}', [QuestionBankController::class, 'answer'])->name('questions.answer');

    Route::get('/dashboard/simulados', [SimulationController::class, 'index'])->name('simulations.index');
    Route::get('/dashboard/simulados/novo', [SimulationController::class, 'create'])->name('simulations.create');
    Route::post('/dashboard/simulados', [SimulationController::class, 'store'])->name('simulations.store');
    Route::get('/dashboard/simulados/professores', [SimulationController::class, 'teachers'])->name('simulations.teachers');
    Route::post('/dashboard/simulados/pontos-fracos', [SimulationController::class, 'weakPoints'])->name('simulations.weak-points');
    Route::get('/dashboard/simulados/{simulation}', [SimulationController::class, 'show'])->whereNumber('simulation')->name('simulations.show');
    Route::post('/dashboard/simulados/{simulation}/iniciar', [SimulationController::class, 'start'])->name('simulations.start');
    Route::post('/dashboard/simulados/{simulation}/duplicar', [SimulationController::class, 'duplicate'])->name('simulations.duplicate');
    Route::delete('/dashboard/simulados/{simulation}', [SimulationController::class, 'destroy'])->name('simulations.destroy');
    Route::get('/dashboard/simulados/prova/{attempt}', [SimulationAttemptController::class, 'run'])->name('simulations.run');
    Route::post('/dashboard/simulados/prova/{attempt}/salvar', [SimulationAttemptController::class, 'save'])->name('simulations.save');
    Route::post('/dashboard/simulados/prova/{attempt}/pausar', [SimulationAttemptController::class, 'pause'])->name('simulations.pause');
    Route::post('/dashboard/simulados/prova/{attempt}/finalizar', [SimulationAttemptController::class, 'finish'])->name('simulations.finish');
    Route::get('/dashboard/simulados/prova/{attempt}/resultado', [SimulationAttemptController::class, 'result'])->name('simulations.result');
    Route::post('/dashboard/simulados/prova/{attempt}/refazer', [SimulationAttemptController::class, 'derive'])->name('simulations.derive');
    Route::post('/dashboard/simulados/prova/{attempt}/caderno', [SimulationAttemptController::class, 'addToNotebook'])->name('simulations.notebook');

    Route::get('/dashboard/cadernos', [QuestionNotebookController::class, 'index'])->name('notebooks.index');
    Route::post('/dashboard/cadernos', [QuestionNotebookController::class, 'store'])->name('notebooks.store');
    Route::get('/dashboard/cadernos/{notebook}', [QuestionNotebookController::class, 'show'])->name('notebooks.show');
    Route::patch('/dashboard/cadernos/{notebook}', [QuestionNotebookController::class, 'update'])->name('notebooks.update');
    Route::delete('/dashboard/cadernos/{notebook}', [QuestionNotebookController::class, 'destroy'])->name('notebooks.destroy');
    Route::post('/dashboard/cadernos/{notebook}/questoes/{question}', [QuestionNotebookController::class, 'toggle'])->name('notebooks.toggle');
    Route::post('/dashboard/cadernos/{notebook}/simulado', [QuestionNotebookController::class, 'simulate'])->name('notebooks.simulate');

    Route::get('/dashboard/desempenho', QuestionPerformanceController::class)->name('performance.index');
    Route::get('/dashboard/planos', [StudyPlanController::class, 'index'])->name('study-plans.index');
    Route::get('/dashboard/plano/novo', [StudyPlanController::class, 'create'])->name('study-plans.create');
    Route::post('/dashboard/plano', [StudyPlanController::class, 'store'])->name('study-plans.store');
    Route::get('/dashboard/plano/{studyPlan}/editar', [StudyPlanController::class, 'edit'])
        ->can('update', 'studyPlan')
        ->missing(fn () => auth()->user()?->isAdmin() ? redirect('/admin') : redirect()->route('dashboard'))
        ->name('study-plans.edit');
    Route::match(['put', 'patch'], '/dashboard/plano/{studyPlan}', [StudyPlanController::class, 'update'])
        ->can('update', 'studyPlan')
        ->missing(fn () => auth()->user()?->isAdmin() ? redirect('/admin') : redirect()->route('dashboard'))
        ->name('study-plans.update');
    Route::post('/dashboard/plano/{studyPlan}/reajustar', [StudyPlanController::class, 'rebalance'])
        ->can('update', 'studyPlan')
        ->missing(fn () => auth()->user()?->isAdmin() ? redirect('/admin') : redirect()->route('dashboard'))
        ->name('study-plans.rebalance');
    Route::post('/dashboard/plano/{studyPlan}/reprocessar-aulas', [StudyPlanController::class, 'syncLessons'])
        ->can('update', 'studyPlan')
        ->missing(fn () => auth()->user()?->isAdmin() ? redirect('/admin') : redirect()->route('dashboard'))
        ->name('study-plans.sync-lessons');
    Route::get('/dashboard/plano/{studyPlan}', [StudyPlanController::class, 'show'])
        ->can('view', 'studyPlan')
        ->missing(fn () => auth()->user()?->isAdmin() ? redirect('/admin') : redirect()->route('dashboard'))
        ->name('study-plans.show');
    Route::post('/dashboard/plano/{studyPlan}/items/{item}/toggle', [StudyPlanController::class, 'toggle'])
        ->can('view', 'studyPlan')
        ->missing(fn () => auth()->user()?->isAdmin() ? redirect('/admin') : redirect()->route('dashboard'))
        ->name('study-plans.items.toggle');
    Route::get('/dashboard/plano/{studyPlan}/items/{item}/aulas/{lesson}', [StudyPlanController::class, 'lesson'])
        ->can('view', 'studyPlan')
        ->missing(fn () => auth()->user()?->isAdmin() ? redirect('/admin') : redirect()->route('dashboard'))
        ->name('study-plans.items.lessons.show');
    Route::delete('/dashboard/plano/{studyPlan}', [StudyPlanController::class, 'destroy'])
        ->can('delete', 'studyPlan')
        ->missing(fn () => auth()->user()?->isAdmin() ? redirect('/admin') : redirect()->route('dashboard'))
        ->name('study-plans.destroy');

    Route::fallback(function () {
        return redirect(auth()->user()->homeUrl());
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/comunidade', [CommunityProfileController::class, 'update'])->name('profile.community.update');

    Route::get('/comunidade', [CommunityController::class, 'index'])->name('community.index');
    Route::get('/comunidade/{profile}', [CommunityController::class, 'show'])->name('community.show');
    Route::post('/comunidade/{profile}/seguir', [CommunityController::class, 'follow'])
        ->middleware('throttle:30,1')
        ->name('community.follow');
    Route::delete('/comunidade/{profile}/seguir', [CommunityController::class, 'unfollow'])
        ->middleware('throttle:30,1')
        ->name('community.unfollow');
});

require __DIR__.'/auth.php';
