<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CrmContact;
use App\Models\StudentCourse;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEvent;
use App\Notifications\CourseAccessGrantedNotification;
use App\Notifications\SetPasswordNotification;
use App\Notifications\SubscriptionActivatedNotification;
use App\Support\CrmStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class GreennWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function endpoint(): WebhookEndpoint
    {
        return WebhookEndpoint::where('slug', 'greenn')->firstOrFail();
    }

    protected function salePayload(string $status = 'paid', array $overrides = []): array
    {
        return array_replace_recursive([
            'type' => 'sale',
            'event' => 'saleUpdated',
            'oldStatus' => 'waiting_payment',
            'currentStatus' => $status,
            'sale' => ['id' => 98765, 'status' => $status, 'amount' => 197],
            'product' => ['id' => 555, 'name' => 'Gabaritando Santos - Inspetor de Alunos', 'type' => 'TRANSACTION'],
            'client' => [
                'id' => 42,
                'name' => 'Ana Compradora',
                'email' => 'Ana@Email.com',
                'cellphone' => '11988887777',
                'cpf_cnpj' => '12345678909',
            ],
        ], $overrides);
    }

    protected function course(): Course
    {
        return Course::factory()->create([
            'name' => 'Gabaritando Santos - Inspetor de Alunos',
            'slug' => 'gabaritando-santos-inspetor-de-alunos',
            'is_active' => true,
            'status' => 'published',
        ]);
    }

    protected function send(array $payload)
    {
        return $this->postJson('/webhooks/in/'.$this->endpoint()->token, $payload);
    }

    public function test_migration_creates_greenn_endpoint_with_url(): void
    {
        $endpoint = $this->endpoint();

        $this->assertSame('greenn', $endpoint->driver);
        $this->assertSame(40, strlen($endpoint->token));
        $this->assertStringEndsWith('/webhooks/in/'.$endpoint->token, $endpoint->url());
    }

    public function test_unknown_token_returns_404_and_inactive_returns_410(): void
    {
        $this->postJson('/webhooks/in/tokeninvalido', $this->salePayload())->assertNotFound();

        $this->endpoint()->update(['is_active' => false]);
        $this->send($this->salePayload())->assertStatus(410);

        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_paid_sale_creates_student_and_enrolls_in_course(): void
    {
        Notification::fake();
        $course = $this->course();

        $this->send($this->salePayload())->assertOk()->assertJson(['status' => 'processed']);

        $user = User::findByEmail('ana@email.com');
        $this->assertNotNull($user);
        $this->assertTrue($user->isStudent());
        $this->assertDatabaseHas('student_courses', [
            'user_id' => $user->id,
            'course_id' => $course->id,
            'source' => 'greenn',
            'external_purchase_id' => '98765',
        ]);
        Notification::assertSentTo($user, SetPasswordNotification::class);

        $event = WebhookEvent::first();
        $this->assertSame('greenn', $event->provider);
        $this->assertSame($this->endpoint()->id, $event->webhook_endpoint_id);
        $this->assertNotNull($this->endpoint()->fresh()->last_received_at);
    }

    public function test_refunded_sale_unenrolls_only_the_course_of_that_sale(): void
    {
        Notification::fake();
        $course = $this->course();
        $other = Course::factory()->create(['name' => 'Outro curso', 'slug' => 'outro-curso', 'is_active' => true, 'status' => 'published']);

        $this->send($this->salePayload())->assertOk();
        $user = User::findByEmail('ana@email.com');
        StudentCourse::create(['user_id' => $user->id, 'course_id' => $other->id, 'source' => 'manual']);

        $this->send($this->salePayload('refunded', ['oldStatus' => 'paid']))->assertOk()->assertJson(['status' => 'processed']);

        $this->assertDatabaseMissing('student_courses', ['user_id' => $user->id, 'course_id' => $course->id]);
        $this->assertDatabaseHas('student_courses', ['user_id' => $user->id, 'course_id' => $other->id]);
        $this->assertStringContainsString('desmatriculado', WebhookEvent::where('event_id', 'sale:98765:refunded')->value('error_message'));
        $this->assertSame(CrmStatus::REFUNDED, CrmContact::where('email', 'ana@email.com')->value('last_status'));
    }

    public function test_chargeback_also_unenrolls(): void
    {
        Notification::fake();
        $course = $this->course();

        $this->send($this->salePayload())->assertOk();
        $this->send($this->salePayload('chargedback'))->assertOk();

        $this->assertDatabaseMissing('student_courses', ['course_id' => $course->id]);
    }

    public function test_refund_without_matching_enrollment_leaves_a_warning(): void
    {
        $this->send($this->salePayload('refunded'))->assertOk();

        $this->assertStringContainsString('nenhum aluno', WebhookEvent::first()->error_message);
    }

    public function test_other_statuses_are_recorded_without_touching_enrollment(): void
    {
        foreach (['waiting_payment', 'refused'] as $status) {
            $this->send($this->salePayload($status))->assertOk()->assertJson(['status' => 'ignored']);
        }

        $this->assertNull(User::findByEmail('ana@email.com'));
        $this->assertSame(2, WebhookEvent::count());
        $contact = CrmContact::where('email', 'ana@email.com')->first();
        $this->assertSame(CrmStatus::REFUSED, $contact->last_status);
        $this->assertSame('11988887777', $contact->phone);
    }

    public function test_abandoned_cart_creates_crm_contact_and_purchase_marks_it_converted(): void
    {
        Notification::fake();
        $this->course();

        $this->send([
            'type' => 'lead',
            'event' => 'checkoutAbandoned',
            'product' => ['id' => 555, 'name' => 'Gabaritando Santos - Inspetor de Alunos'],
            'lead' => ['id' => 7, 'step' => 3, 'name' => 'Ana Compradora', 'email' => 'ana@email.com', 'cellphone' => '11988887777'],
        ])->assertOk()->assertJson(['status' => 'ignored']);

        $contact = CrmContact::where('email', 'ana@email.com')->first();
        $this->assertSame(CrmStatus::ABANDONED_CART, $contact->last_status);
        $this->assertSame('new', $contact->follow_up_status);
        $this->assertNull($contact->user_id);
        $this->assertStringStartsWith('https://wa.me/5511988887777', $contact->whatsappUrl());

        $this->send($this->salePayload())->assertOk();

        $contact->refresh();
        $this->assertSame(CrmStatus::PAID, $contact->last_status);
        $this->assertSame('converted', $contact->follow_up_status);
        $this->assertNotNull($contact->user_id);
        $this->assertSame(2, $contact->events()->count());
    }

    public function test_subscription_sale_and_contract_events_are_deduplicated(): void
    {
        Notification::fake();
        $product = ['product' => ['name' => 'Assinatura Anual Vencendo Concursos']];

        $this->send($this->salePayload('paid', $product))->assertOk();
        $this->send(array_replace_recursive([
            'type' => 'contract',
            'event' => 'contractUpdated',
            'currentStatus' => 'paid',
            'currentSale' => ['id' => 98765],
            'contract' => ['id' => 11, 'status' => 'paid'],
            'client' => ['name' => 'Ana Compradora', 'email' => 'ana@email.com'],
        ], $product))->assertOk();

        $user = User::findByEmail('ana@email.com');
        $this->assertTrue($user->hasActiveSubscription());
        $this->assertTrue($user->access_expires_at->isSameDay(now()->addMonthNoOverflow()));
        $this->assertSame(1, WebhookEvent::count());
        Notification::assertSentToTimes($user, SetPasswordNotification::class, 1);

        $this->send($this->salePayload('refunded', $product))->assertOk();
        $this->assertFalse($user->fresh()->hasActiveSubscription());
    }

    public function test_each_recurring_payment_extends_subscription_by_one_month(): void
    {
        Notification::fake();
        $this->travelTo(now()->startOfDay()->setDate(2027, 1, 10));
        $recurring = ['product' => ['name' => 'Plano Mensal', 'type' => 'SUBSCRIPTION']];

        $this->send($this->salePayload('paid', $recurring))->assertOk();
        $user = User::findByEmail('ana@email.com');
        $this->assertTrue($user->isSubscriber());
        $this->assertSame('2027-02-10', $user->access_expires_at->toDateString());

        $this->travelTo(now()->setDate(2027, 2, 10));
        $this->send($this->salePayload('paid', $recurring + ['sale' => ['id' => 98766]]))->assertOk();
        $this->assertSame('2027-03-10', $user->fresh()->access_expires_at->toDateString());

        // Repetição do mesmo pagamento não estende de novo.
        $this->send($this->salePayload('paid', $recurring + ['sale' => ['id' => 98766]]))->assertOk();
        $this->assertSame('2027-03-10', $user->fresh()->access_expires_at->toDateString());
    }

    protected function subscriptionPayload(int $saleId = 98765): array
    {
        return $this->salePayload('paid', [
            'sale' => ['id' => $saleId],
            'product' => ['name' => 'Vencendo Concursos — Assinatura Premium Recorrente', 'type' => 'SUBSCRIPTION'],
        ]);
    }

    protected function lifetimePayload(string $status = 'paid'): array
    {
        return $this->salePayload($status, [
            'sale' => ['id' => 55001],
            'product' => ['name' => 'Assinatura Vitalícia Vencendo Concursos', 'type' => 'TRANSACTION'],
        ]);
    }

    public function test_lifetime_subscription_sold_as_product_has_no_expiration(): void
    {
        Notification::fake();
        $course = $this->course();

        $this->send($this->lifetimePayload())->assertOk()->assertJson(['status' => 'processed']);

        $user = User::findByEmail('ana@email.com');
        $this->assertTrue($user->isSubscriber());
        $this->assertNull($user->access_expires_at);
        $this->assertSame(1, Course::count());
        Notification::assertSentTo($user, SetPasswordNotification::class);

        $this->travel(5)->years();
        $this->assertTrue($user->fresh()->hasPaidAccessToCourse($course));

        $this->send($this->lifetimePayload('refunded'))->assertOk();
        $this->assertFalse($user->fresh()->hasActiveSubscription());
    }

    public function test_monthly_subscriber_upgrading_to_lifetime_keeps_it_after_monthly_events(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ana@email.com', 'role' => 'subscriber', 'access_expires_at' => now()->addDays(10), 'last_login_at' => now()]);

        $this->send($this->lifetimePayload())->assertOk();
        $this->assertNull($user->fresh()->access_expires_at);
        Notification::assertSentToTimes($user, SubscriptionActivatedNotification::class, 1);
        $this->assertStringContainsString('vitalício', implode(' ', (new SubscriptionActivatedNotification)->toMail($user->fresh())->introLines));

        // Mensalidade ainda ativa na Greenn: nem o pagamento nem o reembolso dela mexem no vitalício.
        $this->send($this->subscriptionPayload())->assertOk();
        $this->send(['currentStatus' => 'refunded'] + $this->subscriptionPayload())->assertOk();

        $this->assertTrue($user->fresh()->hasLifetimeSubscription());
        $this->assertStringContainsString('acesso mantido', WebhookEvent::where('event_id', 'sale:98765:refunded')->value('error_message'));
    }

    public function test_single_course_with_lifetime_in_the_name_does_not_unlock_everything(): void
    {
        Notification::fake();

        $this->send($this->salePayload('paid', ['product' => ['name' => 'Curso INSS - acesso vitalício']]))->assertOk();

        $this->assertTrue(User::findByEmail('ana@email.com')->isStudent());
    }

    public function test_existing_user_who_never_logged_in_gets_first_access_email(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ana@email.com', 'role' => 'subscriber', 'access_expires_at' => now()->subDay(), 'last_login_at' => null]);

        $this->send($this->subscriptionPayload())->assertOk();

        Notification::assertSentTo($user, SetPasswordNotification::class);
        $this->assertTrue($user->fresh()->hasActiveSubscription());
    }

    public function test_logged_in_user_gets_subscription_activated_email_only_on_activation(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'ana@email.com', 'role' => 'student', 'last_login_at' => now()->subWeek()]);

        $this->send($this->subscriptionPayload())->assertOk();

        $this->assertTrue($user->fresh()->isSubscriber());
        Notification::assertSentToTimes($user, SubscriptionActivatedNotification::class, 1);
        Notification::assertNotSentTo($user, SetPasswordNotification::class);

        // Renovação do mês seguinte, com a assinatura em dia: sem e-mail.
        $this->send($this->subscriptionPayload(98766))->assertOk();
        Notification::assertSentToTimes($user, SubscriptionActivatedNotification::class, 1);
    }

    public function test_logged_in_student_buying_new_course_gets_course_email(): void
    {
        Notification::fake();
        $this->course();
        $user = User::factory()->create(['email' => 'ana@email.com', 'role' => 'student', 'last_login_at' => now()->subWeek()]);

        $this->send($this->salePayload())->assertOk();

        Notification::assertSentTo($user, CourseAccessGrantedNotification::class);
        Notification::assertNotSentTo($user, SetPasswordNotification::class);
    }

    public function test_simultaneous_request_hitting_unique_key_is_retried_instead_of_500(): void
    {
        Notification::fake();
        $this->course();
        $raced = false;

        // Simula a requisição "irmã" (venda x contrato) gravando o mesmo contato no meio do caminho.
        CrmContact::creating(function (CrmContact $contact) use (&$raced): void {
            if (! $raced) {
                $raced = true;
                DB::table('crm_contacts')->insert(['email' => $contact->email, 'follow_up_status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->send($this->salePayload())->assertOk()->assertJson(['status' => 'processed']);

        $this->assertTrue($raced);
        $this->assertSame(1, WebhookEvent::count());
        $this->assertSame(1, CrmContact::count());
        $this->assertNotNull(User::findByEmail('ana@email.com'));
    }

    public function test_new_endpoint_gets_unique_token_slug_and_guessed_driver(): void
    {
        $hotmart = WebhookEndpoint::create(['name' => 'Hotmart']);
        $greenn2 = WebhookEndpoint::create(['name' => 'Greenn']);

        $this->assertSame('generic', $hotmart->driver);
        $this->assertSame('hotmart', $hotmart->slug);
        $this->assertSame('greenn', $greenn2->driver);
        $this->assertSame('greenn-2', $greenn2->slug);
        $this->assertNotSame($hotmart->token, $greenn2->token);
    }

    public function test_generic_endpoint_grants_and_revokes(): void
    {
        Notification::fake();
        $course = $this->course();
        $endpoint = WebhookEndpoint::create(['name' => 'Kiwify']);
        $payload = ['status' => 'paid', 'sale_id' => 'K1', 'email' => 'bia@email.com', 'name' => 'Bia', 'product_name' => $course->name];

        $this->postJson('/webhooks/in/'.$endpoint->token, $payload)->assertOk()->assertJson(['status' => 'processed']);
        $this->assertDatabaseHas('student_courses', ['course_id' => $course->id, 'source' => 'kiwify']);

        $this->postJson('/webhooks/in/'.$endpoint->token, ['status' => 'refunded'] + $payload)->assertOk();
        $this->assertDatabaseMissing('student_courses', ['course_id' => $course->id]);
    }

    public function test_admin_can_open_integrations_and_crm_pages(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        CrmContact::create(['email' => 'x@email.com', 'name' => 'X', 'last_status' => CrmStatus::ABANDONED_CART]);

        $this->actingAs($admin)->get('/admin/webhook-endpoints')->assertOk()->assertSee('Greenn');
        $this->actingAs($admin)->get('/admin/webhook-endpoints/'.$this->endpoint()->id.'/edit')->assertOk()->assertSee($this->endpoint()->token);
        $this->actingAs($admin)->get('/admin/webhook-endpoints/create')->assertOk();
        $this->actingAs($admin)->get('/admin/crm-contacts')->assertOk()->assertSee('Carrinho abandonado');
        $this->actingAs($admin)->get('/admin/crm-contacts/'.CrmContact::first()->id.'/edit')->assertOk();
    }
}
