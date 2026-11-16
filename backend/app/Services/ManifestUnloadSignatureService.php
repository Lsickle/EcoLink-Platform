<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;
use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\Person;
use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\User;
use App\Policies\CollectionRoutePolicy;
use App\Policies\ManifestUnloadPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Módulo Manifiesto de Descargue, Fase 5 -- firma bilateral
 * (`receiver_person_id`/`driver_signer_person_id`), MISMO patrón EXACTO que
 * `ManifestLoadSignatureService` (Fase 3), con los lados renombrados:
 * "generador" -> "receptor" (organización RECEPTORA en planta del Gestor).
 *
 * "Firmar" en este sistema: un usuario autenticado AUTORIZADO de la
 * organización correspondiente marca la firma en nombre del firmante
 * registrado -- NO se exige que el `User` autenticado sea literalmente la
 * misma `Person` (mismo criterio que Fase 3).
 *
 * Spec 015 (US2, T022, aclaración 6, research R6, contracts §2): el
 * manifiesto MDE de un recorrido (`transport_route_stop_id`) se firma con
 * `record()`, con trazo y en sitio, en `manifest_unload_signatures`:
 *   1. RECEIVER: OPERACIONES (o ADMINISTRADOR) de la receptora con
 *      `unload_receptions.weigh`, a su propio nombre (su persona; sin persona
 *      -> 422). CARRIER: el Conductor/Auxiliar asignado al recorrido, con la
 *      persona de su ficha y su calidad (reglas de la 014: misma persona).
 *      Logística y el staff no firman (403);
 *   2. imagen con `SignatureImageValidator` -> 422;
 *   3. en una transacción con `lockForUpdate`: `expected_version` -> 409;
 *      estado GENERATED o PARTIALLY_SIGNED; orden RECEIVER -> CARRIER; un
 *      rol una sola vez;
 *   4. con las dos: `document_hash`, PDF inmutable una sola vez
 *      (`ManifestUnloadPdfRenderer`), `pdf_sha256`, `signed_at`,
 *      `retention_until` (firma + 5 años, supuesto R6) y SIGNED; luego
 *      `UnloadReceptionService::completeStop()` (recepción CLOSED, parada
 *      UNLOADED, `applyActualsForUnload`), todo en la misma transacción.
 * El flujo viejo (`sign()`, firmas por marca de tiempo) queda solo para los
 * manifiestos sin recorrido; cada uno rechaza al otro con 422.
 */
class ManifestUnloadSignatureService
{
    /** Spec 015 (R6): años de conservación del MDE firmado (supuesto, igual que el de cargue). */
    public const RETENTION_YEARS = 5;

    public const RETENTION_TIMEZONE = 'America/Bogota';

    private const USER_AGENT_MAX = 500;

    /** T029 (T2, aclaración 13): RECEIVER y CARRIER con la misma persona. */
    public const SAME_SIGNER = 'SAME_SIGNER';

    public const SIGNER_RECEIVER = 'RECEIVER';

    public const SIGNER_DRIVER = 'DRIVER';

    private const SIGNABLE_STATUSES = ['GENERATED', 'PARTIALLY_SIGNED'];

