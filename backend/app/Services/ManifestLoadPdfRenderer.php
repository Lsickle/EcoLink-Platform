<?php

namespace App\Services;

use App\Models\File;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use InvalidArgumentException;

/**
 * Spec 013 (research R1, R9; FR-008, FR-009, FR-010): arma el PDF del
 * manifiesto con dompdf endurecido (`config/dompdf.php`) y lo guarda una sola
 * vez en el disco `manifests`. Nunca se regenera.
 *
 * La plantilla (`resources/views/pdf/manifest-load.blade.php`) recibe la
 * instantánea congelada, no datos vivos (FR-010).
 *
 * Plantilla v2 (2026-11-11): marca de agua en mosaico (`PdfWatermark`),
 * "Página X de Y", fila de totales de Kg y m³, y el bloque de firmas sin
 * partir entre páginas. El pie dice la versión con la que se dibujó el PDF
 * (`ManifestLoad::TEMPLATE_VERSION`), que puede ser más nueva que la de la
 * emisión guardada en la instantánea. Las firmas entran como
 * data-URI de PNG recodificados (`SignatureImageValidator`); cualquier otro
 * valor se rechaza antes de llegar a la plantilla.
 *
 * Plantilla v3 (spec 014, FR-012, FR-027, research R8): "Hora de llegada al
 * punto" (`arrived_at`, "—" en los anteriores) y "Hora de generación del
 * manifiesto" (`collected_at`) en lugar de "Fecha y hora de la recolección".
 * Todas las horas, firmas incluidas, en hora de Bogotá: se ignora el
 * `timezone` de la instantánea (aclaración 11).
 *
 * Spec 015 (T006): dompdf, "Página X de Y", el guardado con huella y la
 * verificación de bytes viven en `PdfDocumentRenderer`, común con el
 * manifiesto de descargue; esta clase conserva la plantilla del cargue.
 *
 * Aclaración 41 (T061a, M5): en un manifiesto de reemplazo esa fila se
 * rotula "Hora de recolección" (`$isReplacement`): conserva la hora de la
 * recolección original, no la de su generación. La instantánea no cambia.
 */
final class ManifestLoadPdfRenderer
{
    public const CATEGORY_PDF = 'MANIFEST_PDF';

    public const CATEGORY_SIGNATURE = 'SIGNATURE';

    /** Spec 014 (FR-027, aclaración 11). */
    public const DISPLAY_TIMEZONE = PdfDocumentRenderer::DISPLAY_TIMEZONE;

