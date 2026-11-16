<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\Person;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\User;
use App\Policies\CollectionRoutePolicy;
use App\Policies\ManifestLoadActorContext;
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
 *      remota) -> 403. Spec 014 (T067/T068): en un recorrido, en sitio solo
 *      el Conductor/Auxiliar asignado; la remota del transportador solo
 *      Logística/ADMINISTRADOR en un reemplazo (en un original -> 422
 *      `REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED`);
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

    /** Spec 014 (US6, T068): firma remota del transportador en un original. */
    public const REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED = 'REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED';

    /**
     * Spec 016 (revisión de seguridad N1): devuelve también, decidido dentro
     * de la transacción, qué habilitó la firma remota del transportador
     * (`ManifestLoadSignatureOutcome`), para la auditoría.
     *
     * @param  array{role: string, expected_version: int, signature_png: string, person_id?: int|null, signer_name?: string|null, signer_document_type?: string|null, signer_document_number?: string|null, content_hash?: string|null}  $data
     */
    public static function record(ManifestLoad $manifest, User $actor, array $data, ?string $ipAddress = null, ?string $userAgent = null): ManifestLoadSignatureOutcome
    {
        $role = $data['role'];

        // Spec 014 (US6, T068, aclaración 32): el original siempre se firma en
        // sitio. Spec 016 (aclaración 5): salvo si se generó antes de un
        // transbordo o de un cambio de tripulación del recorrido.
        if (ManifestLoadPolicy::remoteCarrierSignatureOnOriginal($actor, $manifest, $role)) {
            throw CodedUnprocessable::because(
                self::REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED,
                'role',
                'La firma remota del transportador solo se permite en un manifiesto que se volvió a generar por una corrección o que quedó pendiente al reasignar el recorrido (transbordo o cambio de tripulación). Este manifiesto lo firma en el punto el conductor o el auxiliar del recorrido.',
            );
        }

        abort_unless((new ManifestLoadPolicy)->recordSignature($actor, $manifest, $role), 403, $role === ManifestLoadSignature::ROLE_DRIVER
            ? 'La firma del transportador la registra en el punto el conductor o el auxiliar del recorrido.'
            : 'No tiene permiso para firmar este manifiesto.');

        // Cuarta ronda (M1): defensa en profundidad, además de la política.
        abort_if($actor->isPlatformStaff(), 403, 'El personal de EcoLink no firma manifiestos.');

        $captureMode = $manifest->captureModeFor($actor, $role);

        if ($captureMode === ManifestLoadSignature::CAPTURE_REMOTE) {
            self::assertRemoteRequest($actor, $data);
        }

        $image = SignatureImageValidator::validate($data['signature_png']);
        $written = [];

        try {
            return DB::transaction(function () use ($manifest, $actor, $data, $role, $image, $captureMode, $ipAddress, $userAgent, &$written) {
                // Spec 016 (T020, revisión de seguridad B4; decisión 3): en
                // sitio, con el recorrido bloqueado (mismo orden que la
                // reasignación y la recolección: recorrido y luego
                // manifiesto), quien firma debe seguir siendo la tripulación
                // vigente; si una reasignación se confirmó entre la
                // autorización y este punto, 403.
                if ($captureMode === ManifestLoadSignature::CAPTURE_ON_SITE && $manifest->transport_route_stop_id !== null) {
                    self::assertStillCrew($manifest, $actor);
                }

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
                    // Spec 014 (T067): CONDUCTOR | AUXILIAR en la firma del transportador en sitio.
                    'signer_capacity' => $signer['capacity'],
                    'ip_address' => $ipAddress === null ? null : Str::limit($ipAddress, 45, ''),
                    'user_agent' => $userAgent === null ? null : Str::limit($userAgent, self::USER_AGENT_MAX, ''),
                ])->save();

                // Spec 016 (aclaración 18, N1): qué habilitó la firma remota
                // del transportador, con el manifiesto bloqueado. Un reemplazo
                // (aclaración 32 de la 014) tiene prioridad, como en
                // `allowsRemoteCarrierSignature()`; si no, el tramo.
                [$enabledBy, $enabledBySegmentId] = self::remoteEnablement($locked, $role, $captureMode);

                $cache = $role === ManifestLoadSignature::ROLE_REPRESENTATIVE
                    ? ['generator_signed_at' => $signedAt, 'generator_signer_person_id' => $signer['person_id']]
                    : ['driver_signed_at' => $signedAt];

                $result = $role === ManifestLoadSignature::ROLE_REPRESENTATIVE
                    ? ManifestLoadWorkflowService::transition($locked, $actor, ManifestLoad::STATUS_PARTIALLY_SIGNED, authorizeActor: false, attributes: [
                        ...$cache, 'version' => $locked->version + 1,
                    ])
                    : self::complete($locked, $actor, $cache, $signedAt, $written);

                return new ManifestLoadSignatureOutcome($result, $signature, $enabledBy, $enabledBySegmentId);
            });
        } catch (Throwable $exception) {
            foreach ($written as $path) {
                ManifestLoadPdfRenderer::deleteWritten($path);
            }

            throw $exception;
        }
    }

    /**
     * Spec 016 (aclaración 18, T020, N1): `[remote_enabled_by, segment_id]`
     * de la firma remota del transportador; `[null, null]` en otro caso.
     *
     * @return array{0: string|null, 1: int|null}
     */
    private static function remoteEnablement(ManifestLoad $locked, string $role, string $captureMode): array
    {
        if ($role !== ManifestLoadSignature::ROLE_DRIVER || $captureMode !== ManifestLoadSignature::CAPTURE_REMOTE) {
            return [null, null];
        }

        if ($locked->isReplacement()) {
            return [ManifestLoadSignatureOutcome::ENABLED_BY_REPLACEMENT, null];
        }

        $segment = $locked->reassignmentSegmentEnablingRemoteSignature();

        return $segment === null ? [null, null] : [ManifestLoadSignatureOutcome::ENABLED_BY_SEGMENT, (int) $segment->id];
    }

    /**
     * Spec 016 (T020, B4): bloquea el recorrido del manifiesto y exige que el
     * actor siga asignado (`CollectionRoutePolicy::isAssignedTo()`).
     */
    private static function assertStillCrew(ManifestLoad $manifest, User $actor): void
    {
        $routeId = TransportRouteStop::query()->whereKey($manifest->transport_route_stop_id)->value('transport_route_id');
        $route = $routeId === null ? null : TransportRoute::query()->whereKey($routeId)->lockForUpdate()->first();

        abort_unless($route !== null && CollectionRoutePolicy::isAssignedTo($actor, $route), 403, 'Ya no es la tripulación de este recorrido: la firma la registra en el punto el conductor o el auxiliar vigente.');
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

        $bytes = ManifestLoadPdfRenderer::renderPdf($manifest->content_snapshot, self::pdfSignatures($signatures), $documentHash, $manifest->isReplacement());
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
                'signer_capacity' => $signature->signer_capacity,
                'recorded_by_name' => ManifestLoadCanonical::userName($signature->recordedBy),
                'image_data_uri' => 'data:image/png;base64,'.base64_encode((string) $bytes),
            ];
        }

        return $prepared;
    }

    /**
     * FR-006 / R3.3–R3.4, R3.6. Encargado: un contacto activo del Generador
     * (o, en la remota, la persona del propio usuario), o nombre y documento
     * libres sin crear contacto ("no registrado como contacto").
     *
     * Transportador (`DRIVER`), spec 014 (T067, T068); lo que mande el
     * cliente se ignora:
     *   - en sitio en un recorrido: la persona de la ficha del PROPIO
     *     Conductor/Auxiliar, con su calidad (CONDUCTOR | AUXILIAR);
     *   - remota (reemplazo): la persona del usuario de Logística, sin calidad;
     *   - flujo sin recorrido (T070, aclaración 34): la ficha del PROPIO
     *     conductor o auxiliar de la programación, con su calidad.
     *
     * @param  array<string, mixed>  $data
     * @return array{person_id: int|null, name: string, document_type: string, document_number: string, capacity: string|null}
     */
    private static function signer(ManifestLoad $manifest, User $actor, string $role, array $data, string $captureMode): array
    {
        // Quinta ronda: en la remota firma siempre la persona del propio usuario.
        if ($captureMode === ManifestLoadSignature::CAPTURE_REMOTE) {
            $person = Person::query()->find((int) $actor->person_id);

            if ($person === null || ! $person->is_active) {
                throw ValidationException::withMessages(['person_id' => ['Su usuario no tiene una persona activa asociada para firmar de forma remota.']]);
            }

            return [...self::fromPerson($person), 'capacity' => null];
        }

        if ($role === ManifestLoadSignature::ROLE_DRIVER) {
            return self::onSiteCarrierSigner($manifest, $actor);
        }

        if (! empty($data['person_id'])) {
            $person = Person::query()->find((int) $data['person_id']);
            $isContact = $person !== null && $person->organizationLinks()
                ->where('organization_id', $manifest->generatorOrganizationId())
                ->where('is_active', true)
                ->exists();

            if ($person === null || ! $person->is_active || ! $isContact) {
                throw ValidationException::withMessages(['person_id' => ['La persona indicada no es un contacto activo del Generador.']]);
            }

            return [...self::fromPerson($person), 'capacity' => null];
        }

        return [
            'person_id' => null,
            'name' => trim((string) $data['signer_name']),
            'document_type' => (string) $data['signer_document_type'],
            'document_number' => (string) $data['signer_document_number'],
            'capacity' => null,
        ];
    }

    /**
     * T067 (aclaración 31): firmante del transportador en sitio. En un
     * recorrido, el Conductor/Auxiliar asignado firma a su propio nombre
     * (persona de su ficha ligada) y en su calidad; la política ya garantizó
     * que está asignado. T070 (aclaración 34): sin recorrido, igual con el
     * conductor o el auxiliar de la programación suelta.
     *
     * @return array{person_id: int, name: string, document_type: string, document_number: string, capacity: string}
     */
    private static function onSiteCarrierSigner(ManifestLoad $manifest, User $actor): array
    {
        // T070 (aclaración 34): sin recorrido, la tripulación es la de la
        // programación suelta (conductor y auxiliar, si lo tiene).
        $crew = $manifest->collectionRoute() ?? $manifest->transportSchedule()->first();

        // Revisión de seguridad US6, M1 (aclaración 29), defensa en
        // profundidad además de `assignablePersonnel()`: la ficha ligada debe
        // ser de la misma persona que la cuenta.
        $linked = $actor->transportPersonnel()->first();

        if ($linked !== null && TransportPersonnelUserLink::personMismatch($linked, $actor)) {
            throw CodedUnprocessable::because(
                TransportPersonnelUserLink::PERSON_MISMATCH,
                'role',
                'Su cuenta está ligada a la ficha de otra persona: no puede firmar a nombre de esa ficha. Pida al administrador que corrija el vínculo.',
            );
        }

        $personnel = CollectionRoutePolicy::assignablePersonnel($actor);
        $capacity = $personnel === null || $crew === null ? null : CollectionRouteCrew::capacityOf($crew, $personnel);
        $person = $personnel?->person()->first();

        if ($capacity === null || $person === null) {
            throw ValidationException::withMessages(['role' => [$manifest->transport_route_stop_id === null
                ? 'Su ficha no es la del conductor ni la del auxiliar de esta programación.'
                : 'Su ficha no es la del conductor ni la del auxiliar de este recorrido.']]);
        }

        return [...self::fromPerson($person), 'capacity' => $capacity];
    }

    /**
     * Spec 014 (US6, T067/T068): quién quedaría como firmante del
     * transportador si el actor firma ahora (para la vista de firma), o null
     * si no puede firmar ese rol. Nombre y documento son del propio actor
     * (su ficha o su persona), nunca de otro miembro de la tripulación.
     *
     * @return array{capture_mode: string, signer_capacity: string|null, signer_name: string, signer_document_type: string, signer_document_number: string}|null
     */
    public static function carrierSignerPreview(ManifestLoad $manifest, User $actor, ?ManifestLoadActorContext $context = null): ?array
    {
        $context = ManifestLoadActorContext::for($actor, $manifest, $context);

        if (! (new ManifestLoadPolicy)->recordSignature($actor, $manifest, ManifestLoadSignature::ROLE_DRIVER, $context)) {
            return null;
        }

        $captureMode = $manifest->captureModeFor($actor, ManifestLoadSignature::ROLE_DRIVER, $context);

        try {
            $signer = self::signer($manifest, $actor, ManifestLoadSignature::ROLE_DRIVER, [], $captureMode);
        } catch (ValidationException) {
            return null;
        }

        return [
            'capture_mode' => $captureMode,
            'signer_capacity' => $signer['capacity'],
            'signer_name' => $signer['name'],
            'signer_document_type' => $signer['document_type'],
            'signer_document_number' => $signer['document_number'],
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
