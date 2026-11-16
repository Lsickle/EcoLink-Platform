<?php

namespace App\Services;

use App\Models\File;
use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use InvalidArgumentException;

/**
 * Spec 015 (US2, T021, aclaración 6, FR-014, research R6): PDF del manifiesto
 * de descargue MDE con la plantilla `resources/views/pdf/manifest-unload.blade.php`
 * sobre la base común de la 013 (`PdfDocumentRenderer`): marca de agua en
 * mosaico, "Página X de Y", hora de Bogotá, guardado con huella en el disco
 * `manifests` con `entity_type = MANIFEST_UNLOAD`. Se arma una sola vez, con
 * la instantánea congelada (no datos vivos), al completar las dos firmas.
 *
 * Las firmas entran como data-URI de PNG recodificados por
 * `SignatureImageValidator`; cualquier otro valor se rechaza.
 */
final class ManifestUnloadPdfRenderer
{
    public const CATEGORY_PDF = 'MANIFEST_PDF';

    public const CATEGORY_SIGNATURE = 'SIGNATURE';

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $signatures
     */
    public static function renderHtml(array $snapshot, array $signatures, string $documentHash): string
    {
        usort($signatures, fn (array $a, array $b) => array_search($a['role'], ManifestUnloadSignature::ROLES, true) <=> array_search($b['role'], ManifestUnloadSignature::ROLES, true));

        $prepared = array_map(function (array $signature) {
            if (! preg_match('#^data:image/png;base64,[A-Za-z0-9+/]+={0,2}$#', (string) ($signature['image_data_uri'] ?? ''))) {
                throw new InvalidArgumentException('La imagen de la firma debe ser un data-URI PNG generado por el servidor.');
            }

            return [
                ...$signature,
                'label' => self::label($signature),
                'signed_at_local' => PdfDocumentRenderer::local($signature['signed_at'] ?? null),
            ];
        }, $signatures);

        return view('pdf.manifest-unload', [
            'snapshot' => $snapshot,
            'signatures' => $prepared,
            'groupedHash' => trim(chunk_split($documentHash, 8, ' ')),
            'arrivedAt' => PdfDocumentRenderer::local($snapshot['arrived_at'] ?? null),
            'weighedAt' => PdfDocumentRenderer::local($snapshot['weighed_at'] ?? null),
            'logoPath' => 'file://'.resource_path('pdf/ecolink-360-logo.png'),
            // Spec 016 (aclaración 10): la versión del propio MDE; los ya
            // emitidos conservan la suya.
            'templateVersion' => $snapshot['template_version'] ?? ManifestUnloadIssuer::TEMPLATE_VERSION,
            'totals' => self::totals($snapshot['groups'] ?? []),
        ])->render();
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  list<array<string, mixed>>  $signatures
     */
    public static function renderPdf(array $snapshot, array $signatures, string $documentHash): string
    {
        return PdfDocumentRenderer::renderPdf(self::renderHtml($snapshot, $signatures, $documentHash));
    }

    /** Kg con 3 decimales fijos, a la colombiana ("1.234,500"); "—" sin valor. */
    public static function kg(mixed $value): string
    {
        return $value === null || $value === '' ? '—' : number_format((float) $value, 3, ',', '.');
    }

    /** Porcentaje con 2 decimales ("3,00 %"); "—" sin valor. */
    public static function percent(mixed $value): string
    {
        return $value === null || $value === '' ? '—' : number_format((float) $value, 2, ',', '.').' %';
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function store(ManifestUnload $manifest, string $bytes, array $metadata): File
    {
        return self::storeArtifact($manifest, self::CATEGORY_PDF, $bytes, 'manifiesto', 'pdf', 'application/pdf', "{$manifest->manifest_number}.pdf", $metadata);
    }

    public static function storeSignature(ManifestUnload $manifest, string $role, string $pngBytes): File
    {
        return self::storeArtifact($manifest, self::CATEGORY_SIGNATURE, $pngBytes, 'firma-'.strtolower($role), 'png', 'image/png', "firma-{$manifest->manifest_number}-".strtolower($role).'.png', ['signer_role' => $role]);
    }

    public static function verifiedBytes(ManifestUnload $manifest): ?string
    {
        return PdfDocumentRenderer::verifiedBytes($manifest->pdfFile, $manifest->pdf_sha256);
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @return array{loaded: string, declared: string, received: string, discrepancy: string}
     */
    private static function totals(array $groups): array
    {
        $sum = fn (string $key) => array_reduce($groups, fn (string $carry, array $group) => bcadd($carry, (string) ($group[$key] ?? '0'), 3), '0');

        return [
            'loaded' => $sum('loaded_weight_kg'),
            'declared' => $sum('declared_unload_kg'),
            'received' => $sum('received_weight_kg'),
            'discrepancy' => $sum('discrepancy_kg'),
        ];
    }

    /** @param  array<string, mixed>  $signature */
    private static function label(array $signature): string
    {
        if ($signature['role'] === ManifestUnloadSignature::ROLE_RECEIVER) {
            return 'Recibe en planta';
        }

        return ($signature['signer_capacity'] ?? null) === ManifestUnloadSignature::CAPACITY_AUXILIAR ? 'Auxiliar' : 'Conductor';
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function storeArtifact(ManifestUnload $manifest, string $category, string $bytes, string $prefix, string $extension, string $mime, string $originalName, array $metadata): File
    {
        return PdfDocumentRenderer::store(
            entityType: 'MANIFEST_UNLOAD',
            entityId: $manifest->id,
            tenantOrganizationId: $manifest->tenant_organization_id,
            folderOrganizationId: $manifest->receiving_organization_id,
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
}
