<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesStudentArea;
use App\Models\SimulationAttempt;
use App\Services\Questions\PerformanceReport;
use App\Services\Questions\QuestionSearch;
use App\Services\Questions\SimulationRunner;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class QuestionPerformanceController extends Controller
{
    use AuthorizesStudentArea;

    public function __invoke(Request $request, PerformanceReport $report, SimulationRunner $runner, QuestionSearch $search): View
    {
        $user = $this->student($request);
        $runner->maintain($user);

        $period = (string) $request->string('periodo', '30');
        $source = (string) $request->string('origem');
        $filters = [
            'periodo' => isset(PerformanceReport::PERIODS[$period]) ? $period : '30',
            'materia' => $request->integer('materia') ?: null,
            'concurso' => $request->integer('concurso') ?: null,
            'origem' => isset(PerformanceReport::SOURCES[$source]) ? $source : null,
        ];

        return view('dashboard.questions.performance', [
            'filters' => $filters,
            'facets' => $search->facets(),
            'report' => $report->build($user, $filters),
            'weakTopics' => $report->weakTopics($user)->take(5),
            'reviewCount' => $report->reviewCount($user),
            'simulationAttempts' => SimulationAttempt::query()->with('simulation')
                ->where('user_id', $user->id)->whereNotNull('recorded_at')
                ->latest('finished_at')->limit(10)->get(),
        ]);
    }
}
