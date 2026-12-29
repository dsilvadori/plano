<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CrmContact;
use App\Models\StudentCourse;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEvent;
use App\Support\CrmStatus;
use App\Webhooks\PurchaseEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

/**
 * Aplica um evento de compra de qualquer plataforma: todo evento fica no histórico e no CRM;
 * só venda/assinatura paga (libera) e reembolso/chargeback (desmatricula) mexem no acesso.
 */
class PurchaseWebhookProcessor
{
    public function __construct(
        protected CourseAccessResolver $courseAccessResolver,
    ) {}

    public function process(string $provider, array $payload, PurchaseEvent $purchase, ?WebhookEndpoint $endpoint = null): WebhookEvent
    {
        // A Greenn manda venda e contrato do mesmo pagamento no mesmo instante. Se outra requisição
        // gravou o mesmo evento/contato primeiro, a chave única estoura: tenta de novo, e aí o
        // evento já processado é tratado como duplicado (sem erro 500 para a plataforma).
        try {
            return $this->processOnce($provider, $payload, $purchase, $endpoint);
        } catch (UniqueConstraintViolationException) {
            return $this->processOnce($provider, $payload, $purchase, $endpoint);
        }
    }

    protected function processOnce(string $provider, array $payload, PurchaseEvent $purchase, ?WebhookEndpoint $endpoint): WebhookEvent
    {
        $sendAccessNotification = null;

        $event = DB::transaction(function () use ($provider, $payload, $purchase, $endpoint, &$sendAccessNotification) {
            $existing = $purchase->eventId
                ? WebhookEvent::where('provider', $provider)->where('event_id', $purchase->eventId)->first()
                : null;

            // Algumas plataformas reutilizam o id do pedido em todos os eventos dele (ex.: pendente e,
            // depois, aprovado). Só um evento já processado é duplicado; um ignorado precisa ser
            // reprocessado quando chegar um evento do mesmo pedido que mexe no acesso.
            if ($existing && ($existing->status === 'processed'
                || ($existing->status === 'ignored' && $purchase->action === PurchaseEvent::IGNORE))) {
                return $existing;
            }

            $event = $existing ?: WebhookEvent::create([
                'provider' => $provider,
                'webhook_endpoint_id' => $endpoint?->id,
                'event_id' => $purchase->eventId,
                'event_type' => $purchase->eventType,
                'status' => 'received',
                'payload' => $payload,
            ]);

            $result = match ($purchase->action) {
                PurchaseEvent::GRANT => $this->grant($provider, $purchase, $sendAccessNotification),
                PurchaseEvent::REVOKE => $this->revoke($provider, $purchase),
                default => ['status' => 'ignored', 'warning' => null],
            };

            $contact = $this->recordContact($provider, $purchase);

            $event->update([
                'event_type' => $purchase->eventType,
                'status' => $result['status'],
                'processed_at' => now(),
                'payload' => $payload,
                'error_message' => $result['warning'],
                'crm_contact_id' => $contact?->id ?? $event->crm_contact_id,
            ]);

            return $event;
        });

        if ($sendAccessNotification !== null) {
            $this->sendAccessNotification($event, $sendAccessNotification);
        }

        return $event;
    }

    /**
     * @return array{status: string, warning: ?string}
     */
    protected function grant(string $provider, PurchaseEvent $purchase, ?callable &$sendAccessNotification): array
    {
        $previousUser = User::findByEmail($purchase->email());
        $existingUser = $previousUser !== null;
        $wasSubscriber = (bool) $previousUser?->isSubscriber();
        $hadActiveSubscription = (bool) $previousUser?->hasActiveSubscription();
        $becameLifetime = $purchase->isLifetimeSubscription() && ! $previousUser?->hasLifetimeSubscription();

        $user = $this->upsertUser(
            studentData: $purchase->customer,
            role: $purchase->isSubscription() ? 'subscriber' : 'student',
            customerId: $provider === 'tutory' ? $purchase->customerId : null,
        );

        $linkedCourses = collect();
        $warning = null;

        if ($user->isSubscriber() && $purchase->isLifetimeSubscription()) {
            $user->forceFill(['access_expires_at' => null])->save();
        } elseif ($user->isSubscriber()) {
            $user->renewSubscriberAccess($wasSubscriber, $purchase->subscriptionAccessUntil);
        }

        if ($user->isStudent()) {
            $courses = $this->coursesForPurchase($purchase);

            foreach ($courses as $course) {
                $studentCourse = StudentCourse::firstOrCreate(
                    ['user_id' => $user->id, 'course_id' => $course->id],
                    ['source' => $provider, 'external_purchase_id' => $purchase->purchaseId],
                );

                if ($studentCourse->wasRecentlyCreated) {
                    $linkedCourses->push($course);

                    continue;
                }

                // Nova compra do mesmo curso: renova 1 ano a partir de agora.
                // Se o acesso já tinha vencido, o aluno é avisado como num curso novo.
                $wasExpired = $studentCourse->isExpired();
                $studentCourse->renew();

                if ($wasExpired) {
                    $linkedCourses->push($course);
                }
            }

            $this->removeStaleProvisionalCourses($user, $courses, $provider, $purchase->purchaseId);
            $warning = $this->visibilityWarning($courses, $purchase->productName, $purchase->productId);
        }

        $hasAccessRole = $user->isStudent() || $user->isSubscriber();

        // Quem nunca entrou na plataforma (novo, ou cadastrado antes sem nunca ter criado a senha)
        // recebe o link de primeiro acesso; quem já usa recebe o aviso do que foi liberado.
        if ($hasAccessRole && (! $existingUser || $user->last_login_at === null)) {
            $sendAccessNotification = fn () => $user->sendSetPasswordNotification(
                Password::broker('first_access')->createToken($user),
            );
        } elseif ($user->isSubscriber() && (! $hadActiveSubscription || $becameLifetime)) {
            $sendAccessNotification = fn () => $user->sendSubscriptionActivatedNotification();
        } elseif ($user->isStudent() && $linkedCourses->isNotEmpty()) {
            $sendAccessNotification = fn () => $user->sendCourseAccessGrantedNotification($linkedCourses);
        }

        return ['status' => 'processed', 'warning' => $warning];
    }

