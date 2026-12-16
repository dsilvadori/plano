<?php

namespace App\Webhooks\Drivers;

use App\Support\CrmStatus;
use App\Webhooks\PurchaseEvent;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Webhook da Greenn (https://greenn.com.br/ajuda/vendo/webhook/).
 *
 * - type "sale" (saleUpdated): currentStatus paid | refused | refunded | chargedback | waiting_payment
 * - type "contract" (contractUpdated): currentStatus paid | trialing | pending_payment | unpaid | canceled
 * - type "lead" (checkoutAbandoned): carrinho abandonado
 *
 * Todo evento vai para o histórico e para o CRM; só venda/assinatura paga e reembolso/chargeback
 * mexem na matrícula.
 */
class GreennDriver implements WebhookDriver
{
    public function toPurchaseEvent(array $payload): PurchaseEvent
    {
        $type = strtolower((string) ($payload['type'] ?? ''));
        $status = strtolower((string) ($payload['currentStatus'] ?? data_get($payload, 'sale.status') ?? ''));
        $saleId = $this->string(data_get($payload, 'sale.id') ?? data_get($payload, 'currentSale.id'));
        $contractId = $this->string(data_get($payload, 'contract.id'));

        $action = match (true) {
            $type === 'sale' && $status === 'paid' => PurchaseEvent::GRANT,
            $type === 'sale' && in_array($status, ['refunded', 'chargedback'], true) => PurchaseEvent::REVOKE,
            $type === 'contract' && $status === 'paid' => PurchaseEvent::GRANT,
            default => PurchaseEvent::IGNORE,
        };

        // A Greenn não manda id de evento. A venda paga de uma assinatura chega como "sale" e
        // como "contract" com o mesmo id de venda: a chave igual faz a segunda virar duplicada.
        $eventId = match (true) {
            $saleId !== null => "sale:{$saleId}:{$status}",
            $contractId !== null => "contract:{$contractId}:{$status}:".data_get($payload, 'contract.current_period_end', ''),
            $type === 'lead' && data_get($payload, 'lead.id') !== null => 'lead:'.data_get($payload, 'lead.id').':'.data_get($payload, 'lead.step', ''),
            default => null,
        };

        $productName = (string) data_get($payload, 'product.name', '');
        $subscription = $this->isSubscription($payload, $productName);

        return new PurchaseEvent(
            action: $action,
            eventId: $eventId,
            eventType: trim($type.'.'.($status ?: strtolower((string) ($payload['event'] ?? ''))), '.'),
            customer: [
                'name' => data_get($payload, 'client.name') ?? data_get($payload, 'lead.name'),
                'email' => data_get($payload, 'client.email') ?? data_get($payload, 'lead.email'),
                'phone' => data_get($payload, 'client.cellphone') ?? data_get($payload, 'lead.cellphone'),
            ],
            productId: $this->string(data_get($payload, 'product.id')),
            productName: $productName,
            purchaseId: $saleId ?? ($contractId !== null ? "contract:{$contractId}" : null),
            customerId: $this->string(data_get($payload, 'client.id')),
            subscription: $subscription,
            crmStatus: $this->crmStatus($type, $status),
            subscriptionAccessUntil: $subscription ? $this->subscriptionAccessUntil($payload) : null,
        );
    }

    /** Assinatura = produto recorrente da Greenn ou com "assinatura" no nome. */
    protected function isSubscription(array $payload, string $productName): bool
    {
        return strtolower((string) ($payload['type'] ?? '')) === 'contract'
            || strtoupper((string) data_get($payload, 'product.type')) === 'SUBSCRIPTION'
            || str_contains(mb_strtolower($productName), 'assinatura');
    }

    /**
     * Assinatura recorrente mensal: cada pagamento libera mais 1 mês a partir de agora.
     * Se a Greenn informar o fim do período do contrato e ele for depois, vale ele.
     */
    protected function subscriptionAccessUntil(array $payload): Carbon
    {
        $oneMonth = now()->addMonthNoOverflow();
        $periodEnd = data_get($payload, 'contract.current_period_end');

        try {
            $periodEnd = filled($periodEnd) ? Carbon::parse($periodEnd)->endOfDay() : null;
        } catch (Throwable) {
            $periodEnd = null;
        }

        return $periodEnd !== null && $periodEnd->greaterThan($oneMonth) ? $periodEnd : $oneMonth;
    }

    protected function crmStatus(string $type, string $status): string
    {
        return match ($type) {
            'lead' => CrmStatus::ABANDONED_CART,
            'sale' => match ($status) {
                'paid' => CrmStatus::PAID,
                'refused' => CrmStatus::REFUSED,
                'refunded' => CrmStatus::REFUNDED,
                'chargedback' => CrmStatus::CHARGEBACK,
                'waiting_payment' => CrmStatus::WAITING_PAYMENT,
                default => CrmStatus::OTHER,
            },
            'contract' => match ($status) {
                'paid' => CrmStatus::SUBSCRIPTION_PAID,
                'trialing' => CrmStatus::TRIALING,
                'pending_payment' => CrmStatus::WAITING_PAYMENT,
                'unpaid' => CrmStatus::SUBSCRIPTION_UNPAID,
                'canceled' => CrmStatus::SUBSCRIPTION_CANCELED,
                default => CrmStatus::OTHER,
            },
            default => CrmStatus::OTHER,
        };
    }

    protected function string(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