    private const ROLE_LABELS = [
        ManifestLoadSignature::ROLE_REPRESENTATIVE => 'Encargado del Generador',
        ManifestLoadSignature::ROLE_DRIVER => 'Conductor',
    ];

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $signatures
     */
    public static function renderHtml(array $snapshot, array $signatures, string $documentHash, bool $isReplacement = false): string
    {
        usort($signatures, fn (array $a, array $b) => array_search($a['role'], ManifestLoadSignature::ROLES, true) <=> array_search($b['role'], ManifestLoadSignature::ROLES, true));

        $prepared = array_map(function (array $signature) {
            if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/]+={0,2}$#', (string) ($signature['image_data_uri'] ?? ''))) {
                throw new InvalidArgumentException('La imagen de la firma debe ser un data-URI PNG generado por el servidor.');
            }

            return [
                ...$signature,
                'label' => self::label($signature),
                'signed_at_local' => self::local($signature['signed_at'] ?? null),
                'is_registered_contact' => (bool) ($signature['is_registered_contact'] ?? false),
            ];
        }, $signatures);

        return view('pdf.manifest-load', [
            'snapshot' => $snapshot,
            'signatures' => $prepared,
            'groupedHash' => trim(chunk_split($documentHash, 8, ' ')),
            'arrivedAt' => self::local($snapshot['arrived_at'] ?? null),
            'collectedAt' => self::local($snapshot['collected_at'] ?? null),
            'isReplacement' => $isReplacement,
            'logoPath' => 'file://'.resource_path('pdf/ecolink-360-logo.png'),
            'templateVersion' => ManifestLoad::TEMPLATE_VERSION,
            'totals' => self::totals($snapshot['lines'] ?? []),
        ])->render();
    }

    /**
     * Spec 014 (T067/T068): rótulo del bloque de firma. Transportador en
     * sitio: "Conductor" o "Auxiliar" según su calidad (sin calidad, firmas
     * anteriores: "Conductor"); remoto: "Transportador".
     *
     * @param  array<string, mixed>  $signature
     */
    private static function label(array $signature): string
    {
        if ($signature['role'] !== ManifestLoadSignature::ROLE_DRIVER) {
            return self::ROLE_LABELS[$signature['role']] ?? $signature['role'];
        }

        if (($signature['capture_mode'] ?? null) === ManifestLoadSignature::CAPTURE_REMOTE) {
            return 'Transportador';
        }

        return ($signature['signer_capacity'] ?? null) === CollectionRouteCrew::CAPACITY_ASSISTANT ? 'Auxiliar' : 'Conductor';
    }

    /**
     * Spec 015 (T006): la hoja carta y el "Página X de Y" los pone
     * `PdfDocumentRenderer`, común con el manifiesto de descargue.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $signatures
     */
    public static function renderPdf(array $snapshot, array $signatures, string $documentHash, bool $isReplacement = false): string
    {
        return PdfDocumentRenderer::renderPdf(self::renderHtml($snapshot, $signatures, $documentHash, $isReplacement));
    }

    /**
     * Guarda el PDF final y registra la fila `files` (MANIFEST_LOAD /
     * MANIFEST_PDF). Si la fila falla, borra el archivo escrito.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function store(ManifestLoad $manifest, string $bytes, array $metadata): File
    {
        return self::storeArtifact($manifest, self::CATEGORY_PDF, $bytes, 'manifiesto', 'pdf', 'application/pdf', "{$manifest->manifest_number}.pdf", $metadata);
    }

    /**
     * Guarda la imagen recodificada de una firma (MANIFEST_LOAD / SIGNATURE).
     */
    public static function storeSignature(ManifestLoad $manifest, string $role, string $pngBytes): File
    {
        return self::storeArtifact($manifest, self::CATEGORY_SIGNATURE, $pngBytes, 'firma-'.strtolower($role), 'png', 'image/png', "firma-{$manifest->manifest_number}-".strtolower($role).'.png', ['signer_role' => $role]);
    }

    /**
     * Cuarta ronda (M2): los bytes guardados, solo si coinciden con
     * `manifest_loads.pdf_sha256` (protegido por el trigger) y con la fila
     * `files`. Null si falta el archivo o la huella no coincide.
     */
    public static function verifiedBytes(ManifestLoad $manifest): ?string
    {
        return PdfDocumentRenderer::verifiedBytes($manifest->pdfFile, $manifest->pdf_sha256);
    }

    /** Borra un archivo escrito cuya transacción se revirtió (R1.1). */
    public static function deleteWritten(string $path): void
    {
        PdfDocumentRenderer::deleteWritten($path);
    }

    public static function disk(): string
    {
        return PdfDocumentRenderer::disk();
    }

    /**
     * Ruta siempre generada por el servidor (R9):
     * `manifests/{org}/{yyyy}/{manifest_uuid}/{prefijo}-{uuid}.{ext}`, con la
     * carpeta de la transportadora. Spec 015 (T006): lo hace `PdfDocumentRenderer`.
     *
     * @param  array<string, mixed>  $metadata
     */
    private static function storeArtifact(ManifestLoad $manifest, string $category, string $bytes, string $prefix, string $extension, string $mime, string $originalName, array $metadata): File
    {
        return PdfDocumentRenderer::store(
            entityType: 'MANIFEST_LOAD',
            entityId: $manifest->id,
            tenantOrganizationId: $manifest->tenant_organization_id,
            folderOrganizationId: $manifest->carrier_organization_id,
            documentUuid: $manifest->uuid,
            documentCreatedAt: $manifest->created_at,
            category: $category,
            bytes: $bytes,
            prefix: $prefix,
            extension: $extension,
            mime: $mime,
            originalName: $originalName,
            metadata: $metadata,
        );
    }

    /**
     * Totales de Kg y m³ de las líneas, con aritmética decimal (bcmath) para
     * no arrastrar errores de coma flotante. Null cuando ninguna línea trae el
     * valor. Las cantidades en su unidad no se suman: mezclan KG, GAL, UND…
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{count: int, weight_kg: string|null, volume_m3: string|null}
     */
    public static function totals(array $lines): array
    {
        $sum = function (string $key) use ($lines): ?string {
            $values = array_filter(array_map(fn (array $line) => $line[$key] ?? null, $lines), fn ($value) => $value !== null && $value !== '');

            return $values === [] ? null : array_reduce($values, fn (string $carry, $value) => bcadd($carry, (string) $value, 3), '0');
        };

        return ['count' => count($lines), 'weight_kg' => $sum('actual_weight_kg'), 'volume_m3' => $sum('actual_volume_m3')];
    }

    /** Spec 014 (FR-027): siempre en hora de Bogotá; "—" sin valor. */
    private static function local(mixed $value): string
    {
        return PdfDocumentRenderer::local($value);
    }
}
