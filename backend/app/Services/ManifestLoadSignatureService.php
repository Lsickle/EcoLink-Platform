<?php

namespace App\Services;

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\Person;
use App\Models\User;
use App\Policies\ManifestLoadPolicy;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Spec 013 (FR-004 a FR-008, FR-020; research R1, R3; RN-193, RN-MAN-013,
 * RN-MAN-016, RN-MAN-017, P9, P10). Registra una firma con trazo:
 *
 *   1. autoriza con `ManifestLoadPolicy::recordSignature()` (en sitio o
 *      remota; el conductor solo en sitio) -> 403;
 *   2. valida y recodifica el PNG (`SignatureImageValidator`) -> 422;
 *   3. en una transacción, con `lockForUpdate` sobre el manifiesto:
 *      `expected_version` (y el `content_hash` que vio el firmante, si lo
 *      envía) -> 409; estado Generado o Parcialmente firmado; orden
 *      encargado -> conductor; un rol solo una vez;
 *   4. guarda la imagen en `files` (SIGNATURE) e inserta la fila (solo
 *      inserción), con la hora del servidor, quién la registró, su
 *      organización, el modo (que fija el servidor), IP y user agent;
 *   5. primera firma: GENERATED -> PARTIALLY_SIGNED. Segunda:
 *      `document_hash`, PDF final (una sola vez), `signed_at`,
 *      `retention_until` y PARTIALLY_SIGNED -> SIGNED, todo en la misma
 *      transacción. Los correos salen después del commit (US3).
 *
 * Si algo falla, la transacción se revierte y se borran los archivos escritos
 * (R1.1): la firma del conductor no queda a medias ni hay archivos huérfanos.
 */
final class ManifestLoadSignatureService
{
    private const SIGNABLE_STATUSES = [ManifestLoad::STATUS_GENERATED, ManifestLoad::STATUS_PARTIALLY_SIGNED];

    private const USER_AGENT_MAX = 500;

    /**
     * @param  array{role: string, expected_version: int, signature_png: string, person_id?: int|null, signer_name?: string|null, signer_document_type?: string|null, signer_document_number?: string|null, content_hash?: string|null}  $data
     */
    public static function record(ManifestLoad $manifest, User $actor, array $data, ?string $ipAddress = null, ?string $userAgent = null): ManifestLoad
    {
        $role = $data['role'];

        abort_unless((new ManifestLoadPolicy)->recordSignature($actor, $manifest, $role), 403, $role === ManifestLoadSignature::ROLE_DRIVER
            ? 'La firma del conductor solo la registra en sitio el transportador.'
            : 'No tiene permiso para firmar este manifiesto.');

        // Cuarta ronda (M1): defensa en profundidad, además de la política.
        abort_if($actor->isPlatformStaff(), 403, 'El personal de EcoLink no firma manifiestos.');

        $captureMode = $manifest->captureModeFor($actor);

        if ($captureMode === ManifestLoadSignature::CAPTURE_REMOTE) {
            self::assertRemoteRequest($actor, $data);
        }

        $image = SignatureImageValidator::validate($data['signature_png']);
        $written = [];

        try {
            return DB::transaction(function () use ($manifest, $actor, $data, $role, $image, $captureMode, $ipAddress, $userAgent, &$written) {
                $locked = ManifestLoad::query()->whereKey($manifest->id)->lockForUpdate()->firstOrFail();

                if ((int) $data['expected_version'] !== (int) $locked->version) {
                    throw new ManifestLoadVersionConflict($locked);
                }

                if (! empty($data['content_hash']) && ! hash_equals((string) $locked->content_hash, (string) $data['content_hash'])) {
                    throw new ManifestLoadVersionConflict($locked, 'El contenido del manifiesto cambió. Recárguelo y revíselo antes de firmar.');
                }

                if (! in_array($locked->statusCode(), self::SIGNABLE_STATUSES, true) || $locked->content_hash === null) {
                    throw ValidationException::withMessages([
                        'manifest_status' => ['Solo se puede firmar un manifiesto Generado o Parcialmente firmado.'],
                    ]);
                }

                $signed = $locked->signatures()->pluck('signer_role')->all();

                if (in_array($role, $signed, true)) {
                    throw ValidationException::withMessages(['role' => ['Este rol ya firmó.']]);
                }

                if ($role === ManifestLoadSignature::ROLE_DRIVER && ! in_array(ManifestLoadSignature::ROLE_REPRESENTATIVE, $signed, true)) {
                    throw ValidationException::withMessages(['role' => ['Primero firma el encargado del Generador.']]);
                }

                $signer = self::signer($locked, $actor, $role, $data, $captureMode);
                $file = ManifestLoadPdfRenderer::storeSignature($locked, $role, $image['bytes']);
                $written[] = $file->storage_path;
                $signedAt = Carbon::now()->startOfSecond();

                $signature = new ManifestLoadSignature;
                $signature->forceFill([
                    'tenant_organization_id' => $locked->tenant_organization_id,
                    'manifest_load_id' => $locked->id,
                    'signer_role' => $role,
                    'person_id' => $signer['person_id'],
                    'is_registered_contact' => $signer['person_id'] !== null,
                    'signer_name' => $signer['name'],
                    'signer_document_type' => $signer['document_type'],
                    'signer_document_number' => $signer['document_number'],
                    'signature_file_id' => $file->id,
                    'signature_sha256' => $image['sha256'],
                    'signed_content_hash' => $locked->content_hash,
                    'signed_at' => $signedAt,
                    'recorded_by' => $actor->id,
                    'recorded_by_organization_id' => $actor->tenant_organization_id ?? $locked->carrier_organization_id,
                    'capture_mode' => $captureMode,
                    'ip_address' => $ipAddress === null ? null : Str::limit($ipAddress, 45, ''),
                    'user_agent' => $userAgent === null ? null : Str::limit($userAgent, self::USER_AGENT_MAX, ''),
                ])->save();

                $cache = $role === ManifestLoadSignature::ROLE_REPRESENTATIVE
                    ? ['generator_signed_at' => $signedAt, 'generator_signer_person_id' => $signer['person_id']]
                    : ['driver_signed_at' => $signedAt];

                if ($role === ManifestLoadSignature::ROLE_REPRESENTATIVE) {
                    return ManifestLoadWorkflowService::transition($locked, $actor, ManifestLoad::STATUS_PARTIALLY_SIGNED, authorizeActor: false, attributes: [
                        ...$cache, 'version' => $locked->version + 1,
                    ]);
                }

                return self::complete($locked, $actor, $cache, $signedAt, $written);
            });
        } catch (Throwable $exception) {
            foreach ($written as $path) {
                ManifestLoadPdfRenderer::deleteWritten($path);
            }

            throw $exception;
        }
    }

