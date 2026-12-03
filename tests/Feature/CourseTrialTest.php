<?php

namespace Tests\Feature;

use App\Filament\Resources\CourseTrials\CourseTrialResource;
use App\Filament\Resources\CourseTrials\Pages\ListCourseTrials;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseTrial;
use App\Models\Lesson;
use App\Models\User;
use App\Support\Cpf;
use App\Support\Phone;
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
            'phone' => '(11) 98765-4321',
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

    public function test_registration_always_requires_cpf_and_without_course_does_not_start_trial(): void
    {
        $this->get(route('register'))
            ->assertOk()
            ->assertSee('name="cpf"', false);

        $this->post(route('register'), [
            'name' => 'Sem CPF',
            'email' => 'semcpf@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'phone' => '(11) 98765-4321',
        ])->assertSessionHasErrors(['cpf' => 'Informe seu CPF.']);
        $this->assertNull(User::findByEmail('semcpf@example.com'));

        $this->post(route('register'), [
            'name' => 'Sem Curso',
            'email' => 'semcurso@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'phone' => '(11) 98765-4321',
            'cpf' => '111.444.777-35',
        ])->assertRedirect(route('dashboard', absolute: false));

        $user = User::findByEmail('semcurso@example.com');
        $this->assertSame('11144477735', $user->cpf);
        $this->assertFalse($user->hasUsedTrial());
    }

    public function test_catalog_card_shows_trial_button_instead_of_checkout_until_trial_is_used(): void
    {
        [$course] = $this->courseWithPdfLesson(['checkout_url' => 'https://checkout.example.com/curso-teste']);
        $other = Course::factory()->create(['status' => 'published', 'checkout_url' => 'https://checkout.example.com/outro']);
        $student = User::factory()->create(['role' => 'student', 'cpf' => '11144477735']);

        $this->actingAs($student)
            ->get(route('courses.index'))
            ->assertOk()
            ->assertSee('Testar 7 dias grátis')
            ->assertSee(route('courses.trial.store', $course->slug), false)
            ->assertDontSee('https://checkout.example.com/curso-teste', false)
            ->assertDontSee('Comprar acesso');

        $this->actingAs($student)
            ->post(route('courses.trial.store', $course->slug))
            ->assertRedirect(route('courses.show', $course->slug));

        // Teste usado: só o curso testado é liberado; os outros voltam a mostrar o checkout.
        $student = $student->fresh();
        $this->assertTrue($student->availableCoursesQuery()->whereKey($course->id)->exists());
        $this->assertFalse($student->availableCoursesQuery()->whereKey($other->id)->exists());

        $this->actingAs($student)
            ->get(route('courses.index'))
            ->assertOk()
            ->assertDontSee(route('courses.trial.store', $other->slug), false)
            ->assertSee('https://checkout.example.com/outro', false);
    }

    public function test_card_sends_student_without_cpf_to_course_page_trial_form(): void
    {
        [$course] = $this->courseWithPdfLesson(['checkout_url' => 'https://checkout.example.com/curso-teste']);
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($student)
            ->get(route('courses.index'))
            ->assertOk()
            ->assertSee(route('courses.show', $course->slug).'#teste-gratis', false);

        $this->actingAs($student)
            ->get(route('courses.show', $course->slug))
            ->assertOk()
            ->assertSee('id="teste-gratis"', false)
            ->assertSee('name="cpf"', false)
            ->assertDontSee('https://checkout.example.com/curso-teste', false);
    }

    public function test_registration_with_cpf_from_deleted_trial_account_creates_account_without_trial(): void
    {
        [$course] = $this->courseWithPdfLesson();
        $old = User::factory()->create(['role' => 'student', 'cpf' => '52998224725']);
        $old->courseTrial()->create(['cpf' => '52998224725', 'started_at' => now()->subDays(10), 'expires_at' => now()->subDays(3)]);
        $old->delete();

        $this->post(route('register'), [
            'name' => 'De Volta',
            'email' => 'devolta@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'phone' => '(11) 98765-4321',
            'curso' => $course->slug,
            'cpf' => '529.982.247-25',
        ])->assertRedirect(route('dashboard', absolute: false))
            ->assertSessionHas('trial_error');

        $user = User::findByEmail('devolta@example.com');
        $this->assertNotNull($user);
        $this->assertSame('52998224725', $user->cpf);
        $this->assertFalse($user->hasUsedTrial());
        $this->assertFalse($user->availableCoursesQuery()->whereKey($course->id)->exists());
    }

    public function test_student_starts_trial_from_course_page_and_watches_lessons_but_cannot_download(): void
    {
        [$course, $lesson] = $this->courseWithPdfLesson();
        $student = User::factory()->create(['role' => 'student']);

        $this->actingAs($student)
            ->get(route('courses.show', $course->slug))
            ->assertOk()
            ->assertSee('Testar 7 dias grátis')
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

    public function test_trial_is_blocked_when_user_already_has_access(): void
    {
        $student = User::factory()->create(['role' => 'student']);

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
            ->assertDontSee('Testar 7 dias grátis');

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
            'phone' => '(11) 98765-4321',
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
            'phone' => '(11) 98765-4321',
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

    public function test_existing_buyer_without_cpf_is_not_asked_for_cpf_nor_offered_trial(): void
    {
        [$course, $lesson] = $this->courseWithPdfLesson();
        $other = Course::factory()->create(['status' => 'published', 'checkout_url' => 'https://checkout.example.com/outro']);
        $buyer = User::factory()->create(['role' => 'student', 'cpf' => null]);
        $buyer->courses()->attach($course->id, ['source' => 'tutory']);

        $this->post(route('login'), ['email' => $buyer->email, 'password' => 'password'])
            ->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($buyer);

        $this->actingAs($buyer)
            ->get(route('courses.lessons.show', [$course->slug, $lesson]))
            ->assertOk()
            ->assertSee('Baixar livro digital');

        $this->actingAs($buyer)
            ->get(route('courses.index'))
            ->assertOk()
            ->assertDontSee('data-trial-button', false)
            ->assertSee('https://checkout.example.com/outro', false);

        $this->actingAs($buyer)
            ->get(route('courses.show', $other->slug))
            ->assertOk()
            ->assertDontSee('name="cpf"', false)
            ->assertDontSee('Testar 7 dias grátis')
            ->assertSee('https://checkout.example.com/outro', false);

        $this->actingAs($buyer)
            ->post(route('courses.trial.store', $other->slug))
            ->assertSessionHas('trial_error')
            ->assertSessionHasNoErrors();

        $this->actingAs($buyer)
            ->patch(route('profile.update'), ['name' => 'Aluno Antigo', 'email' => $buyer->email])
            ->assertSessionHasNoErrors();

        $this->assertNull($buyer->fresh()->cpf);
        $this->assertFalse($buyer->fresh()->hasUsedTrial());
    }

    public function test_phone_validator_accepts_mobile_and_landline_with_ddd(): void
    {
        $this->assertTrue(Phone::isValid('(11) 98765-4321'));
        $this->assertTrue(Phone::isValid('5511987654321'));
        $this->assertTrue(Phone::isValid('+55 (35) 98874-4192'));
        $this->assertTrue(Phone::isValid('(11) 3456-7890'));
        $this->assertTrue(Phone::isValid('551134567890'));
        $this->assertFalse(Phone::isValid('(11) 8765-43210'));
        $this->assertFalse(Phone::isValid('(11) 1234-5678'));
        $this->assertFalse(Phone::isValid('(01) 98765-4321'));
        $this->assertFalse(Phone::isValid('(11) 99999-9999'));
        $this->assertFalse(Phone::isValid('(11) 2222-2222'));
        $this->assertFalse(Phone::isValid('98765-4321'));
        $this->assertFalse(Phone::isValid(null));
        $this->assertSame('11987654321', Phone::normalize('+55 (11) 98765-4321'));
        $this->assertSame('(11) 98765-4321', Phone::format('11987654321'));
        $this->assertSame('(11) 3456-7890', Phone::format('1134567890'));
        $this->assertSame('https://wa.me/5511987654321', Phone::whatsappUrl('5511987654321'));
        $this->assertSame('https://wa.me/551134567890', Phone::whatsappUrl('1134567890'));
    }

    public function test_registration_requires_phone_and_accepts_landline(): void
    {
        $payload = [
            'name' => 'Aluna Zap',
            'email' => 'zap@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'cpf' => '529.982.247-25',
        ];

        $this->get(route('register'))->assertSee('name="phone"', false);

        $this->post(route('register'), $payload)
            ->assertSessionHasErrors(['phone' => 'Informe seu telefone/WhatsApp.']);

        $this->post(route('register'), $payload + ['phone' => '(11) 1234-5678'])
            ->assertSessionHasErrors('phone');
        $this->assertNull(User::findByEmail('zap@example.com'));

        $this->post(route('register'), $payload + ['phone' => '(11) 3456-7890'])
            ->assertSessionHasNoErrors();

        $this->assertSame('1134567890', User::findByEmail('zap@example.com')->phone);
    }

    public function test_admin_sees_and_filters_trial_students(): void
    {
        [$course] = $this->courseWithPdfLesson();
        $this->actingAs(User::factory()->admin()->create());

        $active = User::factory()->create(['role' => 'student', 'phone' => '11987654321']);
        $active->courseTrial()->create(['course_id' => $course->id, 'cpf' => '52998224725', 'started_at' => now(), 'expires_at' => now()->addDays(7)]);
        $expired = User::factory()->create(['role' => 'student']);
        $expired->courseTrial()->create(['course_id' => $course->id, 'cpf' => '11144477735', 'started_at' => now()->subDays(9), 'expires_at' => now()->subDays(2)]);
        $buyer = User::factory()->create(['role' => 'student']);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$active, $expired, $buyer])
            ->assertTableColumnStateSet('trial_status', 'Em teste · 7 dia(s)', $active)
            ->assertTableColumnStateSet('trial_status', 'Teste encerrado', $expired)
            ->assertTableColumnFormattedStateSet('phone', '(11) 98765-4321', $active)
            ->filterTable('trial', 'active')
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$expired, $buyer])
            ->filterTable('trial', 'expired')
            ->assertCanSeeTableRecords([$expired])
            ->assertCanNotSeeTableRecords([$active, $buyer])
            ->filterTable('trial', 'none')
            ->assertCanSeeTableRecords([$buyer])
            ->assertCanNotSeeTableRecords([$active, $expired]);

        Livewire::test(EditUser::class, ['record' => $active->getRouteKey()])
            ->assertSee('Em andamento')
            ->assertSee($course->name)
            ->assertSee('https://wa.me/5511987654321');
    }

    public function test_admin_trial_area_lists_only_trial_students_with_status(): void
    {
        [$course] = $this->courseWithPdfLesson();
        $otherCourse = Course::factory()->create(['status' => 'published', 'name' => 'Outro Curso']);
        $admin = User::factory()->admin()->create();

        $active = User::factory()->create(['role' => 'student', 'name' => 'Aluna Ativa', 'phone' => '11987654321']);
        $activeTrial = $active->courseTrial()->create(['course_id' => $course->id, 'cpf' => '52998224725', 'started_at' => now(), 'expires_at' => now()->addDays(7)]);

        $expired = User::factory()->create(['role' => 'student', 'name' => 'Aluno Encerrado', 'phone' => null]);
        $expiredTrial = $expired->courseTrial()->create(['course_id' => $otherCourse->id, 'cpf' => '11144477735', 'started_at' => now()->subDays(9), 'expires_at' => now()->subDays(2)]);

        $converted = User::factory()->create(['role' => 'student', 'name' => 'Aluna Comprou']);
        $convertedTrial = $converted->courseTrial()->create(['course_id' => $course->id, 'cpf' => '12345678909', 'started_at' => now()->subDays(3), 'expires_at' => now()->addDays(4)]);
        $converted->courses()->attach($course->id, ['source' => 'tutory']);

        User::factory()->create(['role' => 'student', 'name' => 'Sem Teste']);

        $this->actingAs($admin)
            ->get(CourseTrialResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Testes grátis')
            ->assertSee('3 teste(s) no total')
            ->assertDontSee('Sem Teste');

        Livewire::test(ListCourseTrials::class)
            ->assertCanSeeTableRecords([$activeTrial, $expiredTrial, $convertedTrial])
            ->assertTableColumnStateSet('status', 'Em teste · 7 dia(s)', $activeTrial)
            ->assertTableColumnStateSet('status', 'Encerrado', $expiredTrial)
            ->assertTableColumnStateSet('status', 'Comprou', $convertedTrial)
            ->assertTableActionVisible('whatsapp', $activeTrial)
            ->assertTableActionHidden('whatsapp', $expiredTrial)
            ->filterTable('situacao', 'expired')
            ->assertCanSeeTableRecords([$expiredTrial])
            ->assertCanNotSeeTableRecords([$activeTrial, $convertedTrial])
            ->resetTableFilters()
            ->filterTable('course_id', $otherCourse->id)
            ->assertCanSeeTableRecords([$expiredTrial])
            ->assertCanNotSeeTableRecords([$activeTrial])
            ->resetTableFilters()
            ->searchTable('Ativa')
            ->assertCanSeeTableRecords([$activeTrial])
            ->assertCanNotSeeTableRecords([$expiredTrial]);

        $this->assertSame('2', CourseTrialResource::getNavigationBadge());

        $this->actingAs(User::factory()->create(['role' => 'student']))
            ->get(CourseTrialResource::getUrl('index'))
            ->assertForbidden();
    }

    public function test_demo_account_has_permanent_trial_and_can_switch_course(): void
    {
        [$course, $lesson] = $this->courseWithPdfLesson();
        $other = Course::factory()->create(['status' => 'published']);
        $demo = User::factory()->create(['role' => 'student', 'cpf' => '52998224725', 'trial_demo' => true]);

        $this->actingAs($demo)->post(route('courses.trial.store', $course->slug))
            ->assertRedirect(route('courses.show', $course->slug));
        $this->actingAs($demo)->get(route('courses.lessons.show', [$course->slug, $lesson]))->assertOk();
        $this->assertSame(1, $demo->fresh()->courseTrial->usages()->count());

        // Passa muito da data: continua em teste.
        $this->travel(30)->days();
        $demo = $demo->fresh();
        $this->assertTrue($demo->courseTrial->isActive());
        $this->assertSame(CourseTrial::DURATION_DAYS, $demo->courseTrial->daysLeft());
        $this->assertTrue($demo->availableCoursesQuery()->whereKey($course->id)->exists());

        // Outro curso mostra o botão de teste e a troca recomeça o teste nele.
        $this->actingAs($demo)->get(route('courses.index'))
            ->assertSee(route('courses.trial.store', $other->slug), false);
        $this->actingAs($demo)->post(route('courses.trial.store', $other->slug))
            ->assertRedirect(route('courses.show', $other->slug))
            ->assertSessionHas('trial_started');

        $demo = $demo->fresh();
        $this->assertSame(1, CourseTrial::query()->count());
        $this->assertSame($other->id, $demo->courseTrial->course_id);
        $this->assertSame(0, $demo->courseTrial->usages()->count());
        $this->assertTrue($demo->availableCoursesQuery()->whereKey($other->id)->exists());
        $this->assertFalse($demo->availableCoursesQuery()->whereKey($course->id)->exists());
        $this->assertFalse($demo->canDownloadCourseMaterial($other));

        // Conta comum continua com um teste só, que vence.
        $regular = User::factory()->create(['role' => 'student', 'cpf' => '11144477735']);
        $this->actingAs($regular)->post(route('courses.trial.store', $course->slug));
        $this->actingAs($regular)->post(route('courses.trial.store', $other->slug))->assertSessionHas('trial_error');
        $this->travel(8)->days();
        $this->assertFalse($regular->fresh()->courseTrial->isActive());
    }

    public function test_admin_marks_demo_account(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(EditUser::class, ['record' => $student->getRouteKey()])
            ->assertFormFieldExists('trial_demo')
            ->fillForm(['trial_demo' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($student->fresh()->isTrialDemo());
    }
}
