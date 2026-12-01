<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use App\Models\CertificateSignature;
use App\Models\File;
use App\Models\Organization;
use App\Services\PdfDocumentRenderer;
use App\Services\PdfWatermark;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Spec 021 (T016; research R8; FR-009, FR-010, D-CER-05): PDF del
 * certificado de tratamiento y disposición, con la plantilla
 * `resources/views/pdf/certificate.blade.php` sobre la base común
 * (`PdfDocumentRenderer`: carta, "Página X de Y", hora de Bogotá, disco
 * `manifests` con `entity_type = CERTIFICATE`).
 *
 * Se arma UNA vez, al emitir, con la instantánea congelada del certificado
 * (`CertificateService::snapshot()`), no con datos vivos. El pie lleva la
 * huella de contenido (sha256 del JSON canónico de la instantánea, como
 * `ManifestLoadCanonical::contentHash`). El QR (R12) lleva la URL pública de
 * verificación `{frontend}/verificar/{token}`.
 *
 * Instancia (no estática) para poder sustituirla en los tests: un fallo al
 * renderizar revierte la emisión y no consume número (FR-008).
 */
class CertificatePdfRenderer
{
    public const ENTITY_TYPE = 'CERTIFICATE';

    public const CATEGORY_PDF = 'CERTIFICATE_PDF';

    public const CATEGORY_SIGNATURE = 'SIGNATURE';

    /**
     * Spec 029 (Clarifications 9 y 16): orientación de los certificados que
     * se emiten. El usuario eligió la carta **vertical** (2026-11-30) tras
     * comparar ambas; la variante `landscape` se conserva para quien la
     * pida explícitamente.
     */
    public const ORIENTATION = 'portrait';

    /** @var list<string> */
    public const ORIENTATIONS = ['landscape', 'portrait'];

    /** B7: el logo del gestor se decodifica solo hasta este tamaño (bytes)… */
    public const LOGO_MAX_BYTES = 2 * 1024 * 1024;

    /** …y estas dimensiones (píxeles por lado); si se pasa, va la razón social. */
    public const LOGO_MAX_DIMENSION_PX = 2000;

