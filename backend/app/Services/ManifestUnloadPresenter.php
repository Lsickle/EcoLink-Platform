<?php

namespace App\Services;

use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\User;
use App\Policies\ManifestUnloadPolicy;

/**
 * Spec 015 (US2, T022, contracts §2 "GET manifest-unloads"): el MDE de un
 * recorrido, armado campo por campo para la receptora, el transportador y el
 * staff. El contenido es la instantánea congelada (D9/D10: sin Generadores ni
 * otras paradas); de las firmas no sale la imagen ni el archivo, solo quién,
 * en qué calidad y cuándo.
 */
final class ManifestUnloadPresenter
{
    /** @return array<string, mixed> */
    public static function present(ManifestUnload $manifest, User $actor): array
    {
        $manifest->loadMissing([
            'manifestStatus:id,code,name',
            'signatures' => fn ($query) => $query->orderBy('id'),
            // T029 (aclaración 15): anulación y reemplazo al volver a pesar.
            'voidedBy:id,username,person_id',
            'voidedBy.person:id,full_name',
            'replacedBy:id,manifest_number',
            'replaces:id,manifest_number,replaced_by_manifest_unload_id',
        ]);
        $policy = new ManifestUnloadPolicy;

        return [
            'id' => $manifest->id,
            'manifest_number' => $manifest->manifest_number,
            'status' => $manifest->manifestStatus?->only(['code', 'name']),
            'version' => $manifest->version,
            'content_hash' => $manifest->content_hash,
            'document_hash' => $manifest->document_hash,
            'content' => $manifest->content_snapshot,
            'signed_at' => $manifest->signed_at?->toJSON(),
            'retention_until' => $manifest->retention_until?->toDateString(),
            'has_pdf' => $manifest->pdf_file_id !== null,
            'void' => $manifest->voided_at === null ? null : [
                'reason' => $manifest->void_reason,
                'voided_at' => $manifest->voided_at->toJSON(),
                'voided_by' => $manifest->voidedBy === null ? null : ['id' => $manifest->voidedBy->id, 'name' => ManifestLoadCanonical::userName($manifest->voidedBy)],
            ],
            'replaced_by' => $manifest->replacedBy === null ? null : ['id' => $manifest->replacedBy->id, 'manifest_number' => $manifest->replacedBy->manifest_number],
            'replaces' => $manifest->replaces === null ? null : ['id' => $manifest->replaces->id, 'manifest_number' => $manifest->replaces->manifest_number],
            'signatures' => $manifest->signatures->map(fn (ManifestUnloadSignature $signature) => [
                'role' => $signature->signer_role,
                'signer_name' => $signature->signer_name,
                'signer_capacity' => $signature->signer_capacity,
                'capture_mode' => $signature->capture_mode,
                'signed_at' => $signature->signed_at?->toJSON(),
            ])->values()->all(),
            'permissions' => [
                'can_sign_receiver' => $policy->recordSignature($actor, $manifest, ManifestUnloadSignature::ROLE_RECEIVER),
                'can_sign_carrier' => $policy->recordSignature($actor, $manifest, ManifestUnloadSignature::ROLE_CARRIER),
            ],
        ];
    }
}