    /**
     * @param  string  $signerType  self::SIGNER_RECEIVER | self::SIGNER_DRIVER
     */
    public static function sign(ManifestUnload $manifestUnload, User $actor, string $signerType): ManifestUnload
    {
        if (! in_array($signerType, [self::SIGNER_RECEIVER, self::SIGNER_DRIVER], true)) {
            throw new \InvalidArgumentException("Tipo de firmante inválido: '{$signerType}'.");
        }

        // Spec 015 (T022): el manifiesto de un recorrido se firma con trazo (`record()`).
        if ($manifestUnload->transport_route_stop_id !== null) {
            throw ValidationException::withMessages([
                'signer_type' => ['Este manifiesto de descargue es de un recorrido: se firma en pantalla con la firma de cada parte.'],
            ]);
        }

        self::assertActorCanSign($manifestUnload, $actor, $signerType);

        $manifestUnload->loadMissing('manifestStatus');
        $currentCode = $manifestUnload->manifestStatus?->code;

        if (! in_array($currentCode, self::SIGNABLE_STATUSES, true)) {
            throw ValidationException::withMessages([
                'manifest_status' => ['Solo se puede firmar un manifiesto en estado Generado o Parcialmente Firmado.'],
            ]);
        }

        $signedAtColumn = $signerType === self::SIGNER_RECEIVER ? 'receiver_signed_at' : 'driver_signed_at';

        if ($manifestUnload->{$signedAtColumn} !== null) {
            throw ValidationException::withMessages([
                'signer_type' => ['Este manifiesto ya fue firmado por '.($signerType === self::SIGNER_RECEIVER ? 'el receptor' : 'el conductor').'.'],
            ]);
        }

        return DB::transaction(function () use ($manifestUnload, $actor, $signedAtColumn) {
            $manifestUnload->forceFill([$signedAtColumn => now()])->save();
            $manifestUnload->refresh();

            $bothSigned = $manifestUnload->receiver_signed_at !== null && $manifestUnload->driver_signed_at !== null;
            $targetCode = $bothSigned ? 'SIGNED' : 'PARTIALLY_SIGNED';

            return ManifestUnloadWorkflowService::transition($manifestUnload, $actor, $targetCode);
        });
    }

    /**
     * Anti-IDOR: firmar como RECEPTOR exige pertenecer a la organización
     * RECEPTORA (`receiving_organization_id`); firmar como CONDUCTOR exige
     * pertenecer a la organización del lado transportador
     * (`ManifestUnload::carrierOrganizationId()`, derivada de la
     * `unload_request` asociada -- ya cubre autotransporte, ver su
     * docblock). platform staff siempre pasa.
     *
     * Decisión del usuario (2026-10-12, hallazgo de seguridad): firmar como
     * RECEPTOR exige ADEMÁS `manifest_unloads.update`, el permiso exclusivo
     * del lado planta tras el reparto por lado (ver
     * `RolePermissionSeeder::OPERACIONES_PERMISSION_CODES`). `signer_type` lo
     * elige el cliente y LOGÍSTICA conserva `manifest_unloads.sign` para
     * firmar como conductor, así que la organización sola no bastaba: un
     * usuario LOGÍSTICA de la organización receptora podía firmar como
     * receptor. La firma del CONDUCTOR no cambia, y una misma persona con
     * ambos lados puede seguir firmando las dos.
     */
    private static function assertActorCanSign(ManifestUnload $manifestUnload, User $actor, string $signerType): void
    {
        if ($actor->isPlatformStaff()) {
            return;
        }

        $expectedOrganizationId = $signerType === self::SIGNER_RECEIVER
            ? $manifestUnload->receiving_organization_id
            : $manifestUnload->carrierOrganizationId();

        if ($expectedOrganizationId === null || $expectedOrganizationId !== $actor->tenant_organization_id) {
            $signerLabel = $signerType === self::SIGNER_RECEIVER ? 'del receptor' : 'del conductor';

            abort(403, "No tiene acceso para firmar este manifiesto en representación {$signerLabel}.");
        }

        if ($signerType === self::SIGNER_RECEIVER && ! $actor->hasPermission('manifest_unloads.update')) {
            abort(403, 'Firmar este manifiesto en representación del receptor exige gestionar el manifiesto de descargue desde la planta receptora.');
        }
    }