    /**
     * Reembolso/chargeback: remove só as matrículas criadas por esta venda nesta plataforma.
     * Cursos liberados pelo admin, por planilha ou por outra compra continuam.
     *
     * @return array{status: string, warning: ?string}
     */
    protected function revoke(string $provider, PurchaseEvent $purchase): array
    {
        $user = User::findByEmail($purchase->email());

        if ($user === null) {
            return ['status' => 'processed', 'warning' => 'Reembolso recebido, mas nenhum aluno com este e-mail foi encontrado.'];
        }

        if ($user->isAdmin()) {
            return ['status' => 'processed', 'warning' => 'Reembolso de um administrador: acesso não alterado.'];
        }

        $removed = collect();

        if (filled($purchase->purchaseId)) {
            $studentCourses = StudentCourse::query()
                ->with('course:id,name')
                ->where('user_id', $user->id)
                ->where('source', $provider)
                ->where('external_purchase_id', $purchase->purchaseId)
                ->get();

            $removed = $studentCourses->map(fn (StudentCourse $studentCourse): ?string => $studentCourse->course?->name)->filter();
            StudentCourse::whereIn('id', $studentCourses->pluck('id'))->delete();
        }

        $subscriptionRevoked = false;

        // Reembolso de uma mensalidade não derruba quem tem acesso sem prazo (ex.: migrou para a vitalícia).
        $keepsLifetime = $purchase->isSubscription()
            && ! $purchase->isLifetimeSubscription()
            && $user->hasLifetimeSubscription();

        if ($keepsLifetime && $removed->isEmpty()) {
            return ['status' => 'processed', 'warning' => 'Reembolso de assinatura recebido, mas o aluno tem acesso sem prazo (vitalício): '
                .'acesso mantido. Confira o aluno e encerre manualmente, se for o caso.'];
        }

        if ($purchase->isSubscription() && $user->isSubscriber() && ! $keepsLifetime) {
            $user->forceFill(['access_expires_at' => now()])->save();
            $subscriptionRevoked = true;
        }

        if ($removed->isEmpty() && ! $subscriptionRevoked) {
            return ['status' => 'processed', 'warning' => 'ATENÇÃO: reembolso recebido, mas nenhuma matrícula desta venda '
                .'('.($purchase->purchaseId ?: 'sem id').') foi encontrada. Confira o aluno e remova o curso manualmente, se for o caso.'];
        }

        $summary = collect([
            $removed->isNotEmpty() ? 'Aluno desmatriculado de: '.$removed->implode(', ') : null,
            $subscriptionRevoked ? 'Assinatura encerrada' : null,
        ])->filter()->implode('. ');

        return ['status' => 'processed', 'warning' => $summary.'.'];
    }

    /** Atualiza o contato do CRM com a situação mais recente; sem e-mail não há contato. */
    protected function recordContact(string $provider, PurchaseEvent $purchase): ?CrmContact
    {
        $email = $purchase->email();

        if ($email === null) {
            return null;
        }

        $email = User::normalizeEmail($email);
        $contact = CrmContact::firstOrNew(['email' => $email]);
        $status = $purchase->crmStatus === CrmStatus::PAID && $purchase->isSubscription()
            ? CrmStatus::SUBSCRIPTION_PAID
            : $purchase->crmStatus;

        // Comprou depois de um carrinho abandonado/recusa: o acompanhamento é dado como convertido.
        if (in_array($status, [CrmStatus::PAID, CrmStatus::SUBSCRIPTION_PAID], true)
            && $contact->exists && in_array($contact->follow_up_status, ['new', 'contacted'], true)
            && ! in_array($contact->last_status, [CrmStatus::PAID, CrmStatus::SUBSCRIPTION_PAID], true)) {
            $contact->follow_up_status = 'converted';
        }

        // Nova situação problemática em quem já estava resolvido volta para a fila.
        if ($contact->exists && ! in_array($status, [CrmStatus::PAID, CrmStatus::SUBSCRIPTION_PAID, CrmStatus::OTHER], true)
            && $status !== $contact->last_status) {
            $contact->follow_up_status = 'new';
        }

        $contact->fill([
            'name' => filled($purchase->customer['name'] ?? null) ? $purchase->customer['name'] : $contact->name,
            'phone' => filled($purchase->customer['phone'] ?? null) ? (string) $purchase->customer['phone'] : $contact->phone,
            'user_id' => User::findByEmail($email)?->id ?? $contact->user_id,
            'last_status' => $status,
            'last_event_type' => $purchase->eventType,
            'last_provider' => $provider,
            'last_product_name' => filled($purchase->productName) ? Str::limit($purchase->productName, 250) : $contact->last_product_name,
            'last_event_at' => now(),
        ]);

        $contact->follow_up_status ??= 'new';
        $contact->save();

        return $contact;
    }

