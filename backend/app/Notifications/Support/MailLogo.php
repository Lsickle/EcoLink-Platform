<?php

namespace App\Notifications\Support;

use Illuminate\Mail\Message;
use WeakMap;

/**
 * Logo de EcoLink 360 en el encabezado de los correos.
 *
 * Al enviarse, el logo va incrustado en el correo (CID): Outlook y otros
 * clientes bloquean las imágenes remotas hasta que el usuario las permite,
 * las incrustadas no. El correo se renderiza dos veces (HTML y texto plano)
 * con el mismo mensaje, por eso la incrustación se guarda por mensaje y no se
 * adjunta dos veces.
 *
 * Sin mensaje (vista previa con `render()`, pruebas) se usa la URL pública.
 */
final class MailLogo
{
    public const PUBLIC_PATH = 'images/email/ecolink-360-logo.png';

    /** @var WeakMap<Message, string>|null */
    private static ?WeakMap $embedded = null;

    public static function src(mixed $message = null): string
    {
        if (! $message instanceof Message || ! is_file(public_path(self::PUBLIC_PATH))) {
            return self::url();
        }

        self::$embedded ??= new WeakMap;

        return self::$embedded[$message] ??= $message->embed(public_path(self::PUBLIC_PATH));
    }

    public static function url(): string
    {
        return rtrim((string) config('app.url'), '/').'/'.self::PUBLIC_PATH;
    }
}
