<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Notifications\CourseAccessGrantedNotification;
use App\Notifications\SetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class TutoryWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'event_id' => 'evt_123',
            'event_type' => 'purchase.approved',
            'purchase' => [
                'id' => 'purchase_123',
                'status' => 'approved',
                'product_id' => 'gabaritando-santos-inspetor-de-alunos',
                'product_name' => 'Gabaritando Santos - Inspetor de Alunos',
                'student' => [
                    'name' => 'João da Silva',
                    'email' => 'joao@email.com',
                    'phone' => '11999999999',
                ],
            ],
        ], $overrides);
    }

    protected function subscriptionPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'evento' => 'pagamento_aprovado',
            'id' => 'pedido_assinatura_123',
            'sessao' => 'sessao_assinatura_123',
            'nome' => 'Maria Assinante',
            'email' => 'maria@example.com',
            'telefone' => '5511999999999',
            'produto' => [
                'id' => 'assinatura-anual',
                'nome' => 'Assinatura Anual',
            ],
            'status' => 'paid',
            'metadados' => [
                'assinatura_id' => 'sub_123',
            ],
        ], $overrides);
    }

    public function test_webhook_with_invalid_secret_returns_401(): void
    {
        $this->postJson('/webhooks/tutory', $this->payload(), [
            'Authorization' => 'Bearer invalid',
        ])->assertUnauthorized();
    }

    public function test_valid_webhook_creates_student_user(): void
    {
        Notification::fake();
        $course = Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'tutory_product_id' => 'gabaritando-santos-inspetor-de-alunos',
            'is_active' => true,
        ]);

        $this->postJson('/webhooks/tutory', $this->payload(), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'joao@email.com')->first();

        $this->assertNotNull($user);
        $this->assertSame('student', $user->role);
        $this->assertTrue($user->courses()->whereKey($course)->wherePivot('source', 'tutory')->exists());
        Notification::assertSentTo($user, SetPasswordNotification::class);
    }

    public function test_email_failure_keeps_student_course_and_event_registered(): void
    {
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP indisponível'));
        $course = Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'tutory_product_id' => 'gabaritando-santos-inspetor-de-alunos',
            'is_active' => true,
        ]);

        $this->postJson('/webhooks/tutory', $this->payload(), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'joao@email.com')->first();
        $event = WebhookEvent::where('event_id', 'evt_123')->first();

        $this->assertNotNull($user);
        $this->assertTrue($user->courses()->whereKey($course)->exists());
        $this->assertSame('processed', $event->status);
        $this->assertStringContainsString('SMTP indisponível', $event->error_message);
    }

    public function test_webhook_links_existing_student_to_new_course_and_sends_course_access_email(): void
    {
        Notification::fake();

        $student = User::factory()->create([
            'name' => 'João da Silva',
            'email' => 'joao@email.com',
            'role' => 'student',
            'last_login_at' => now()->subMonth(),
        ]);

        $course = Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'tutory_product_id' => 'gabaritando-santos-inspetor-de-alunos',
            'is_active' => true,
        ]);

        $this->postJson('/webhooks/tutory', $this->payload(), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $this->assertTrue($student->fresh()->courses()->whereKey($course)->wherePivot('source', 'tutory')->exists());

        Notification::assertSentTo($student, CourseAccessGrantedNotification::class);
        Notification::assertNotSentTo($student, SetPasswordNotification::class);
    }

    public function test_course_access_email_announces_existing_platform_access(): void
    {
        $student = User::factory()->create([
            'name' => 'Aluno Atual',
            'email' => 'aluno.atual@example.com',
            'role' => 'student',
        ]);
        $course = Course::factory()->create([
            'name' => 'Curso Novo Liberado',
            'is_active' => true,
        ]);

        $mail = (new CourseAccessGrantedNotification(collect([$course])))->toMail($student);
        $html = (string) $mail->render();

        $this->assertSame('Novo curso liberado na Plataforma Vencendo Concursos', $mail->subject);
        $this->assertSame('Acessar meus cursos', $mail->actionText);
        $this->assertSame(route('courses.mine'), $mail->actionUrl);
        $this->assertStringContainsString('Seu acesso ao novo curso foi liberado', $html);
        $this->assertStringContainsString('Curso Novo Liberado', $html);
        $this->assertStringContainsString('a senha que já usa na plataforma', $html);
        $this->assertStringNotContainsString('primeiro acesso', $html);
        $this->assertStringNotContainsString('first_access=1', $html);
    }

    public function test_valid_webhook_accepts_secret_in_url(): void
    {
        Notification::fake();

        Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'tutory_product_id' => 'gabaritando-santos-inspetor-de-alunos',
            'is_active' => true,
        ]);

        $this->postJson('/webhooks/tutory/secret-local', $this->payload())
            ->assertOk();

        $this->assertDatabaseHas('users', [
            'email' => 'joao@email.com',
            'role' => 'student',
        ]);
    }

    public function test_duplicate_webhook_does_not_create_duplicate_user(): void
    {
        Notification::fake();

        $headers = ['Authorization' => 'Bearer secret-local'];

        $this->postJson('/webhooks/tutory', $this->payload(), $headers)->assertOk();
        $this->postJson('/webhooks/tutory', $this->payload(), $headers)->assertOk();

        $this->assertSame(1, User::where('email', 'joao@email.com')->count());
        $this->assertSame(1, WebhookEvent::where('event_id', 'evt_123')->count());
    }

    public function test_approved_webhook_links_student_to_course_when_product_exists(): void
    {
        Notification::fake();

        Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'slug' => 'gabaritando-santos-inspetor-de-alunos',
            'tutory_product_id' => 'gabaritando-santos-inspetor-de-alunos',
        ]);

        $this->postJson('/webhooks/tutory', $this->payload(), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'joao@email.com')->firstOrFail();

        $this->assertTrue($user->courses()->exists());
    }

    public function test_approved_webhook_links_to_published_course_by_normalized_name_without_storing_product_id(): void
    {
        Notification::fake();

        $course = Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'slug' => 'gabaritando-santos-inspetor-de-alunos',
            'tutory_product_id' => null,
            'status' => 'published',
            'is_active' => true,
        ]);

        $this->postJson('/webhooks/tutory', $this->payload([
            'purchase' => [
                'product_id' => 'produto-tutory-123',
                'product_name' => '  gabaritando santos - inspetor de alunos  ',
            ],
        ]), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'joao@email.com')->firstOrFail();

        $this->assertTrue($user->courses()->whereKey($course)->exists());
        $this->assertNull($course->fresh()->tutory_product_id);
        $this->assertSame(1, Course::query()->count());
    }

    public function test_webhook_matches_course_by_name_and_ignores_product_id(): void
    {
        Notification::fake();

        $setec = Course::factory()->create([
            'name' => 'Gabaritando SETEC Campinas - Agente',
            'tutory_product_id' => 'produto-123',
            'status' => 'published',
            'is_active' => true,
        ]);

        $praiaGrande = Course::factory()->create([
            'name' => 'Gabaritando Prefeitura de Praia Grande',
            'tutory_product_id' => null,
            'status' => 'published',
            'is_active' => true,
        ]);

        $this->postJson('/webhooks/tutory', $this->payload([
            'event_id' => 'evt_praia_grande',
            'purchase' => [
                'id' => 'purchase_praia_grande',
                'product_id' => 'produto-123',
                'product_name' => 'Gabaritando Prefeitura de Praia Grande',
            ],
        ]), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'joao@email.com')->firstOrFail();

        $this->assertSame([$praiaGrande->id], $user->courses()->pluck('courses.id')->all());
        $this->assertFalse($user->courses()->whereKey($setec)->exists());
    }

    public function test_similar_product_name_does_not_link_a_different_course(): void
    {
        Notification::fake();

        $setec = Course::factory()->create([
            'name' => 'Gabaritando Prefeitura Setec',
            'status' => 'published',
            'is_active' => true,
        ]);

        $this->postJson('/webhooks/tutory', $this->payload([
            'event_id' => 'evt_praia_grande_sem_curso',
            'purchase' => [
                'id' => 'purchase_praia_grande_sem_curso',
                'product_id' => 'qualquer-id',
                'product_name' => 'Gabaritando Prefeitura Praia Grande',
            ],
        ]), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'joao@email.com')->firstOrFail();

        $this->assertFalse($user->courses()->whereKey($setec)->exists());
        $this->assertSame(['Gabaritando Prefeitura Praia Grande'], $user->courses()->pluck('courses.name')->all());
    }

    public function test_webhook_replaces_provisional_course_when_product_name_matches_published_course(): void
    {
        Notification::fake();

        $student = User::factory()->create([
            'name' => 'João da Silva',
            'email' => 'joao@email.com',
            'role' => 'student',
        ]);
        $staleCourse = Course::factory()->create([
            'name' => 'Gabaritando Santos - Administrador',
            'slug' => 'gabaritando-santos-administrador',
            'tutory_product_id' => 'produto-tutory-contagem',
            'status' => 'draft',
            'is_active' => false,
        ]);
        $contagemCourse = Course::factory()->create([
            'name' => 'Gabaritando Contagem - Assistente Administrativo',
            'slug' => 'gabaritando-contagem-assistente-administrativo',
            'tutory_product_id' => null,
            'status' => 'published',
            'is_active' => true,
        ]);

        $student->courses()->attach($staleCourse, [
            'source' => 'tutory',
            'external_purchase_id' => 'purchase_contagem',
        ]);

        $this->postJson('/webhooks/tutory', $this->payload([
            'event_id' => 'evt_contagem',
            'purchase' => [
                'id' => 'purchase_contagem',
                'product_id' => 'produto-tutory-contagem',
                'product_name' => 'Gabaritando Contagem - Assistente Administrativo',
            ],
        ]), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $student->refresh();

        $this->assertTrue($student->courses()->whereKey($contagemCourse)->exists());
        $this->assertFalse($student->courses()->whereKey($staleCourse)->exists());
    }

    public function test_generic_santos_combo_product_links_student_to_all_active_santos_courses(): void
    {
        Notification::fake();

        $genericCombo = Course::factory()->create([
            'name' => 'Gabaritando Prefeitura de Santos',
            'slug' => 'gabaritando-prefeitura-de-santos',
            'tutory_product_id' => 'gabaritando-prefeitura-de-santos',
            'is_active' => true,
        ]);

        $firstCourse = Course::factory()->create([
            'name' => 'Gabaritando Santos - Oficial de Administração',
            'slug' => 'gabaritando-santos-oficial-de-administracao',
            'combo_name' => 'Combo Extra, Gabaritando Prefeitura de Santos',
            'is_active' => true,
        ]);

        $secondCourse = Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'slug' => 'gabaritando-santos-inspetor-de-alunos',
            'combo_name' => 'Gabaritando Prefeitura de Santos',
            'is_active' => true,
        ]);

        $inactiveCourse = Course::factory()->create([
            'name' => 'Gabaritando Santos - Curso Inativo',
            'slug' => 'gabaritando-santos-curso-inativo',
            'combo_name' => 'Gabaritando Prefeitura de Santos',
            'is_active' => false,
        ]);

        $this->postJson('/webhooks/tutory', $this->payload([
            'event_id' => 'evt_combo_santos',
            'purchase' => [
                'id' => 'purchase_combo_santos',
                'product_id' => 'gabaritando-prefeitura-de-santos',
                'product_name' => 'Gabaritando Prefeitura de Santos',
            ],
        ]), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'joao@email.com')->firstOrFail();

        $this->assertEqualsCanonicalizing(
            [$firstCourse->id, $secondCourse->id],
            $user->courses()->pluck('courses.id')->all(),
        );
        $this->assertFalse($user->courses()->whereKey($genericCombo)->exists());
        $this->assertFalse($user->courses()->whereKey($inactiveCourse)->exists());
    }

    public function test_command_expands_existing_santos_combo_links(): void
    {
        $student = User::factory()->create(['role' => 'student']);

        $genericCombo = Course::factory()->create([
            'name' => 'Gabaritando Prefeitura de Santos',
            'slug' => 'gabaritando-prefeitura-de-santos',
            'is_active' => true,
        ]);

        $firstCourse = Course::factory()->create([
            'name' => 'Gabaritando Santos - Oficial de Administração',
            'slug' => 'gabaritando-santos-oficial-de-administracao',
            'combo_name' => 'Gabaritando Prefeitura de Santos',
            'is_active' => true,
        ]);

        $secondCourse = Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'slug' => 'gabaritando-santos-inspetor-de-alunos',
            'combo_name' => 'Gabaritando Prefeitura de Santos',
            'is_active' => true,
        ]);

        Course::factory()->create([
            'name' => 'Gabaritando Santos - Curso Inativo',
            'slug' => 'gabaritando-santos-curso-inativo',
            'combo_name' => 'Gabaritando Prefeitura de Santos',
            'is_active' => false,
        ]);

        $student->courses()->syncWithoutDetaching([
            $genericCombo->id => [
                'source' => 'tutory',
                'external_purchase_id' => 'purchase_combo_santos',
            ],
        ]);

        $this->assertSame(0, Artisan::call('courses:expand-santos-combo'));

        $this->assertEqualsCanonicalizing(
            [$genericCombo->id, $firstCourse->id, $secondCourse->id],
            $student->fresh()->courses()->pluck('courses.id')->all(),
        );
    }

    public function test_approved_webhook_creates_inactive_course_when_product_does_not_exist(): void
    {
        Notification::fake();

        $this->postJson('/webhooks/tutory', $this->payload([
            'event_id' => 'evt_unknown_product',
            'purchase' => [
                'id' => 'purchase_unknown_product',
                'product_id' => 'curso-novo-tutory',
                'product_name' => 'Curso Novo Tutory',
            ],
        ]), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'joao@email.com')->firstOrFail();
        $course = Course::where('tutory_product_id', 'curso-novo-tutory')->firstOrFail();

        $this->assertSame('Curso Novo Tutory', $course->name);
        $this->assertSame('curso-novo-tutory', $course->slug);
        $this->assertFalse($course->is_active);
        $this->assertTrue($user->courses()->whereKey($course)->exists());
        $this->assertFalse($user->availableCoursesQuery()->whereKey($course)->exists());
    }

    public function test_new_payload_with_regular_product_creates_student_even_with_subscription_metadata(): void
    {
        Notification::fake();

        $this->postJson('/webhooks/tutory', $this->subscriptionPayload([
            'id' => 'pedido_curso_regular',
            'produto' => [
                'id' => 'curso-regular',
                'nome' => 'Curso Regular',
            ],
            'oferta' => [
                'nome' => 'Oferta do Curso Regular',
            ],
        ]), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'maria@example.com')->firstOrFail();
        $course = Course::where('tutory_product_id', 'curso-regular')->firstOrFail();

        $this->assertSame('student', $user->role);
        $this->assertFalse($course->is_active);
        $this->assertTrue($user->courses()->whereKey($course)->exists());
    }

    public function test_subscription_webhook_creates_subscriber_with_access_to_all_active_courses(): void
    {
        Notification::fake();

        $firstCourse = Course::factory()->create([
            'name' => 'Curso Ativo 1',
            'is_active' => true,
        ]);

        $secondCourse = Course::factory()->create([
            'name' => 'Curso Ativo 2',
            'is_active' => true,
        ]);

        Course::factory()->create([
            'name' => 'Curso Inativo',
            'is_active' => false,
        ]);

        $this->postJson('/webhooks/tutory', $this->subscriptionPayload(), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $user = User::where('email', 'maria@example.com')->firstOrFail();

        $this->assertSame('subscriber', $user->role);
        $this->assertSame('sub_123', $user->tutory_customer_id);
        $this->assertTrue($user->canAccessStudentArea());
        $this->assertEqualsCanonicalizing(
            [$firstCourse->id, $secondCourse->id],
            $user->availableCoursesQuery()->pluck('id')->all(),
        );
        Notification::assertSentTo($user, SetPasswordNotification::class);
    }

    public function test_subscription_webhook_upgrades_existing_student_to_subscriber(): void
    {
        Notification::fake();

        $student = User::factory()->create([
            'email' => 'maria@example.com',
            'role' => 'student',
        ]);

        $this->postJson('/webhooks/tutory', $this->subscriptionPayload(), [
            'Authorization' => 'Bearer secret-local',
        ])->assertOk();

        $this->assertSame('subscriber', $student->fresh()->role);
    }

    public function test_approved_event_after_pending_event_of_same_order_creates_student(): void
    {
        Notification::fake();
        $headers = ['Authorization' => 'Bearer secret-local'];
        $course = Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'tutory_product_id' => 'curso-santos',
            'is_active' => true,
        ]);
        $order = [
            'id' => 'pedido_pix_123',
            'sessao' => 'sessao_pix_123',
            'nome' => 'Ana Pix',
            'email' => 'ana@example.com',
            'produto' => ['id' => 'curso-santos', 'nome' => 'Gabaritando Santos - Inspetor de Alunos'],
        ];

        $this->postJson('/webhooks/tutory', $order + ['evento' => 'pagamento_pendente', 'status' => 'pending'], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'ignored');

        $this->postJson('/webhooks/tutory', $order + ['evento' => 'pagamento_aprovado', 'status' => 'paid'], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'processed');

        $user = User::findByEmail('ana@example.com');

        $this->assertNotNull($user);
        $this->assertTrue($user->courses()->whereKey($course)->exists());
        Notification::assertSentTo($user, SetPasswordNotification::class);
    }
}