    /**
     * Cuarta ronda (decisión del usuario 2026-11-10):
     *   - B2: en la remota la huella del contenido que vio el firmante es
     *     obligatoria (si difiere, 409 en la transacción);
     *   - la remota es solo a nombre propio: un `person_id` distinto de la
     *     persona del usuario -> 422; sin persona asociada -> 422. Quinta
     *     ronda: nombre y documento salen siempre de esa persona; lo que llegue
     *     a mano se ignora (el FormRequest lo excluye).
     *
     * @param  array<string, mixed>  $data
     */
    private static function assertRemoteRequest(User $actor, array $data): void
    {
        if (empty($data['content_hash'])) {
            throw ValidationException::withMessages(['content_hash' => ['Recargue el manifiesto y revíselo antes de firmar: falta la huella del contenido.']]);
        }

        if ($actor->person_id === null) {
            throw ValidationException::withMessages(['person_id' => ['Su usuario no tiene una persona asociada (nombre y documento). Pídale al administrador de su organización que la registre para poder firmar de forma remota.']]);
        }

        if (! empty($data['person_id']) && (int) $data['person_id'] !== (int) $actor->person_id) {
            throw ValidationException::withMessages(['person_id' => ['En la firma remota solo puede firmar a su propio nombre.']]);
        }
    }

    /**
     * Segunda firma (FR-008, R1.1): huella del documento, PDF final y
     * conservación, en la misma transacción. `SIGNED` solo si el PDF quedó
     * escrito y registrado.
     *
     * @param  array<string, mixed>  $cache
     * @param  list<string>  $written
     */
    private static function complete(ManifestLoad $manifest, User $actor, array $cache, Carbon $signedAt, array &$written): ManifestLoad
    {
        $signatures = $manifest->signatures()->with(['recordedBy:id,username,person_id', 'recordedBy.person:id,full_name', 'signatureFile'])->get();
        $documentHash = ManifestLoadCanonical::documentHash(
            $manifest->content_hash,
            $signatures->map(fn (ManifestLoadSignature $signature) => ManifestLoadCanonical::signaturePayload($signature))->all(),
        );

        $bytes = ManifestLoadPdfRenderer::renderPdf($manifest->content_snapshot, self::pdfSignatures($signatures), $documentHash);
        $pdf = ManifestLoadPdfRenderer::store($manifest, $bytes, [
            // Versión con la que se dibujó este PDF (puede ser más nueva que la de la emisión).
            'template_version' => ManifestLoad::TEMPLATE_VERSION,
            'document_hash' => $documentHash,
            'content_hash' => $manifest->content_hash,
        ]);
        $written[] = $pdf->storage_path;

        $signed = ManifestLoadWorkflowService::transition($manifest, $actor, ManifestLoad::STATUS_SIGNED, authorizeActor: false, attributes: [
            ...$cache,
            'document_hash' => $documentHash,
            'pdf_file_id' => $pdf->id,
            // Cuarta ronda (M2): la huella de los bytes vive también aquí, bajo el trigger.
            'pdf_sha256' => hash('sha256', $bytes),
            'signed_at' => $signedAt,
            'retention_until' => self::retentionFrom($signedAt),
            'version' => $manifest->version + 1,
        ]);

        // US3 (R5.3): el registro del envío va en esta transacción; los correos, después del commit.
        ManifestLoadDeliveryService::queueInitial($signed);

        return $signed;
    }

