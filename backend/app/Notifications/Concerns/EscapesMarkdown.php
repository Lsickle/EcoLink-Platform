<?php

namespace App\Notifications\Concerns;

use App\Models\Waste;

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

    /**
     * `"Nombre" (CÓDIGO)` del residuo, escapado: nombre y código también los
     * escribe un usuario y llegan al correo de otra organización (revisión de
     * seguridad automática, 2026-11-06).
     */
    private function escapedWasteLabel(Waste $waste): string
    {
        $name = '"'.$this->escapeMarkdown($waste->name).'"';

        return $waste->code !== null ? "{$name} (".$this->escapeMarkdown($waste->code).')' : $name;
    }

    /**
     * `Nombre (CÓDIGO)` del residuo SIN escapar, para una tabla de
     * `MailBlock`, que lo escapa como HTML (plantilla EcoLink 360, 2026-11-08).
     */
    private function plainWasteLabel(Waste $waste): string
    {
        return $waste->code !== null ? "{$waste->name} ({$waste->code})" : $waste->name;
    }
}
