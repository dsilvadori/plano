<?php

namespace App\Webhooks\Drivers;

use App\Support\CrmStatus;
use App\Webhooks\PurchaseEvent;
use Illuminate\Support\Str;

/**
 * Tutory: aceita o formato antigo (event_id / purchase.*) e o novo (evento / produto / metadados).
 */
class TutoryDriver implements WebhookDriver
{
    public function toPurchaseEvent(array $payload): PurchaseEvent
    {
        $purchase = $payload['purchase'] ?? [];
        $approved = $this->isApproved($payload);

        return new PurchaseEvent(
            action: $approved ? PurchaseEvent::GRANT : PurchaseEvent::IGNORE,
            eventId: $this->string($payload['event_id'] ?? $payload['id'] ?? $payload['sessao'] ?? null),
            eventType: (string) ($payload['event_type'] ?? $payload['type'] ?? $payload['evento'] ?? ($purchase['status'] ?? '')),
            customer: $this->customerData($payload),
            productId: $this->string($purchase['product_id'] ?? data_get($payload, 'product.id') ?? data_get($payload, 'produto.id')),
            productName: (string) (
                data_get($payload, 'purchase.product_name')
                ?? data_get($payload, 'product.name')
                ?? data_get($payload, 'produto.nome')
                ?? ''
            ),
            purchaseId: $this->string($purchase['id'] ?? $payload['id'] ?? null),
            customerId: $this->string(
                $payload['customer_id']
                ?? data_get($payload, 'metadados.assinatura_id')
                ?? $payload['sessao']
                ?? null
            ),
            subscription: $this->isSubscriptionPayload($payload),
            crmStatus: $approved ? CrmStatus::PAID : $this->crmStatus($payload),
        );
    }

    protected function crmStatus(array $payload): string
    {
        $text = Str::lower(implode(' ', array_filter([
            $payload['event_type'] ?? null,
            $payload['type'] ?? null,
            $payload['evento'] ?? null,
            data_get($payload, 'purchase.status'),
            is_string($payload['status'] ?? null) ? $payload['status'] : null,
        ], 'is_string')));

        return match (true) {
            Str::contains($text, ['abandon', 'carrinho']) => CrmStatus::ABANDONED_CART,
            Str::contains($text, ['reembols', 'refund']) => CrmStatus::REFUNDED,
            Str::contains($text, 'chargeback') => CrmStatus::CHARGEBACK,
            Str::contains($text, ['recusad', 'refused', 'declined']) => CrmStatus::REFUSED,
            Str::contains($text, ['pendente', 'pending', 'aguardando', 'waiting']) => CrmStatus::WAITING_PAYMENT,
            Str::contains($text, ['cancel']) => CrmStatus::SUBSCRIPTION_CANCELED,
            default => CrmStatus::OTHER,
        };
    }

    public function isApproved(array $payload): bool
    {
        $eventType = $payload['event_type'] ?? $payload['type'] ?? null;
        $eventName = $payload['evento'] ?? null;
        $purchaseStatus = strtolower((string) data_get($payload, 'purchase.status', $payload['status'] ?? ''));

        return in_array($eventType, ['purchase.approved', 'purchase_approved'], true)
            || $eventName === 'pagamento_aprovado'
            || in_array($purchaseStatus, ['approved', 'paid'], true);
    }

    protected function customerData(array $payload): array
    {
        return $payload['purchase']['student']
            ?? $payload['customer']
            ?? [
                'name' => $payload['nome'] ?? null,
                'email' => $payload['email'] ?? null,
                'phone' => $payload['telefone'] ?? null,
            ];
    }

    protected function isSubscriptionPayload(array $payload): bool
    {
        $productName = Str::lower(implode(' ', array_filter([
            data_get($payload, 'produto.nome'),
            data_get($payload, 'product.name'),
            data_get($payload, 'purchase.product_name'),
        ])));

        return Str::contains($productName, 'assinatura');
    }

    protected function string(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
