<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Services\CourseTrialStarter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CourseTrialController extends Controller
{
    public function store(Request $request, Course $course, CourseTrialStarter $starter): RedirectResponse
    {
        $user = $request->user();

        if ($reason = $starter->blockReason($user, $course)) {
            return redirect()
                ->route('courses.show', $course->slug)
                ->with('trial_error', $reason);
        }

        if (! $user->cpf) {
            $request->validate([
                'cpf' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail) use ($starter, $user) {
                    if ($problem = $starter->cpfProblem(is_string($value) ? $value : null, $user)) {
                        $fail($problem);
                    }
                }],
            ], ['cpf.required' => 'Informe seu CPF para começar o teste grátis.']);
        }

        $trial = $starter->start($user, $course, $request->string('cpf')->value());

        if (! $trial) {
            return redirect()
                ->route('courses.show', $course->slug)
                ->with('trial_error', 'Não foi possível iniciar o teste grátis. Tente novamente.');
        }

        return redirect()
            ->route('courses.show', $course->slug)
            ->with('trial_started', true);
    }
}
