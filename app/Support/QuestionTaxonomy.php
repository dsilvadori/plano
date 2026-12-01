<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Normaliza matéria e assunto das questões para os filtros. Os dados importados
 * trazem variações do mesmo nome (ex.: "Língua Portuguesa (Português)",
 * "Operações com Frações - Parte IV", "Classes de Palavras").
 */
class QuestionTaxonomy
{
    public static function subject(?string $subject): ?string
    {
        $subject = self::clean($subject);

        if ($subject === null) {
            return null;
        }

        // "Língua Portuguesa (Português)" → "Língua Portuguesa"
        $subject = trim((string) preg_replace('/\s*\([^)]*\)\s*$/u', '', $subject));

        return $subject !== '' ? $subject : null;
    }

    public static function topic(?string $topic): ?string
    {
        $topic = self::clean($topic);

        if ($topic === null) {
            return null;
        }

        // Remove sufixos de parte/aula: "Operações com Frações - Parte IV", "Mozilla Firefox - Aula 06".
        $topic = (string) preg_replace('/\s*[-–—]\s*(parte|aula)\s+[\wIVX]+\s*$/iu', '', $topic);
        // Remove numeração romana final: "Procedimentos Internet III".
        $topic = (string) preg_replace('/\s+(I|II|III|IV|V|VI|VII|VIII|IX|X)\s*$/u', '', $topic);
        // Remove numeração com zero à esquerda: "Microsoft Edge 02" (preserva "Windows 10").
        $topic = (string) preg_replace('/\s+0\d\s*$/u', '', $topic);

        $topic = trim($topic, " \t-–—.");

        return $topic !== '' ? $topic : null;
    }

    /**
     * Chave de comparação: sem acento, minúscula e sem pontuação.
     */
    public static function key(?string $value): string
    {
        return Str::of((string) $value)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->squish()
            ->value();
    }

    protected static function clean(?string $value): ?string
    {
        $value = Str::of((string) $value)->replace("\u{00A0}", ' ')->squish()->value();

        return $value !== '' ? $value : null;
    }
}