    /**
     * Roda fora da transação: uma falha de SMTP não pode desfazer a compra já registrada.
     */
    protected function sendAccessNotification(WebhookEvent $event, callable $send): void
    {
        try {
            $send();
        } catch (Throwable $exception) {
            report($exception);

            $event->update(['error_message' => collect([
                $event->error_message,
                'Falha ao enviar e-mail de acesso: '.Str::limit($exception->getMessage(), 200),
            ])->filter()->implode(' | ')]);
        }
    }

    /**
     * Alerta para o admin quando a compra não liberou nenhum curso que o aluno consiga ver
     * (produto sem curso ou combo correspondente, ou curso ainda inativo/não publicado).
     */
    protected function visibilityWarning(Collection $courses, string $productName, ?string $productId): ?string
    {
        $visible = $courses->contains(fn (Course $course): bool => $course->is_active && $course->status === 'published');

        if ($visible) {
            return null;
        }

        $product = trim($productName.' (id: '.($productId ?: '-').')');

        if ($courses->isEmpty()) {
            return "ATENÇÃO: nenhum curso liberado. Produto {$product} sem curso correspondente.";
        }

        return "ATENÇÃO: aluno vinculado a curso inativo ou não publicado ({$courses->pluck('name')->implode(', ')}). "
            ."Produto {$product}: publique o curso ou ajuste o nome do curso/combo e vincule o aluno manualmente.";
    }

    protected function coursesForPurchase(PurchaseEvent $purchase): Collection
    {
        $courses = $this->courseAccessResolver->coursesForProduct($purchase->productName);

        if ($courses->isNotEmpty()) {
            return $courses->map(
                fn (Course $course): Course => $this->courseAccessResolver->publishedEquivalentFor($course) ?? $course,
            );
        }

        return collect(array_filter([$this->createPlaceholderCourseForPurchase($purchase)]));
    }

    protected function createPlaceholderCourseForPurchase(PurchaseEvent $purchase): ?Course
    {
        $productName = trim($purchase->productName);

        if ($productName === '') {
            return null;
        }

        return Course::create([
            'name' => $productName,
            'slug' => $this->uniqueCourseSlug($productName),
            'description' => 'Curso criado automaticamente pelo webhook. Importe a planilha e ative o curso para liberar o acesso ao aluno.',
            'tutory_product_id' => $purchase->productId,
            'combo_name' => null,
            'is_active' => false,
        ]);
    }

    protected function removeStaleProvisionalCourses(User $user, Collection $courses, string $provider, ?string $purchaseId): void
    {
        if (blank($purchaseId)) {
            return;
        }

        $courseIds = $courses
            ->pluck('id')
            ->filter()
            ->values()
            ->all();

        $hasPublishedCourse = $courses->contains(fn (Course $course): bool => $course->is_active && $course->status === 'published');

        if (! $hasPublishedCourse) {
            return;
        }

        StudentCourse::query()
            ->where('user_id', $user->id)
            ->where('source', $provider)
            ->where('external_purchase_id', $purchaseId)
            ->when($courseIds !== [], fn ($query) => $query->whereNotIn('course_id', $courseIds))
            ->whereHas('course', fn ($query) => $query
                ->where('is_active', false)
                ->orWhere('status', '!=', 'published'))
            ->delete();
    }

    protected function uniqueCourseSlug(string $name): string
    {
        $baseSlug = Str::slug($name) ?: 'curso';
        $slug = $baseSlug;
        $suffix = 2;

        while (Course::where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }

    protected function upsertUser(array $studentData, string $role, ?string $customerId): User
    {
        $user = User::firstOrNewByEmail($studentData['email'] ?? null);

        if (! $user->exists) {
            $user->password = Str::password(24);
            $user->role = $role;
        } elseif (! $user->isAdmin()) {
            $user->role = $role === 'subscriber' ? 'subscriber' : $user->role;
        }

        $user->forceFill([
            'name' => $studentData['name'] ?? $user->name ?? 'Aluno Vencendo Concursos',
            'phone' => $studentData['phone'] ?? $user->phone,
            'tutory_customer_id' => $customerId ?? $user->tutory_customer_id,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        return $user;
    }
}