    /**
     * Spec 015 (T022): firma con trazo del MDE de un recorrido. Ver el
     * docblock de la clase.
     *
     * @param  array{role: string, signature_png: string, expected_version: int}  $data
     */
    public static function record(ManifestUnload $manifest, User $actor, array $data, ?string $ipAddress = null, ?string $userAgent = null): ManifestUnload
    {
        if ($manifest->transport_route_stop_id === null) {
            throw ValidationException::withMessages([
                'role' => ['Este manifiesto de descargue no es de un recorrido: se firma con el flujo de la solicitud de descargue.'],
            ]);
        }

        $role = $data['role'];

        abort_if($actor->isPlatformStaff(), 403, 'El personal de EcoLink no firma manifiestos.');
        abort_unless((new ManifestUnloadPolicy)->recordSignature($actor, $manifest, $role), 403, $role === ManifestUnloadSignature::ROLE_CARRIER
            ? 'La firma del transportador la registra en la planta el conductor o el auxiliar del recorrido.'
            : 'La firma de quien recibe la registra el personal de la planta que recibe.');

        $image = SignatureImageValidator::validate($data['signature_png']);
        $written = [];

        try {
            return DB::transaction(function () use ($manifest, $actor, $data, $role, $image, $ipAddress, $userAgent, &$written) {
                // Spec 016 (T020, revisión de seguridad B4; decisión 3): la
                // firma del transportador vuelve a comprobar, con el recorrido
                // bloqueado (antes que el MDE: mismo orden que la
                // reasignación), que el actor sigue siendo la tripulación
                // vigente; el firmante y su calidad se resuelven después.
                if ($role === ManifestUnloadSignature::ROLE_CARRIER) {
                    $route = self::routeOf($manifest);
                    $lockedRoute = $route === null ? null : TransportRoute::query()->whereKey($route->id)->lockForUpdate()->first();

                    abort_unless($lockedRoute !== null && CollectionRoutePolicy::isAssignedTo($actor, $lockedRoute), 403, 'Ya no es la tripulación de este recorrido: la firma del transportador la registra el conductor o el auxiliar vigente.');
                    $manifest->routeStop?->setRelation('transportRoute', $lockedRoute);
                }

                $signer = self::routeSigner($manifest, $actor, $role);
                $locked = ManifestUnload::query()->whereKey($manifest->id)->lockForUpdate()->firstOrFail();

                if ((int) $data['expected_version'] !== (int) $locked->version) {
                    throw new ManifestUnloadVersionConflict($locked);
                }

                $locked->loadMissing('manifestStatus');

                if (! in_array($locked->manifestStatus?->code, self::SIGNABLE_STATUSES, true) || $locked->content_hash === null) {
                    throw ValidationException::withMessages(['manifest_status' => ['Solo se puede firmar un manifiesto Generado o Parcialmente firmado.']]);
                }

                $signed = $locked->signatures()->pluck('signer_role')->all();

                if (in_array($role, $signed, true)) {
                    throw ValidationException::withMessages(['role' => ['Este rol ya firmó.']]);
                }

                if ($role === ManifestUnloadSignature::ROLE_CARRIER && ! in_array(ManifestUnloadSignature::ROLE_RECEIVER, $signed, true)) {
                    throw ValidationException::withMessages(['role' => ['Primero firma quien recibe en la planta.']]);
                }

                // T029 (hallazgo T2, aclaración 13): quien recibe y quien
                // entrega son personas distintas, también cuando la receptora
                // es la misma organización transportadora.
                if ($role === ManifestUnloadSignature::ROLE_CARRIER
                    && (int) $locked->signatures()->where('signer_role', ManifestUnloadSignature::ROLE_RECEIVER)->value('person_id') === (int) $signer['person']->id) {
                    throw CodedUnprocessable::because(self::SAME_SIGNER, 'role', 'Quien firma como transportador no puede ser la misma persona que firmó como receptor. Debe firmar el otro integrante de la tripulación.');
                }

                $file = ManifestUnloadPdfRenderer::storeSignature($locked, $role, $image['bytes']);
                $written[] = $file->storage_path;
                $signedAt = Carbon::now()->startOfSecond();

                $signature = new ManifestUnloadSignature;
                $signature->forceFill([
                    'tenant_organization_id' => $locked->tenant_organization_id,
                    'manifest_unload_id' => $locked->id,
                    'signer_role' => $role,
                    'person_id' => $signer['person']->id,
                    'is_registered_contact' => true,
                    'signer_name' => (string) $signer['person']->full_name,
                    'signer_document_type' => (string) $signer['person']->document_type,
                    'signer_document_number' => (string) $signer['person']->document_number,
                    'signature_file_id' => $file->id,
                    'signature_sha256' => $image['sha256'],
                    'signed_content_hash' => $locked->content_hash,
                    'signed_at' => $signedAt,
                    'recorded_by' => $actor->id,
                    'recorded_by_organization_id' => $actor->tenant_organization_id,
                    'capture_mode' => ManifestUnloadSignature::CAPTURE_ON_SITE,
                    'signer_capacity' => $signer['capacity'],
                    'ip_address' => $ipAddress === null ? null : Str::limit($ipAddress, 45, ''),
                    'user_agent' => $userAgent === null ? null : Str::limit($userAgent, self::USER_AGENT_MAX, ''),
                ])->save();

                if ($role === ManifestUnloadSignature::ROLE_RECEIVER) {
                    return ManifestUnloadWorkflowService::transition($locked, $actor, 'PARTIALLY_SIGNED', authorizeActor: false, attributes: [
                        'receiver_person_id' => $signer['person']->id,
                        'receiver_signed_at' => $signedAt,
                        'version' => $locked->version + 1,
                    ]);
                }

                return self::completeRouteManifest($locked, $actor, $signer['person'], $signedAt, $written);
            });
        } catch (Throwable $exception) {
            foreach ($written as $path) {
                PdfDocumentRenderer::deleteWritten($path);
            }

            throw $exception;
        }
    }

