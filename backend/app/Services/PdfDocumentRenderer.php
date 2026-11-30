<?php

namespace App\Services;

use App\Models\File;
use Barryvdh\DomPDF\Facade\Pdf;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 015 (T006, research R6, aclaración 6): lo común de los PDF de
 * documentos de EcoLink, extraído de `ManifestLoadPdfRenderer` (spec 013) para
 * que el manifiesto de descargue use la misma base sin duplicarla:
 *
 *   - `renderPdf()`: dompdf endurecido (`config/dompdf.php`), hoja carta
 *     (vertical, o apaisada para el certificado de la spec 029) y el
 *     "Página X de Y" con `page_text`;
 *   - la marca de agua en mosaico la pone la plantilla con el parcial
 *     `pdf.partials.watermark` (`PdfWatermark`), antes de llegar aquí;
 *   - `store()`: guarda los bytes una sola vez en el disco `manifests` con su
 *     huella SHA-256 y registra la fila `files` con el `entity_type` del
 *     documento (`MANIFEST_LOAD`, `MANIFEST_UNLOAD`, …);
 *   - `verifiedBytes()`: devuelve los bytes solo si coinciden con la huella
 *     protegida del documento y con la fila `files`;
 *   - `local()`: horas siempre en hora de Bogotá.
 */
final class PdfDocumentRenderer
{
    /** Spec 014 (FR-027, aclaración 11). */
    public const DISPLAY_TIMEZONE = 'America/Bogota';

    /**
     * Arma el PDF del HTML de la plantilla. El total de páginas no existe en
     * CSS para dompdf (counter(pages) sale en 0); `page_text` lo sustituye
     * cuando ya están todas las páginas. Va a la derecha de la segunda línea
     * del pie (márgenes del @page: 14 mm a los lados, 22 mm abajo; pie a
     * 16 mm bajo el contenido, 12 mm de alto), medido sobre el tamaño real
     * de la hoja.
     *
     * Spec 029 (Clarification 9): `$orientation = 'landscape'` para el
     * certificado (carta horizontal); los demás documentos, `portrait`.
     */
    public static function renderPdf(string $html, string $orientation = 'portrait'): string
    {
        Filesystem::ensureDirectoryExists(storage_path('fonts'));
        Filesystem::ensureDirectoryExists(storage_path('app/dompdf-tmp'));

        $pdf = Pdf::loadHTML($html)->setPaper('letter', $orientation);
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $size = 7.5;
        $millimetre = 72 / 25.4;
        $widest = $dompdf->getFontMetrics()->getTextWidth('Página 999 de 999', $font, $size);
        $footerTop = $canvas->get_height() - 22 * $millimetre + 16 * $millimetre - 12 * $millimetre;
        $canvas->page_text($canvas->get_width() - 14 * $millimetre - $widest, $footerTop + 4 + $size * 1.15, 'Página {PAGE_NUM} de {PAGE_COUNT}', $font, $size, [0.29, 0.333, 0.388]);

        return $pdf->output();
    }

    /**
     * Guarda un artefacto del documento (PDF final o imagen de firma) y su
     * fila `files`. Ruta siempre generada por el servidor (spec 013, R9):
     * `manifests/{folderOrganizationId}/{yyyy}/{documentUuid}/{prefijo}-{uuid}.{ext}`.
     * Si la fila falla, borra el archivo escrito.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function store(
        string $entityType,
        int $entityId,
        ?int $tenantOrganizationId,
        int|string $folderOrganizationId,
        string $documentUuid,
        ?DateTimeInterface $documentCreatedAt,
        string $category,
        string $bytes,
        string $prefix,
        string $extension,
        string $mime,
        string $originalName,
        array $metadata = [],
    ): File {
        $uuid = (string) Str::uuid();
        $year = ($documentCreatedAt ?? Carbon::now())->format('Y');
        $storedFilename = "{$prefix}-{$uuid}.{$extension}";
        $path = "manifests/{$folderOrganizationId}/{$year}/{$documentUuid}/{$storedFilename}";
        $disk = self::disk();

        Storage::disk($disk)->put($path, $bytes);

        try {
            return File::query()->create([
                'tenant_organization_id' => $tenantOrganizationId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'file_category' => $category,
                'original_filename' => $originalName,
                'stored_filename' => $storedFilename,
                'file_extension' => $extension,
                'mime_type' => $mime,
                'file_size_bytes' => strlen($bytes),
                'file_hash_sha256' => hash('sha256', $bytes),
                'storage_provider' => $disk,
                'storage_path' => $path,
                'visibility_level' => 'INTERNAL',
                'version_number' => 1,
                'uploaded_at' => now(),
                'is_active' => true,
                'metadata' => $metadata,
            ]);
        } catch (Throwable $exception) {
            self::deleteWritten($path);

            throw $exception;
        }
    }

    /**
     * Spec 013, cuarta ronda (M2): los bytes guardados, solo si coinciden con
     * la huella del documento (protegida por su trigger) y con la fila
     * `files`. Null si falta el archivo o la huella no coincide.
     */
    public static function verifiedBytes(?File $file, ?string $documentPdfSha256): ?string
    {
        if ($file === null || $documentPdfSha256 === null) {
            return null;
        }

        $bytes = Storage::disk($file->storage_provider)->get($file->storage_path);

        if ($bytes === null) {
            return null;
        }

        $hash = hash('sha256', $bytes);

        return hash_equals($documentPdfSha256, $hash) && hash_equals((string) $file->file_hash_sha256, $hash) ? $bytes : null;
    }

    /** Borra un archivo escrito cuya transacción se revirtió (spec 013, R1.1). */
    public static function deleteWritten(string $path): void
    {
        try {
            Storage::disk(self::disk())->delete($path);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public static function disk(): string
    {
        return (string) config('filesystems.manifests_disk', 'manifests');
    }

    /** Spec 014 (FR-027): siempre en hora de Bogotá; "—" sin valor. */
    public static function local(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return Carbon::parse($value)->setTimezone(self::DISPLAY_TIMEZONE)->format('d/m/Y H:i');
    }
}
