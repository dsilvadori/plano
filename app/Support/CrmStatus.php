<?php

namespace App\Support;

/**
 * Situação comercial do contato no mini CRM, comum a todas as plataformas.
 */
final class CrmStatus
{
    public const ABANDONED_CART = 'abandoned_cart';

    public const WAITING_PAYMENT = 'waiting_payment';

    public const REFUSED = 'refused';

    public const PAID = 'paid';

    public const REFUNDED = 'refunded';

    public const CHARGEBACK = 'chargeback';

    public const SUBSCRIPTION_PAID = 'subscription_paid';

    public const TRIALING = 'trialing';

    public const SUBSCRIPTION_UNPAID = 'subscription_unpaid';

    public const SUBSCRIPTION_CANCELED = 'subscription_canceled';

    public const OTHER = 'other';

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            self::ABANDONED_CART => 'Carrinho abandonado',
            self::WAITING_PAYMENT => 'Aguardando pagamento',
            self::REFUSED => 'Pagamento recusado',
            self::PAID => 'Venda paga',
            self::REFUNDED => 'Reembolsado',
            self::CHARGEBACK => 'Chargeback',
            self::SUBSCRIPTION_PAID => 'Assinatura paga',
            self::TRIALING => 'Assinatura em teste',
            self::SUBSCRIPTION_UNPAID => 'Assinatura não paga',
            self::SUBSCRIPTION_CANCELED => 'Assinatura cancelada',
            self::OTHER => 'Outro evento',
        ];
    }

    public static function label(?string $status): string
    {
        return self::options()[$status] ?? (string) $status;
    }

    public static function color(?string $status): string
    {
        return match ($status) {
            self::PAID, self::SUBSCRIPTION_PAID => 'success',
            self::ABANDONED_CART, self::WAITING_PAYMENT, self::TRIALING => 'warning',
            self::REFUSED, self::REFUNDED, self::CHARGEBACK, self::SUBSCRIPTION_UNPAID, self::SUBSCRIPTION_CANCELED => 'danger',
            default => 'gray',
        };
    }

    /** Acompanhamento feito pela equipe. */
    public static function followUpOptions(): array
    {
        return [
            'new' => 'Novo',
            'contacted' => 'Contatado',
            'converted' => 'Convertido',
            'lost' => 'Sem interesse',
        ];
    }
}
