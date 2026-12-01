<?php

namespace App\Support;

/**
 * Telefone brasileiro (WhatsApp). Gravado só com DDD + número, sem o 55:
 * "(11) 94783-8693" → "11947838693".
 */
class Phone
{
    public static function normalize(?string $value): string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $value);

        // Remove o código do país quando vier junto (55 + DDD + número).
        if (strlen($digits) >= 12 && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }

    /**
     * Telefone com DDD válido: celular (9 dígitos começando com 9) ou fixo (8 dígitos,
     * aceito porque o WhatsApp Business pode usar número fixo).
     */
    public static function isValid(?string $value): bool
    {
        $phone = self::normalize($value);

        if (! preg_match('/^[1-9][1-9](9\d{8}|[2-9]\d{7})$/', $phone)) {
            return false;
        }

        // Recusa números de enchimento como (11) 99999-9999 ou (11) 2222-2222.
        return ! preg_match('/^\d{2}(\d)\1+$/', $phone);
    }

    public static function format(?string $value): string
    {
        $phone = self::normalize($value);

        return match (strlen($phone)) {
            11 => sprintf('(%s) %s-%s', substr($phone, 0, 2), substr($phone, 2, 5), substr($phone, 7)),
            10 => sprintf('(%s) %s-%s', substr($phone, 0, 2), substr($phone, 2, 4), substr($phone, 6)),
            default => (string) $value,
        };
    }

    /**
     * Link para abrir a conversa no WhatsApp, ou null se o número não tiver DDD + número.
     */
    public static function whatsappUrl(?string $value): ?string
    {
        $phone = self::normalize($value);

        return in_array(strlen($phone), [10, 11], true) ? 'https://wa.me/55'.$phone : null;
    }
}
