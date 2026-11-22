<?php

namespace App\Jobs\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Spec 018 (T004, research R1): piezas idénticas de los jobs de carga masiva
 * (Generadores, spec 001; Residuos, spec 018), extraídas de
 * `ProcessGeneratorBulkImportJob` sin cambio de comportamiento: la copia
 * temporal del archivo, sus rutas, la ventana de reintento y el candado por
 * carga. La configuración de intentos (`$tries`, `$maxExceptions`, `$timeout`,
 * `$backoff`) queda en cada job.
 *
 * El job debe exponer `$bulkImportUuid`.
 *
 * @property-read string $bulkImportUuid
 */
trait ProcessesBulkImportFile
{
    /**
     * Ventana de reintentos de un bloque, desde que se despacha. Hallazgo de
     * la revisión de código (2026-11-21): con 30 minutos, un bloque que
     * esperaba en la cola compartida `bulk-import` (otras cargas delante)
     * fallaba sin empezar. 6 horas cubren una cola cargada; los fallos reales
     * los sigue cortando `$maxExceptions = 3` de cada job.
     */
    public const RETRY_WINDOW_MINUTES = 360;

    /**
     * Spec 001 R10.6: un solo bloque a la vez por carga. `expireAfter` supera
     * el timeout, para que un proceso muerto no deje el candado para siempre;
     * y `releaseAfter(60)` hace que el reintento de un bloque que murió por
     * timeout (reaparece a los 90 s) espere a que el candado venza (120 s).
     * Cada `release` suma un intento, pero no cuenta para `$maxExceptions` y
     * los intentos no tienen tope: solo lo limita `retryUntil()`.
     *
     * La clave es la misma para Generadores y Residuos: el uuid es un v4
     * aleatorio (`Str::uuid()` en cada Starter, research R6), así que en la
     * práctica no se repite entre las dos tablas.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("bulk-import:{$this->bulkImportUuid}"))->releaseAfter(60)->expireAfter(120)];
    }

    /**
     * Se evalúa al despachar (va en el payload): cada bloque tiene su propia
     * ventana de `RETRY_WINDOW_MINUTES`.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(self::RETRY_WINDOW_MINUTES);
    }

    /**
     * Spec 001 R10.8: PhpSpreadsheet necesita una ruta local. La copia va a
     * `storage/app/private/tmp-bulk/{uuid}.xlsx` (se sobrescribe en cada
     * reintento) y se borra apenas termina de leerse, falle o no.
     *
     * @template T
     *
     * @param  Model  $import  carga con `uuid`, `storage_disk` y `stored_path`
     * @param  callable(string): T  $callback
     * @return T
     */
    public static function withLocalCopy(Model $import, callable $callback): mixed
    {
        if ($import->stored_path === null) {
            throw new RuntimeException("La carga {$import->uuid} ya no tiene su archivo.");
        }

        $path = self::temporaryPath($import->uuid);
        File::ensureDirectoryExists(dirname($path));

        try {
            $source = Storage::disk($import->storage_disk)->readStream($import->stored_path);
            $target = fopen($path, 'wb');
            stream_copy_to_stream($source, $target);
            fclose($target);
            if (is_resource($source)) {
                fclose($source);
            }

            return $callback($path);
        } finally {
            File::delete($path);
        }
    }

    public static function temporaryPath(string $uuid): string
    {
        return self::temporaryDirectory()."/{$uuid}.xlsx";
    }

    /** Spec 001 R10.8: directorio de las copias temporales (lo limpia `bulk-imports:purge-files`). */
    public static function temporaryDirectory(): string
    {
        return storage_path('app/private/tmp-bulk');
    }
}
