<?php

namespace Tests\Feature;

use App\Filament\Resources\CourseTrials\Pages\ListCourseTrials;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Lesson;
use App\Models\Question;
use App\Models\QuestionAttempt;
use App\Models\QuestionBank;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TrialUsageLimitTest extends TestCase
{
    use RefreshDatabase;

    protected Course $course;

    /** @var array<int, Lesson> */
    protected array $lessons = [];

    /** @var array<int, Question> */
    protected array $questions = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['trial.lessons_per_day' => 2, 'trial.questions_per_day' => 2]);

        Storage::fake('local');
        Storage::disk('local')->put('lesson-digital-books/apostila.pdf', '%PDF-1.4 teste');

        $this->course = Course::factory()->create(['status' => 'published', 'checkout_url' => null]);
        $module = CourseModule::factory()->create(['course_id' => $this->course->id]);

        foreach (range(1, 4) as $n) {
            $this->lessons[] = Lesson::factory()->create([
                'course_id' => $this->course->id,
                'course_module_id' => $module->id,
                'title' => "Aula numero {$n}",
                'type' => 'pdf',
                'digital_book_path' => 'lesson-digital-books/apostila.pdf',
                'status' => 'published',
            ]);
        }

        $bank = QuestionBank::query()->create(['title' => 'Caderno do curso', 'status' => 'published', 'source_type' => 'xlsx']);
        $bank->modules()->attach($module);

        foreach (range(1, 4) as $n) {
            $question = Question::query()->create([
                'question_bank_id' => $bank->id,
                'number' => $n,
                'subject' => 'Matemática',
                'topic' => 'Porcentagem',
                'statement' => "Enunciado {$n}",
                'type' => 'multiple_choice',
                'answer_key' => 'a',
                'status' => 'published',
            ]);
            $question->options()->create(['label' => 'a', 'text' => 'Certa', 'sort_order' => 1]);
            $question->options()->create(['label' => 'b', 'text' => 'Errada', 'sort_order' => 2]);
            $question->syncCorrectOptionsFromAnswerKey();
            $this->questions[] = $question;
        }
    }

    protected function trialStudent(array $attributes = []): User
    {
        $student = User::factory()->create(array_merge(['role' => 'student'], $attributes));
        $student->courseTrial()->create([
            'course_id' => $this->course->id,
            'cpf' => '52998224725',
            'started_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        return $student;
    }

    protected function openLesson(User $user, Lesson $lesson)
    {
        return $this->actingAs($user)->get(route('courses.lessons.show', [$this->course->slug, $lesson]));
    }

    protected function answerJson(User $user, Question $question)
    {
        return $this->actingAs($user)->postJson(route('questions.answer', $question), [
            'question_option_id' => $question->options()->where('label', 'a')->value('id'),
        ]);
    }

    public function test_trial_student_opens_only_two_new_lessons_per_day(): void
    {
        $student = $this->trialStudent();
        [$first, $second, $third] = $this->lessons;

        $this->actingAs($student)->get(route('courses.show', $this->course->slug))
            ->assertSee('Hoje você ainda pode abrir 2 de 2 aula(s) nova(s).');

        $this->openLesson($student, $first)->assertOk()->assertSee('Aula numero 1');
        $this->openLesson($student, $second)->assertOk()->assertSee('<strong data-trial-lessons-left>0</strong>', false);

        $this->openLesson($student, $third)
            ->assertRedirect(route('courses.show', $this->course->slug))
            ->assertSessionHas('trial_error', fn (string $message) => str_contains($message, 'as 2 aula(s) nova(s) de hoje'));

        // Rever aula já aberta continua livre, inclusive o PDF; aula não liberada não abre o PDF.
        $this->openLesson($student, $first)->assertOk();
        $this->actingAs($student)->get(route('courses.lessons.digital-book.show', [$this->course->slug, $first]))->assertOk();
        $this->actingAs($student)->get(route('courses.lessons.digital-book.show', [$this->course->slug, $third]))->assertForbidden();

        // No dia seguinte (horário de Brasília) libera mais duas.
        $this->travelTo(now('America/Sao_Paulo')->addDay()->startOfDay()->addHours(8));
        $this->openLesson($student, $third)->assertOk();
    }

    public function test_trial_student_answers_only_two_new_questions_per_day(): void
    {
        $student = $this->trialStudent();
        [$first, $second, $third] = $this->questions;

        $this->actingAs($student)->get(route('questions.show', $first->question_bank_id))
            ->assertOk()
            ->assertSee('hoje você ainda pode responder <strong>2</strong> de 2', false);

        $this->answerJson($student, $first)->assertOk();
        $this->answerJson($student, $second)->assertOk();

        $this->answerJson($student, $third)
            ->assertStatus(429)
            ->assertJson(['trial_limit' => true]);

        // Refazer questão já respondida é livre.
        $this->answerJson($student, $first)->assertOk();

        // Sem JavaScript: volta para a página com o aviso e não grava a resposta.
        $this->actingAs($student)
            ->from(route('questions.show', $third->question_bank_id))
            ->post(route('questions.answer', $third), ['question_option_id' => $third->options()->value('id')])
            ->assertRedirect(route('questions.show', $third->question_bank_id))
            ->assertSessionHas('trial_error');

        $this->assertSame(0, QuestionAttempt::query()->where('question_id', $third->id)->count());

        $this->openLesson($student, $this->lessons[0])->assertOk();
        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(ListCourseTrials::class)
            ->assertTableColumnStateSet('lessons_opened', 1, $student->courseTrial)
            ->assertTableColumnStateSet('questions_answered', 2, $student->courseTrial);
    }

    public function test_limits_do_not_apply_to_students_outside_the_trial(): void
    {
        $buyer = User::factory()->create(['role' => 'student']);
        $buyer->courses()->attach($this->course->id, ['source' => 'tutory']);

        $subscriber = User::factory()->create(['role' => 'subscriber']);
        $admin = User::factory()->admin()->create();

        // Fez o teste e depois comprou o curso.
        $converted = $this->trialStudent();
        $converted->courses()->attach($this->course->id, ['source' => 'tutory']);

        foreach ([$buyer, $subscriber, $admin, $converted] as $user) {
            foreach ($this->lessons as $lesson) {
                $this->openLesson($user, $lesson)->assertOk();
            }

            foreach ($this->questions as $question) {
                $this->answerJson($user, $question)->assertOk();
            }

            $this->actingAs($user)->get(route('courses.show', $this->course->slug))
                ->assertDontSee('data-trial-lessons-left', false);
            $this->actingAs($user)->get(route('questions.show', $this->questions[0]->question_bank_id))
                ->assertDontSee('data-trial-questions-left', false);
        }
    }

    public function test_trial_student_who_bought_another_course_has_no_question_limit(): void
    {
        $student = $this->trialStudent();
        $paid = Course::factory()->create(['status' => 'published']);
        $student->courses()->attach($paid->id, ['source' => 'tutory']);

        foreach ($this->questions as $question) {
            $this->answerJson($student, $question)->assertOk();
        }
    }

    public function test_zero_disables_the_limit(): void
    {
        config(['trial.lessons_per_day' => 0, 'trial.questions_per_day' => 0]);
        $student = $this->trialStudent();

        foreach ($this->lessons as $lesson) {
            $this->openLesson($student, $lesson)->assertOk();
        }

        foreach ($this->questions as $question) {
            $this->answerJson($student, $question)->assertOk();
        }
    }

    public function test_daily_lesson_limit_warns_and_offers_full_access(): void
    {
        config(['trial.premium_checkout_url' => 'https://pay.example.com/premium-anual']);
        $this->course->update(['checkout_url' => 'https://pay.example.com/curso']);
        $other = Course::factory()->create(['status' => 'published']);
        $student = $this->trialStudent();
        [$first, $second, $third] = $this->lessons;

        // O teste continua valendo para um curso só.
        $this->assertFalse($student->availableCoursesQuery()->whereKey($other->id)->exists());

        $this->openLesson($student, $first)->assertOk()->assertDontSee('data-trial-urgency', false);

        // A segunda aula do dia esgota o limite: aviso com as duas ofertas.
        $this->openLesson($student, $second)
            ->assertOk()
            ->assertSee('data-trial-urgency', false)
            ->assertSee('Você já abriu as 2 aulas de hoje do teste grátis.')
            ->assertSee('https://pay.example.com/premium-anual', false)
            ->assertSee('https://pay.example.com/curso', false);

        $this->openLesson($student, $third)->assertRedirect(route('courses.show', $this->course->slug));

        $this->actingAs($student)->get(route('courses.show', $this->course->slug))
            ->assertOk()
            ->assertSee('Você já abriu as 2 aulas de hoje.')
            ->assertSee('data-trial-upgrade-premium', false)
            ->assertSee('https://pay.example.com/curso', false);
    }

    public function test_trial_ending_soon_warns_and_offers_course_and_premium_checkout(): void
    {
        config(['trial.premium_checkout_url' => 'https://pay.example.com/premium-anual']);
        $this->course->update(['checkout_url' => 'https://pay.example.com/curso']);
        $student = $this->trialStudent();

        $this->actingAs($student)->get(route('courses.mine'))
            ->assertOk()
            ->assertDontSee('data-trial-urgency', false);

        $student->courseTrial->update(['expires_at' => now()->addDay()]);

        $this->actingAs($student->fresh())->get(route('courses.mine'))
            ->assertOk()
            ->assertSee('Seu teste grátis está acabando: falta(m) 1 dia(s).')
            ->assertSee('https://pay.example.com/premium-anual', false)
            ->assertSee('https://pay.example.com/curso', false);

        $this->actingAs($student->fresh())->get(route('courses.show', $this->course->slug))
            ->assertOk()
            ->assertSee('Seu teste está acabando: falta(m) 1 dia(s).')
            ->assertSee('https://pay.example.com/premium-anual', false);
    }

    public function test_question_limit_notice_offers_full_access(): void
    {
        config(['trial.premium_checkout_url' => 'https://pay.example.com/premium-anual']);
        $student = $this->trialStudent();
        [$first, $second] = $this->questions;

        $this->answerJson($student, $first)->assertOk();
        $this->answerJson($student, $second)->assertOk();

        $this->actingAs($student)->get(route('questions.show', $first->question_bank_id))
            ->assertOk()
            ->assertSee('Você já respondeu as 2 questão(ões) nova(s) de hoje')
            ->assertSee('https://pay.example.com/premium-anual', false)
            ->assertDontSee('data-trial-questions-left', false);
    }

    public function test_sidebar_always_offers_full_access_to_trial_students_without_purchase(): void
    {
        config(['trial.premium_checkout_url' => 'https://pay.example.com/premium-anual']);
        $this->course->update(['checkout_url' => 'https://pay.example.com/curso']);
        $student = $this->trialStudent();

        // Teste no começo (7 dias): sem aviso de urgência, mas a oferta fica no menu.
        $this->actingAs($student)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-trial-urgency', false)
            ->assertSee('data-trial-sidebar-upgrade', false)
            ->assertSee('https://pay.example.com/premium-anual', false)
            ->assertSee('https://pay.example.com/curso', false);

        // Quem comprou um curso não vê mais a oferta.
        $student->courses()->attach($this->course->id, ['source' => 'manual']);

        $this->actingAs($student->fresh())->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('data-trial-sidebar-upgrade', false);
    }

    public function test_ending_soon_warning_starts_three_days_before_the_end(): void
    {
        $student = $this->trialStudent();

        $student->courseTrial->update(['expires_at' => now()->addDays(4)]);
        $this->actingAs($student->fresh())->get(route('courses.mine'))->assertDontSee('data-trial-urgency', false);

        $student->courseTrial->update(['expires_at' => now()->addDays(3)]);
        $this->actingAs($student->fresh())->get(route('courses.mine'))
            ->assertSee('Seu teste grátis está acabando: falta(m) 3 dia(s).');
    }
}