    /**
     * Spec 029 (FR-006 a FR-008; Clarifications 5 a 10): página horizontal,
     * encabezado con el logo del gestor (o su razón social) y EcoLink
     * pequeño, cabecera en grilla (gestor; generador y sede; solicitud;
     * transportador; número, emisión con hora y QR), residuos a todo el
     * ancho y las tres firmas lado a lado.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, string>  $signatureDataUris  casilla => data-URI PNG del trazo
     */
    public function html(array $snapshot, array $signatureDataUris, string $verificationUrl, string $contentHash, ?string $gestorLogoDataUri = null, string $orientation = self::ORIENTATION): string
    {
        if (! in_array($orientation, self::ORIENTATIONS, true)) {
            throw new InvalidArgumentException('Orientación del certificado no soportada.');
        }

        foreach ([...array_values($signatureDataUris), ...($gestorLogoDataUri === null ? [] : [$gestorLogoDataUri])] as $uri) {
            if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/]+={0,2}$#', $uri)) {
                throw new InvalidArgumentException('Las imágenes del PDF deben ser data-URI PNG generados por el servidor.');
            }
        }

        $qrDataUri = app(CertificateQrCode::class)->dataUri($verificationUrl);

        if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/]+={0,2}$#', $qrDataUri)) {
            throw new InvalidArgumentException('El QR debe ser un data-URI PNG generado por el servidor.');
        }

        return view('pdf.certificate', [
            'snapshot' => $snapshot,
            'signatureDataUris' => $signatureDataUris,
            'gestorLogoDataUri' => $gestorLogoDataUri,
            'qrDataUri' => $qrDataUri,
            'verificationUrl' => $verificationUrl,
            'groupedHash' => trim(chunk_split($contentHash, 8, ' ')),
            // Clarification 10: dd/mm/aaaa hh:mm en hora de Bogotá.
            'issuedAt' => PdfDocumentRenderer::local($snapshot['issued_at'] ?? null),
            'logoPath' => 'file://'.PdfWatermark::logoPath(),
            'portrait' => $orientation === 'portrait',
        ])->render();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, string>  $signatureDataUris
     */
    public function render(array $snapshot, array $signatureDataUris, string $verificationUrl, string $contentHash, ?string $gestorLogoDataUri = null, string $orientation = self::ORIENTATION): string
    {
        return PdfDocumentRenderer::renderPdf($this->html($snapshot, $signatureDataUris, $verificationUrl, $contentHash, $gestorLogoDataUri, $orientation), $orientation);
    }

    /**
     * Spec 029 (FR-008, Clarification 8): logo del gestor
     * (`organizations.logo_file_id`) como PNG recodificado por el servidor
     * (GD, sin metadatos); null si no tiene, no se lee, no es una imagen o
     * se pasa de {@see self::LOGO_MAX_BYTES} o {@see self::LOGO_MAX_DIMENSION_PX}
     * (B7: se mide con `getimagesizefromstring` antes de decodificar).
     */
    public static function gestorLogoDataUri(int $organizationId): ?string
    {
        $fileId = Organization::query()->whereKey($organizationId)->value('logo_file_id');
        $file = $fileId === null ? null : File::query()->find($fileId);

        if ($file === null || ! in_array($file->mime_type, ['image/png', 'image/jpeg'], true)) {
            return null;
        }

        try {
            $bytes = Storage::disk($file->storage_provider)->get($file->storage_path);
            $size = $bytes === null || strlen($bytes) > self::LOGO_MAX_BYTES ? false : @getimagesizefromstring($bytes);
            $fits = $size !== false && $size[0] > 0 && $size[1] > 0
                && $size[0] <= self::LOGO_MAX_DIMENSION_PX && $size[1] <= self::LOGO_MAX_DIMENSION_PX
                && in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true);
            $image = $fits ? @imagecreatefromstring($bytes) : false;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if ($image === false) {
            return null;
        }

        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /**
     * Spec 029 (code-review 5, B4; N2): bytes del trazo guardado de una
     * firma, o null si no se pudieron leer (sin archivo, archivo ausente o
     * error del disco). Si los bytes son los firmados lo decide quien llama
     * ({@see self::traceMatches()}).
     */
    public static function signatureBytes(CertificateSignature $signature): ?string
    {
        $file = $signature->signatureFile;

        if ($file === null) {
            return null;
        }

        try {
            $bytes = Storage::disk($file->storage_provider)->get($file->storage_path);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return $bytes;
    }

    /** B4: el trazo leído es el firmado (`signature_sha256`, con `hash_equals`). */
    public static function traceMatches(CertificateSignature $signature, string $bytes): bool
    {
        return hash_equals((string) $signature->signature_sha256, hash('sha256', $bytes));
    }

    /** Kg con 3 decimales a la colombiana ("1.234,500"). */
    public static function kg(mixed $value): string
    {
        return $value === null || $value === '' ? '—' : number_format((float) $value, 3, ',', '.');
    }

    /** `YYYY-MM-DD` (o fecha y hora) como `dd/mm/aaaa` en hora de Bogotá; "—" sin valor. */
    public static function date(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        // Una fecha de negocio sin hora (fechas de tratamiento) no se convierte de zona.
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return Carbon::createFromFormat('Y-m-d', $value)->format('d/m/Y');
        }

        return Carbon::parse($value)->setTimezone(PdfDocumentRenderer::DISPLAY_TIMEZONE)->format('d/m/Y');
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function storePdf(Certificate $certificate, string $code, string $bytes, array $metadata): File
    {
        return self::store($certificate, self::CATEGORY_PDF, $bytes, 'certificado', 'pdf', 'application/pdf', "{$code}.pdf", $metadata);
    }

    /** Spec 029: trazo de la firma de una casilla. */
    public static function storeSignature(Certificate $certificate, string $slot, string $pngBytes): File
    {
        return self::store($certificate, self::CATEGORY_SIGNATURE, $pngBytes, 'firma', 'png', 'image/png', 'firma-'.strtolower($slot).'.png', ['slot' => $slot]);
    }

    public static function verifiedBytes(Certificate $certificate): ?string
    {
        return PdfDocumentRenderer::verifiedBytes($certificate->pdfFile, $certificate->pdf_sha256);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function store(Certificate $certificate, string $category, string $bytes, string $prefix, string $extension, string $mime, string $originalName, array $metadata): File
    {
        return PdfDocumentRenderer::store(
            entityType: self::ENTITY_TYPE,
            entityId: $certificate->id,
            tenantOrganizationId: $certificate->tenant_organization_id,
            folderOrganizationId: $certificate->gestor_organization_id,
            documentUuid: $certificate->uuid,
            documentCreatedAt: $certificate->created_at,
            category: $category,
            bytes: $bytes,
            prefix: $prefix,
            extension: $extension,
            mime: $mime,
            originalName: $originalName,
            metadata: $metadata,
        );
    }
}
