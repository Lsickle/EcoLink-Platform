<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Process;

/**
 * Spec 013 (T004, T026): extrae el texto de un PDF con Ghostscript
 * (`txtwrite`), que está en el contenedor de Sail. Sirve para comprobar que
 * DejaVu Sans deja las tildes y la ñ legibles en el PDF real, no solo en el
 * HTML. Devuelve null si Ghostscript no está instalado.
 */
final class PdfText
{
    public static function available(): bool
    {
        return Process::run(['sh', '-c', 'command -v gs'])->successful();
    }

    public static function extract(string $pdfBytes): ?string
    {
        if (! self::available()) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'pdf-text-');
        file_put_contents($path, $pdfBytes);

        try {
            $result = Process::run(['gs', '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=txtwrite', '-sOutputFile=-', $path]);

            return $result->successful() ? $result->output() : null;
        } finally {
            @unlink($path);
        }
    }

    /**
     * Texto de cada página, en orden (índice 0 = página 1). Null si
     * Ghostscript no está instalado.
     *
     * @return list<string>|null
     */
    public static function pages(string $pdfBytes): ?array
    {
        if (! self::available()) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'pdf-text-');
        file_put_contents($path, $pdfBytes);

        try {
            $count = preg_match_all('#/Type\s*/Page\b#', $pdfBytes);
            $pages = [];

            for ($page = 1; $page <= $count; $page++) {
                $result = Process::run(['gs', '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=txtwrite', "-dFirstPage={$page}", "-dLastPage={$page}", '-sOutputFile=-', $path]);
                $pages[] = $result->successful() ? $result->output() : '';
            }

            return $pages;
        } finally {
            @unlink($path);
        }
    }
}
