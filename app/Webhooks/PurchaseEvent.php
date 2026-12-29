<?php

namespace App\Webhooks;

use App\Support\CrmStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Evento de compra já traduzido do formato de cada plataforma (Tutory, Greenn...).
 * É o que o PurchaseWebhookProcessor entende.
 */
final class PurchaseEvent
{
    /** Libera o acesso: venda paga, assinatura paga/renovada. */
    public const GRANT = 'grant';

    /** Remove o acesso: venda reembolsada ou chargeback. */
    public const REVOKE = 'revoke';

    /** Registra o evento sem mexer no acesso (pendente, recusada, carrinho abandonado...). */
    public const IGNORE = 'ignore';

    /**
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $customer
     */
    public function __construct(
        public readonly string $action,
        public readonly ?string $eventId,
        public readonly string $eventType,
        public readonly array $customer = [],
        public readonly ?string $productId = null,
        public readonly string $productName = '',
        public readonly ?string $purchaseId = null,
        public readonly ?string $customerId = null,
        protected readonly ?bool $subscription = null,
        public readonly string $crmStatus = CrmStatus::OTHER,
        /** Até quando a assinatura fica liberada por este pagamento; null = padrão de 1 ano (Tutory). */
        public readonly ?Carbon $subscriptionAccessUntil = null,
    ) {}

    /** Produto com "assinatura" no nome vira assinante, com acesso a todos os cursos. */
    public function isSubscription(): bool
    {
        return $this->subscription ?? str_contains(mb_strtolower($this->productName), 'assinatura');
    }

    /**
     * Assinatura vitalícia: vendida como produto de pagamento único, libera todos os cursos sem prazo.
     * Só "vitalício" no nome não basta, para um curso avulso vitalício não liberar a plataforma toda.
     */
    public function isLifetimeSubscription(): bool
    {
        return $this->isSubscription()
            && str_contains(Str::lower(Str::ascii($this->productName)), 'vitalici');
    }

    public function email(): ?string
    {
        $email = trim((string) ($this->customer['email'] ?? ''));

        return $email === '' ? null : $email;
    }
}
