<?php

namespace App\Services\Notifications;

use RuntimeException;

/** Spec 023 (research R3): el texto de una plantilla no se pudo armar; `reason` es un código estable. */
final class TemplateRenderException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("No se pudo armar el texto de la notificación ({$reason}).");
    }
}
