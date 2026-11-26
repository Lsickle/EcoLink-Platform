<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use App\Models\File;
use App\Services\PdfDocumentRenderer;
use App\Services\PdfWatermark;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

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
     * @param  array<string, mixed>  $snapshot
     */
    public function html(array $snapshot, string $signatureDataUri, string $verificationUrl, string $contentHash): string
    {
        if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/]+={0,2}$#', $signatureDataUri)) {
            throw new InvalidArgumentException('La imagen de la firma debe ser un data-URI PNG generado por el servidor.');
        }

        $qrDataUri = app(CertificateQrCode::class)->dataUri($verificationUrl);

        if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/]+={0,2}$#', $qrDataUri)) {
            throw new InvalidArgumentException('El QR debe ser un data-URI PNG generado por el servidor.');
        }

        return view('pdf.certificate', [
            'snapshot' => $snapshot,
            'signatureDataUri' => $signatureDataUri,
            'qrDataUri' => $qrDataUri,
            'verificationUrl' => $verificationUrl,
            'groupedHash' => trim(chunk_split($contentHash, 8, ' ')),
            'issuedAt' => PdfDocumentRenderer::local($snapshot['issued_at'] ?? null),
            'expiresOn' => self::date($snapshot['expires_at'] ?? null),
            'logoPath' => 'file://'.PdfWatermark::logoPath(),
        ])->render();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public function render(array $snapshot, string $signatureDataUri, string $verificationUrl, string $contentHash): string
    {
        return PdfDocumentRenderer::renderPdf($this->html($snapshot, $signatureDataUri, $verificationUrl, $contentHash));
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

    public static function storeSignature(Certificate $certificate, string $code, string $pngBytes): File
    {
        return self::store($certificate, self::CATEGORY_SIGNATURE, $pngBytes, 'firma', 'png', 'image/png', "firma-{$code}.png", ['signer_role' => 'TECHNICAL_RESPONSIBLE']);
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