    /**
     * Segunda firma: huella del documento, PDF final, conservación y SIGNED;
     * luego cierra la recepción y la parada (R8).
     *
     * @param  list<string>  $written
     */
    private static function completeRouteManifest(ManifestUnload $manifest, User $actor, Person $carrierPerson, Carbon $signedAt, array &$written): ManifestUnload
    {
        $signatures = $manifest->signatures()->with('signatureFile')->get();
        $documentHash = hash('sha256', ManifestLoadCanonical::canonicalJson([
            'content_hash' => $manifest->content_hash,
            'signatures' => $signatures->sortBy(fn (ManifestUnloadSignature $signature) => array_search($signature->signer_role, ManifestUnloadSignature::ROLES, true))
                ->values()->map(fn (ManifestUnloadSignature $signature) => self::signaturePayload($signature))->all(),
        ]));

        $bytes = ManifestUnloadPdfRenderer::renderPdf($manifest->content_snapshot, self::pdfSignatures($signatures), $documentHash);
        $pdf = ManifestUnloadPdfRenderer::store($manifest, $bytes, [
            // Spec 016 (aclaración 10): la del propio MDE, no la vigente.
            'template_version' => $manifest->template_version ?? ManifestUnloadIssuer::TEMPLATE_VERSION,
            'document_hash' => $documentHash,
            'content_hash' => $manifest->content_hash,
        ]);
        $written[] = $pdf->storage_path;

        $signed = ManifestUnloadWorkflowService::transition($manifest, $actor, 'SIGNED', authorizeActor: false, attributes: [
            'driver_signer_person_id' => $carrierPerson->id,
            'driver_signed_at' => $signedAt,
            'document_hash' => $documentHash,
            'pdf_file_id' => $pdf->id,
            'pdf_sha256' => hash('sha256', $bytes),
            'signed_at' => $signedAt,
            'retention_until' => self::retentionFrom($signedAt),
            'version' => $manifest->version + 1,
        ]);

        $reception = UnloadReception::query()->where('manifest_unload_id', $signed->id)->firstOrFail();
        UnloadReceptionService::completeStop($reception, $actor);

        return $signed;
    }

