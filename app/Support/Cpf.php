<?php

namespace App\Support;

class Cpf
{
    /**
     * Mantém só os dígitos: "123.456.789-09" → "12345678909".
     */
    public static function normalize(?string $value): string
    {
        return (string) preg_replace('/\D/', '', (string) $value);
    }

    /**
     * Valida tamanho, sequências repetidas (000.000.000-00, 111...) e os dois dígitos verificadores.
     */
    public static function isValid(?string $value): bool
    {
        $cpf = self::normalize($value);

        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        foreach ([9, 10] as $length) {
            $sum = 0;

            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $cpf[$i] * ($length + 1 - $i);
            }

            $digit = ($sum * 10) % 11 % 10;

            if ((int) $cpf[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public static function format(?string $value): string
    {
        $cpf = self::normalize($value);

        if (strlen($cpf) !== 11) {
            return (string) $value;
        }

        return substr($cpf, 0, 3).'.'.substr($cpf, 3, 3).'.'.substr($cpf, 6, 3).'-'.substr($cpf, 9, 2);
    }

    /**
     * Versão parcialmente oculta para exibir ao próprio aluno: "***.456.789-**".
     */
    public static function mask(?string $value): string
    {
        $cpf = self::normalize($value);

        if (strlen($cpf) !== 11) {
            return '';
        }

        return '***.'.substr($cpf, 3, 3).'.'.substr($cpf, 6, 3).'-**';
    }
}
