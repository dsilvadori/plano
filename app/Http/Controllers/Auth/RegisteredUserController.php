<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\User;
use App\Services\CourseTrialStarter;
use App\Support\Cpf;
use App\Support\Phone;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(Request $request): View
    {
        return view('auth.register', [
            'trialCourse' => $this->trialCourse($request->query('curso')),
        ]);
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, CourseTrialStarter $starter): RedirectResponse
    {
        $trialCourse = $this->trialCourse($request->input('curso'));

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'curso' => ['nullable', 'string', 'max:255'],
            // CPF obrigatório no cadastro: garante um teste grátis por pessoa.
            'cpf' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail) use ($starter) {
                if ($problem = $starter->cpfAccountProblem(is_string($value) ? $value : null)) {
                    $fail($problem);
                }
            }],
            'phone' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail) {
                if (! Phone::isValid(is_string($value) ? $value : null)) {
                    $fail('Informe um telefone válido com DDD, ex.: (11) 98765-4321 ou (11) 3456-7890.');
                }
            }],
        ], [
            'cpf.required' => 'Informe seu CPF.',
            'phone.required' => 'Informe seu telefone/WhatsApp.',
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'role' => 'student',
            'cpf' => Cpf::normalize($request->string('cpf')->value()),
            'phone' => Phone::normalize($request->string('phone')->value()),
        ]);

        event(new Registered($user));

        Auth::login($user);

        if (! $trialCourse) {
            return redirect(route('dashboard', absolute: false))
                ->with('trial_welcome', true);
        }

        if (! $starter->start($user, $trialCourse)) {
            // CPF que já fez o teste em outra conta (apagada): a conta é criada, sem teste.
            return redirect(route('dashboard', absolute: false))
                ->with('trial_error', $starter->blockReason($user, $trialCourse) ?? 'Não foi possível iniciar o teste grátis.');
        }

        return redirect()
            ->route('courses.show', $trialCourse->slug)
            ->with('trial_started', true);
    }

    protected function trialCourse(mixed $slug): ?Course
    {
        if (! is_string($slug) || $slug === '') {
            return null;
        }

        return Course::query()
            ->where('slug', $slug)
            ->where('is_active', true)
            ->where('status', 'published')
            ->where('allows_trial', true)
            ->first();
    }
}
