<?php

namespace App\Webhooks\Drivers;

use App\Support\CrmStatus;
use App\Webhooks\PurchaseEvent;

/**
 * Formato simples para plataformas sem adaptador próprio (ou via Zapier/Make/n8n):
 *
 * {
 *   "status": "paid" | "refunded" | "abandoned_cart" | "waiting_payment" | "refused",
 *             // também aceita approved, chargeback, reembolsado, abandoned, pending...
 *   "sale_id": "123",
 *   "email": "aluno@email.com", "name": "Aluno", "phone": "11999999999",
 *   "product_id": "abc", "product_name": "Nome do curso"
 * }
 */
class GenericDriver implements WebhookDriver
{
    protected const PAID = ['paid', 'approved', 'aprovado', 'aprovada', 'pago', 'paga', 'completed', 'complete'];

    protected const REFUNDED = ['refunded', 'reembolsado', 'reembolsada', 'chargeback', 'chargedback', 'canceled', 'cancelled', 'cancelado', 'cancelada'];

    public function toPurchaseEvent(array $payload): PurchaseEvent
    {
        $status = strtolower((string) $this->first($payload, ['status', 'event', 'evento', 'currentStatus']));
        $saleId = $this->first($payload, ['sale_id', 'order_id', 'purchase_id', 'transaction_id', 'id']);

        $action = match (true) {
            in_array($status, self::PAID, true) => PurchaseEvent::GRANT,
            in_array($status, self::REFUNDED, true) => PurchaseEvent::REVOKE,
            default => PurchaseEvent::IGNORE,
        };

        return new PurchaseEvent(
            action: $action,
            eventId: $this->first($payload, ['event_id']) ?? ($saleId !== null ? "{$saleId}:{$status}" : null),
            eventType: $status,
            customer: [
                'name' => $this->first($payload, ['name', 'nome', 'customer.name', 'client.name', 'buyer.name']),
                'email' => $this->first($payload, ['email', 'customer.email', 'client.email', 'buyer.email']),
                'phone' => $this->first($payload, ['phone', 'telefone', 'customer.phone', 'client.phone', 'buyer.phone']),
            ],
            productId: $this->first($payload, ['product_id', 'product.id', 'produto.id']),
            productName: (string) $this->first($payload, ['product_name', 'product.name', 'produto.nome']),
            purchaseId: $saleId,
            crmStatus: $this->crmStatus($status),
        );
    }

    protected function crmStatus(string $status): string
    {
        return match (true) {
            in_array($status, self::PAID, true) => CrmStatus::PAID,
            in_array($status, ['chargeback', 'chargedback'], true) => CrmStatus::CHARGEBACK,
            in_array($status, self::REFUNDED, true) => CrmStatus::REFUNDED,
            in_array($status, ['abandoned_cart', 'abandoned', 'checkout_abandoned', 'carrinho_abandonado', 'lead'], true) => CrmStatus::ABANDONED_CART,
            in_array($status, ['waiting_payment', 'pending', 'pendente', 'aguardando_pagamento', 'billet_printed'], true) => CrmStatus::WAITING_PAYMENT,
            in_array($status, ['refused', 'recusado', 'recusada', 'declined', 'failed'], true) => CrmStatus::REFUSED,
            default => CrmStatus::OTHER,
        };
    }

    protected function first(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = data_get($payload, $key);

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }
}