    /**
     * FR-021 (R6, P6): la fecha de firma en America/Bogota más 5 años.
     */
    public static function retentionFrom(DateTimeInterface $date): string
    {
        return CarbonImmutable::instance($date)->setTimezone(ManifestLoad::RETENTION_TIMEZONE)->addYears(ManifestLoad::RETENTION_YEARS)->toDateString();
    }

    /**
     * Firmas listas para la plantilla: imagen recodificada como data-URI.
     *
     * @return list<array<string, mixed>>
     */
    public static function pdfSignatures(iterable $signatures): array
    {
        $prepared = [];

        foreach ($signatures as $signature) {
            /** @var ManifestLoadSignature $signature */
            $bytes = Storage::disk($signature->signatureFile->storage_provider)->get($signature->signatureFile->storage_path);

            $prepared[] = [
                'role' => $signature->signer_role,
                'signer_name' => $signature->signer_name,
                'signer_document_type' => $signature->signer_document_type,
                'signer_document_number' => $signature->signer_document_number,
                'is_registered_contact' => $signature->is_registered_contact,
                'signed_at' => ManifestLoadCanonical::utc($signature->signed_at),
                'capture_mode' => $signature->capture_mode,
                'recorded_by_name' => ManifestLoadCanonical::userName($signature->recordedBy),
                'image_data_uri' => 'data:image/png;base64,'.base64_encode((string) $bytes),
            ];
        }

        return $prepared;
    }

    /**
     * FR-006 / R3.3–R3.4, R3.6. Conductor: siempre su ficha (lo que mande el
     * cliente se ignora). Encargado: un contacto activo del Generador (o, en la
     * remota, la persona del propio usuario), o nombre y documento libres sin
     * crear contacto ("no registrado como contacto").
     *
     * @param  array<string, mixed>  $data
     * @return array{person_id: int|null, name: string, document_type: string, document_number: string}
     */
    private static function signer(ManifestLoad $manifest, User $actor, string $role, array $data, string $captureMode): array
    {
        if ($role === ManifestLoadSignature::ROLE_DRIVER) {
            $person = $manifest->transportPersonnel()->with('person')->first()?->person
                ?? throw ValidationException::withMessages(['role' => ['El conductor del manifiesto no tiene ficha de persona.']]);

            return self::fromPerson($person);
        }

        // Quinta ronda: en la remota firma siempre la persona del propio usuario.
        if ($captureMode === ManifestLoadSignature::CAPTURE_REMOTE) {
            $person = Person::query()->find((int) $actor->person_id);

            if ($person === null || ! $person->is_active) {
                throw ValidationException::withMessages(['person_id' => ['Su usuario no tiene una persona activa asociada para firmar de forma remota.']]);
            }

            return self::fromPerson($person);
        }

        if (! empty($data['person_id'])) {
            $person = Person::query()->find((int) $data['person_id']);
            $isOwnPerson = $captureMode === ManifestLoadSignature::CAPTURE_REMOTE && $person !== null && (int) $actor->person_id === $person->id;
            $isContact = $person !== null && $person->organizationLinks()
                ->where('organization_id', $manifest->generatorOrganizationId())
                ->where('is_active', true)
                ->exists();

            if ($person === null || ! $person->is_active || (! $isContact && ! $isOwnPerson)) {
                throw ValidationException::withMessages(['person_id' => ['La persona indicada no es un contacto activo del Generador.']]);
            }

            return self::fromPerson($person);
        }

        return [
            'person_id' => null,
            'name' => trim((string) $data['signer_name']),
            'document_type' => (string) $data['signer_document_type'],
            'document_number' => (string) $data['signer_document_number'],
        ];
    }

    /**
     * @return array{person_id: int, name: string, document_type: string, document_number: string}
     */
    private static function fromPerson(Person $person): array
    {
        return [
            'person_id' => $person->id,
            'name' => (string) $person->full_name,
            'document_type' => (string) $person->document_type,
            'document_number' => (string) $person->document_number,
        ];
    }
}
