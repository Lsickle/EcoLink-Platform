<?php

namespace App\Notifications\Concerns;

/**
 * Los correos de Laravel (`MailMessage`) se renderizan como Markdown. Un texto
 * libre que escribe otra organización -- el motivo de una declinación o de una
 * corrección -- podría traer `[texto](http://…)` y llegar como un enlace real
 * con apariencia oficial de EcoLink (spec 006, T029b B4). Se escapan los
 * caracteres que el Markdown interpreta, para que el texto llegue literal.
 */
trait EscapesMarkdown
{
    private function escapeMarkdown(string $text): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+!|<>~])/', '\\\\$1', $text) ?? $text;
    }
}