    /** R6 (supuesto): fecha de firma en hora de Bogotá más 5 años. */
    public static function retentionFrom(\DateTimeInterface $date): string
    {
        return CarbonImmutable::instance($date)->setTimezone(self::RETENTION_TIMEZONE)->addYears(self::RETENTION_YEARS)->toDateString();
    }

    /**
     * Quién firma (lo que mande el cliente se ignora):
     *   - RECEIVER: la persona activa del propio usuario de la planta;
     *   - CARRIER: la persona de la ficha ligada del propio Conductor/Auxiliar
     *     asignado, con su calidad (spec 014, aclaración 29: misma persona).
     *
     * @return array{person: Person, capacity: string|null}
     */
    private static function routeSigner(ManifestUnload $manifest, User $actor, string $role): array
    {
        if ($role === ManifestUnloadSignature::ROLE_RECEIVER) {
            $person = $actor->person_id === null ? null : Person::query()->find((int) $actor->person_id);

            if ($person === null || ! $person->is_active) {
                throw ValidationException::withMessages(['role' => ['Su usuario no tiene una persona activa asociada (nombre y documento). Pídale al administrador de su organización que la registre para poder firmar.']]);
            }

            return ['person' => $person, 'capacity' => null];
        }

        $linked = $actor->transportPersonnel()->first();

        if ($linked !== null && TransportPersonnelUserLink::personMismatch($linked, $actor)) {
            throw CodedUnprocessable::because(TransportPersonnelUserLink::PERSON_MISMATCH, 'role', 'Su cuenta está ligada a la ficha de otra persona: no puede firmar a nombre de esa ficha. Pida al administrador que corrija el vínculo.');
        }

        $route = self::routeOf($manifest);
        $personnel = CollectionRoutePolicy::assignablePersonnel($actor);
        $capacity = $personnel === null || $route === null ? null : CollectionRouteCrew::capacityOf($route, $personnel);
        $person = $personnel?->person()->first();

        if ($capacity === null || $person === null) {
            throw ValidationException::withMessages(['role' => ['Su ficha no es la del conductor ni la del auxiliar de este recorrido.']]);
        }

        return ['person' => $person, 'capacity' => $capacity];
    }

    public static function routeOf(ManifestUnload $manifest): ?TransportRoute
    {
        $manifest->loadMissing('routeStop.transportRoute');

        return $manifest->routeStop?->transportRoute;
    }

    /** @return array<string, mixed> lo que de cada firma entra en `document_hash` */
    private static function signaturePayload(ManifestUnloadSignature $signature): array
    {
        return [
            'role' => $signature->signer_role,
            'signer_name' => $signature->signer_name,
            'signer_document_type' => $signature->signer_document_type,
            'signer_document_number' => $signature->signer_document_number,
            'signed_at' => ManifestLoadCanonical::utc($signature->signed_at),
            'image_sha256' => $signature->signature_sha256,
            'capture_mode' => $signature->capture_mode,
            'signer_capacity' => $signature->signer_capacity,
        ];
    }

    /**
     * @param  iterable<ManifestUnloadSignature>  $signatures
     * @return list<array<string, mixed>>
     */
    private static function pdfSignatures(iterable $signatures): array
    {
        $prepared = [];

        foreach ($signatures as $signature) {
            $bytes = Storage::disk($signature->signatureFile->storage_provider)->get($signature->signatureFile->storage_path);

            $prepared[] = [
                'role' => $signature->signer_role,
                'signer_name' => $signature->signer_name,
                'signer_document_type' => $signature->signer_document_type,
                'signer_document_number' => $signature->signer_document_number,
                'signed_at' => ManifestLoadCanonical::utc($signature->signed_at),
                'signer_capacity' => $signature->signer_capacity,
                'image_data_uri' => 'data:image/png;base64,'.base64_encode((string) $bytes),
            ];
        }

        return $prepared;
    }
}
