<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseTrial;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Cpf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CourseTrialTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: Course, 1: Lesson}
     */
    protected function courseWithPdfLesson(array $courseAttributes = []): array
    {
        Storage::fake('local');
        Storage::disk('local')->put('lesson-digital-books/apostila.pdf', '%PDF-1.4 teste');

        $course = Course::factory()->create(array_merge(['name' => 'Curso Teste Grátis', 'status' => 'published'], $courseAttributes));
        $module = CourseModule::factory()->create(['course_id' => $course->id, 'name' => 'Português']);
        $lesson = Lesson::factory()->create([
            'course_id' => $course->id,
            'course_module_id' => $module->id,
            'title' => 'Apostila de Crase',
            'type' => 'pdf',
            'digital_book_path' => 'lesson-digital-books/apostila.pdf',
            'status' => 'published',
        ]);

        return [$course, $lesson];
    }

    public function test_registration_with_course_starts_seven_day_trial(): void
    {
        $this->freezeSecond();
        [$course] = $this->courseWithPdfLesson();

        $this->get(route('register', ['curso' => $course->slug]))
            ->assertOk()
            ->assertSee('Criar conta e começar teste')
            ->assertSee('name="cpf"', false)
            ->assertSee($course->name);

        $this->post(route('register'), [
            'name' => 'Nova Aluna',
            'email' => 'nova@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'curso' => $course->slug,
            'cpf' => '529.982.247-25',
        ])->assertRedirect(route('courses.show', $course->slug));

        $user = User::findByEmail('nova@example.com');
        $this->assertSame('student', $user->role);
        $this->assertSame('52998224725', $user->cpf);
        $this->assertSame('52998224725', $user->courseTrial->cpf);
        $this->assertSame($course->id, $user->courseTrial->course_id);
        $this->assertTrue($user->courseTrial->expires_at->equalTo(now()->addDays(CourseTrial::DURATION_DAYS)));
        $this->assertTrue($user->availableCoursesQuery()->whereKey($course->id)->exists());
        $this->assertFalse($user->hasPaidAccessToCourse($course));
    }

    public function test_registration_without_course_does_not_start_trial(): void
    {
        $this->post(route('register'), [
            'name' => 'Sem Curso',
            'email' => 'semcurso@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertFalse(User::findByEmail('semcurso@example.com')->hasUsedTrial());
    }

    public function test_student_starts_trial_from_course_page_and_watches_lessons_but_cannot_download(): void
    {
        [$course, $lesson] = $this->courseWithPdfLesson();
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($student)
            ->get(route('courses.show', $course->slug))
            ->assertOk()
            ->assertSee('Testar grátis por 7 dias')
            ->assertSee('name="cpf"', false);

        $this->actingAs($student)
            ->post(route('courses.trial.store', $course->slug), ['cpf' => '529.982.247-25'])
            ->assertRedirect(route('courses.show', $course->slug));

        $this->assertSame('52998224725', $student->fresh()->cpf);

        $this->actingAs($student)
            ->get(route('courses.show', $course->slug))
            ->assertOk()
            ->assertSee('data-trial-banner', false);

        $this->actingAs($student)
            ->get(route('courses.lessons.show', [$course->slug, $lesson]))
            ->assertOk()
            ->assertSee('Apostila de Crase')
            ->assertSee('o download de materiais é liberado após a matrícula')
            ->assertDontSee(route('courses.lessons.digital-book.download', [$course->slug, $lesson]), false)
            ->assertDontSee('Baixar livro digital');

        $this->actingAs($student)
            ->get(route('courses.lessons.digital-book.download', [$course->slug, $lesson]))
            ->assertForbidden();

        $this->actingAs($student)
            ->get(route('courses.lessons.summary.pdf', [$course->slug, $lesson]))
            ->assertForbidden();
    }

    public function test_each_account_gets_only_one_trial(): void
    {
        [$first] = $this->courseWithPdfLesson();
        $second = Course::factory()->create(['status' => 'published']);
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($student)->post(route('courses.trial.store', $first->slug), ['cpf' => '52998224725']);
        $this->actingAs($student)
            ->post(route('courses.trial.store', $second->slug), ['cpf' => '11144477735'])
            ->assertSessionHas('trial_error');

        $this->assertSame(1, CourseTrial::query()->where('user_id', $student->id)->count());
        $this->assertFalse($student->fresh()->availableCoursesQuery()->whereKey($second->id)->exists());
    }

    public function test_trial_is_blocked_when_course_disallows_it_or_user_already_has_access(): void
    {
        [$course] = $this->courseWithPdfLesson(['allows_trial' => false]);
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($student)
            ->post(route('courses.trial.store', $course->slug), ['cpf' => '52998224725'])
            ->assertSessionHas('trial_error');

        $enrolled = Course::factory()->create(['status' => 'published']);
        $student->courses()->attach($enrolled->id, ['source' => 'manual']);

        $this->actingAs($student)
            ->post(route('courses.trial.store', $enrolled->slug), ['cpf' => '52998224725'])
            ->assertSessionHas('trial_error');

        $subscriber = User::factory()->create(['role' => 'subscriber']);

        $this->actingAs($subscriber)
            ->post(route('courses.trial.store', $enrolled->slug), ['cpf' => '52998224725'])
            ->assertSessionHas('trial_error');

        $this->assertSame(0, CourseTrial::query()->count());
    }

    public function test_expired_trial_removes_access_and_shows_notice(): void
    {
        [$course, $lesson] = $this->courseWithPdfLesson();
        $student = User::factory()->create(['role' => 'student']);
        $student->courseTrial()->create([
            'course_id' => $course->id,
            'cpf' => '52998224725',
            'started_at' => now()->subDays(8),
            'expires_at' => now()->subDay(),
        ]);

        $this->assertFalse($student->availableCoursesQuery()->whereKey($course->id)->exists());

        $this->actingAs($student)
            ->get(route('courses.lessons.show', [$course->slug, $lesson]))
            ->assertForbidden();

        $this->actingAs($student)
            ->get(route('courses.show', $course->slug))
            ->assertOk()
            ->assertSee('Seu teste grátis deste curso terminou.')
            ->assertDontSee('Testar grátis por 7 dias');

        $this->actingAs($student)
            ->get(route('courses.mine'))
            ->assertOk()
            ->assertSee('Seu teste grátis terminou');
    }

    public function test_purchase_after_trial_unlocks_downloads(): void
    {
        [$course, $lesson] = $this->courseWithPdfLesson();
        $student = User::factory()->create(['role' => 'student']);
        $student->courseTrial()->create([
            'course_id' => $course->id,
            'cpf' => '52998224725',
            'started_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        $this->assertFalse($student->canDownloadCourseMaterial($course));

        $student->courses()->attach($course->id, ['source' => 'tutory']);
        $student->unsetRelation('courseTrial');

        $this->assertTrue($student->canDownloadCourseMaterial($course));

        $this->actingAs($student)
            ->get(route('courses.lessons.digital-book.download', [$course->slug, $lesson]))
            ->assertOk();
    }

    public function test_cpf_validator_checks_digits(): void
    {
        $this->assertTrue(Cpf::isValid('529.982.247-25'));
        $this->assertTrue(Cpf::isValid('11144477735'));
        $this->assertTrue(Cpf::isValid('123.456.789-09'));
        $this->assertFalse(Cpf::isValid('529.982.247-24'));
        $this->assertFalse(Cpf::isValid('111.111.111-11'));
        $this->assertFalse(Cpf::isValid('000.000.000-00'));
        $this->assertFalse(Cpf::isValid('1234567890'));
        $this->assertFalse(Cpf::isValid(''));
        $this->assertFalse(Cpf::isValid(null));
        $this->assertSame('529.982.247-25', Cpf::format('52998224725'));
        $this->assertSame('***.982.247-**', Cpf::mask('52998224725'));
    }

    public function test_trial_requires_a_valid_cpf(): void
    {
        [$course] = $this->courseWithPdfLesson();
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($student)
            ->post(route('courses.trial.store', $course->slug))
            ->assertSessionHasErrors(['cpf' => 'Informe seu CPF para começar o teste grátis.']);

        $this->actingAs($student)
            ->post(route('courses.trial.store', $course->slug), ['cpf' => '529.982.247-24'])
            ->assertSessionHasErrors(['cpf' => 'Informe um CPF válido.']);

        $this->post(route('logout'));

        $this->post(route('register'), [
            'name' => 'Sem CPF',
            'email' => 'semcpf@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'curso' => $course->slug,
            'cpf' => '111.111.111-11',
        ])->assertSessionHasErrors('cpf');

        $this->assertNull(User::findByEmail('semcpf@example.com'));
        $this->assertSame(0, CourseTrial::query()->count());
    }

    public function test_same_cpf_cannot_get_a_second_trial_with_another_account(): void
    {
        [$course] = $this->courseWithPdfLesson();
        $other = Course::factory()->create(['status' => 'published']);
        $first = User::factory()->create(['role' => 'student']);

        $this->actingAs($first)
            ->post(route('courses.trial.store', $course->slug), ['cpf' => '529.982.247-25'])
            ->assertSessionHasNoErrors();

        // Nova conta pelo cadastro com o mesmo CPF.
        $this->post(route('logout'));
        $this->post(route('register'), [
            'name' => 'Segunda Conta',
            'email' => 'segunda@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'curso' => $other->slug,
            'cpf' => '52998224725',
        ])->assertSessionHasErrors('cpf');
        $this->assertNull(User::findByEmail('segunda@example.com'));

        // Conta já existente tentando usar o mesmo CPF.
        $third = User::factory()->create(['role' => 'student']);
        $this->actingAs($third)
            ->post(route('courses.trial.store', $other->slug), ['cpf' => '529.982.247-25'])
            ->assertSessionHasErrors('cpf');

        // Mesmo apagando a primeira conta, o CPF continua marcado como já usado.
        $first->delete();
        $this->actingAs($third)
            ->post(route('courses.trial.store', $other->slug), ['cpf' => '529.982.247-25'])
            ->assertSessionHasErrors(['cpf' => 'Este CPF já usou o teste grátis. Cada CPF pode testar um curso uma única vez.']);

        $this->assertSame(1, CourseTrial::query()->count());
        $this->assertNull(CourseTrial::query()->first()->user_id);
    }

    public function test_student_with_cpf_on_file_starts_trial_without_typing_it(): void
    {
        [$course] = $this->courseWithPdfLesson();
        $student = User::factory()->create(['role' => 'student', 'cpf' => '11144477735']);

        $this->actingAs($student)
            ->get(route('courses.show', $course->slug))
            ->assertSee('***.444.777-**')
            ->assertDontSee('name="cpf"', false);

        $this->actingAs($student)
            ->post(route('courses.trial.store', $course->slug))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('trial_started');

        $this->assertSame('11144477735', $student->fresh()->courseTrial->cpf);
    }

    public function test_admin_edits_cpf_with_validation(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $student = User::factory()->create(['role' => 'student']);
        User::factory()->create(['role' => 'student', 'cpf' => '11144477735']);

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->fillForm(['cpf' => '529.982.247-24'])
            ->call('save')
            ->assertHasFormErrors(['cpf']);

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->fillForm(['cpf' => '111.444.777-35'])
            ->call('save')
            ->assertHasFormErrors(['cpf']);

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->fillForm(['cpf' => '529.982.247-25'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('52998224725', $student->fresh()->cpf);

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->assertFormSet(['cpf' => '529.982.247-25'])
            ->fillForm(['cpf' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($student->fresh()->cpf);
    }
}
