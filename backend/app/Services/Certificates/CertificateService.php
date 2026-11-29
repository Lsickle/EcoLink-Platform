<?php

namespace App\Services\Certificates;

use App\Events\CertificateAvailable;
use App\Events\CertificatePendingEnablement;
use App\Exceptions\CodedConflict;
use App\Exceptions\CodedUnprocessable;
use App\Models\Certificate;
use App\Models\CertificateItem;
use App\Models\CertificateLotCommitment;
use App\Models\CertificateStatus;
use App\Models\Organization;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Models\WasteServiceRequest;
use App\Models\WeightDistributionStatus;
use App\Policies\CertificatePolicy;
use App\Services\DocumentSequence;
use App\Services\ManifestLoadCanonical;
use App\Services\PdfDocumentRenderer;
use App\Services\Quantities\WasteQuantityLedger;
use App\Services\SecurityEventLogger;
use App\Services\SignatureImageValidator;
use App\Services\Treatments\TreatmentBalance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Spec 021 (T017; contracts §3 y §4; FR-005 a FR-011; research R5, R7, R8,
 * R9): guardar el borrador y firmar/emitir el certificado.
 *
 * Todo en una transacción con el certificado bloqueado. Orden: emitido → 422
 * `NOT_DRAFT`; `expected_version` distinta → 409 `CERTIFICATE_CHANGED`
 * (FR-011, gana la primera); después las reglas de cada acción. Quién puede
 * actuar lo decide antes `CertificatePolicy` (`edit`/`issue`); el motor
 * vuelve a validar el rol al firmar (R6).
 *
 * Emisión (R8), en este orden y en UNA transacción: distribuciones de las
 * fuentes `FOR SHARE` (T042 H1) → manejos de los grupos de sus lotes `FOR
 * UPDATE` (spec 028, orden de bloqueo global; ver
 * {@see CertificateLotAvailability}) → bloqueo del certificado → versión →
 * fuentes confirmadas (`SOURCES_NOT_CONFIRMED`) → lo tratado y aún no
 * comprometido de cada lote alcanza (spec 028, FR-008: `TREATMENT_PENDING`
 * con `missing` por lote) y se compromete en orden cronológico, con las
 * fechas y el método de los tratamientos usados (FR-009, FR-010) → firma
 * (`SignatureImageValidator`, `INVALID_SIGNATURE`) → número
 * `DocumentSequence::next(plataforma, 'CERTIFICATE', año Bogotá)` (R7) →
 * token (32 bytes base64url; sha256 + cifrado, R9) → PDF → archivos →
 * DRAFT -> ISSUED por el motor con número, fechas, firmante, huellas, token
 * y entrega en la MISMA escritura (el trigger congela el emitido) → eventos
 * después del commit. Un fallo revierte todo: no consume número y borra los
 * archivos escritos.
 */
class CertificateService
{
    public const NOT_DRAFT = 'NOT_DRAFT';

    public const CERTIFICATE_CHANGED = 'CERTIFICATE_CHANGED';

    public const UNKNOWN_ITEM = 'UNKNOWN_ITEM';

    /**
     * Spec 021 (FR-006). Desde la spec 025 (FR-012) las fechas y el método
     * salen de los tratamientos: la emisión ya no responde este código.
     */
    public const INCOMPLETE_DATES = 'INCOMPLETE_DATES';

    /** Spec 025 (FR-011, contracts §10); spec 028 (FR-008): lo disponible de algún lote no alcanza. */
    public const TREATMENT_PENDING = 'TREATMENT_PENDING';

    /** Spec 025 (FR-012): fechas y método del borrador no se editan a mano. */
    public const TREATMENT_DATA_DERIVED = 'TREATMENT_DATA_DERIVED';

    public const INVALID_SIGNATURE = 'INVALID_SIGNATURE';

    /**
     * T042 H1 (ECO-441): alguna fuente del borrador pertenece a una
     * distribución anulada o no confirmada.
     */
    public const SOURCES_NOT_CONFIRMED = 'SOURCES_NOT_CONFIRMED';

    /** Contracts §7: revocar exige un emitido no revocado. */
    public const NOT_ISSUED = 'NOT_ISSUED';

    /** Contracts §7, Clarification 27: un vencido no se revoca. */
    public const EXPIRED = 'EXPIRED';

    private const USER_AGENT_MAX = 500;

    /**
     * Contracts §3 (FR-005, FR-006): guarda método y fechas de los ítems
     * enviados (los demás no cambian). Las fechas pueden quedar vacías en el
     * borrador; si vienen, se validan (R5).
     *
     * Spec 025 (FR-012, reemplaza la Clarification 12 y el FR-006 de la 021):
     * las fechas de tratamiento y el método de disposición salen de los
     * tratamientos al emitir; si el cuerpo trae alguno, 422
     * `TREATMENT_DATA_DERIVED` (después de `NOT_DRAFT`, la versión y los ítems
     * desconocidos). Sin esos campos solo sube la versión.
     *
     * @param  list<array{id: int, disposal_method?: ?string, treated_from?: ?string, treated_until?: ?string}>  $items
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function saveDraft(Certificate $certificate, User $actor, int $expectedVersion, array $items, array $context = []): Certificate
    {
        return DB::transaction(function () use ($certificate, $actor, $expectedVersion, $items, $context) {
            $locked = self::lock($certificate, $expectedVersion);
            $stored = $locked->items()->get()->keyBy('id');

            $unknown = array_values(array_diff(array_map(fn (array $item) => (int) $item['id'], $items), $stored->keys()->all()));

            if ($unknown !== []) {
                throw CodedUnprocessable::because(self::UNKNOWN_ITEM, 'items', 'El certificado no tiene esos residuos.', ['items' => $unknown]);
            }

            foreach ($items as $index => $item) {
                if (array_intersect(array_keys($item), ['disposal_method', 'treated_from', 'treated_until']) !== []) {
                    throw CodedUnprocessable::because(
                        self::TREATMENT_DATA_DERIVED, "items.{$index}",
                        'Las fechas de tratamiento y el método de disposición se toman de los tratamientos registrados; no se editan en el certificado.',
                    );
                }
            }

            $today = self::today();
            $errors = [];
            $updates = [];

            foreach ($items as $index => $item) {
                $current = $stored->get((int) $item['id']);
                $values = [
                    'disposal_method' => array_key_exists('disposal_method', $item) ? trim((string) $item['disposal_method']) : $current->disposal_method,
                    'treated_from' => array_key_exists('treated_from', $item) ? $item['treated_from'] : $current->treated_from?->toDateString(),
                    'treated_until' => array_key_exists('treated_until', $item) ? $item['treated_until'] : $current->treated_until?->toDateString(),
                ];

                foreach (self::dateErrors($current, $values['treated_from'], $values['treated_until'], $today) as $field => $message) {
                    $errors["items.{$index}.{$field}"] = [$message];
                }

                $updates[$current->id] = $values;
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($updates as $itemId => $values) {
                CertificateItem::query()->whereKey($itemId)->update([...$values, 'updated_at' => now()]);
            }

            $locked->forceFill(['version' => $locked->version + 1])->save();

            SecurityEventLogger::log($context, 'CERTIFICATE_DRAFT_SAVED', 'SUCCESS', 'Borrador del certificado guardado.', $actor, [
                'certificate_id' => $locked->id,
                'version' => $locked->version,
                'item_count' => count($items),
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            return $locked->fresh();
        });
    }

    /**
     * Contracts §4 (FR-007 a FR-010, FR-012, FR-013). Ver el docblock de la
     * clase.
     *
     * @param  array{expected_version: int, signature: string, signer_name: string, signer_document_type: string, signer_document_number: string}  $data
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function issue(Certificate $certificate, User $actor, array $data, array $context = []): Certificate
    {
        $written = [];

        try {
            $issued = DB::transaction(function () use ($certificate, $actor, $data, $context, &$written) {
                $sources = self::shareLockSourceDistributions($certificate);
                CertificateLotAvailability::lockLotsOf($certificate);
                $locked = self::lock($certificate, (int) $data['expected_version']);
                self::assertSourcesConfirmed($sources);
                $items = $locked->items()->with(['waste:id,name', 'waste.wasteStreams', 'waste.hazardCharacteristics', 'treatment:id,name'])->get();

                $items = self::applyTreatments($locked, $items);

                SecurityEventLogger::log($context, 'CERTIFICATE_LOTS_COMMITTED', 'SUCCESS', 'Kilos tratados comprometidos con el certificado.', $actor, [
                    'certificate_id' => $locked->id,
                    'commitments' => CertificateLotCommitment::query()->where('certificate_id', $locked->id)->whereNull('released_at')->count(),
                    'quantity_kg' => TreatmentBalance::kg(CertificateLotCommitment::query()->where('certificate_id', $locked->id)->whereNull('released_at')->sum('quantity_kg')),
                    'acting_organization_id' => $actor->tenant_organization_id,
                ]);

                try {
                    $image = SignatureImageValidator::validate((string) $data['signature']);
                } catch (ValidationException $exception) {
                    throw CodedUnprocessable::because(self::INVALID_SIGNATURE, 'signature', (string) collect($exception->errors())->flatten()->first());
                }

                $issuedAt = Carbon::now()->startOfSecond();
                $code = sprintf('CER-%d-%06d', $issuedAt->copy()->setTimezone(PdfDocumentRenderer::DISPLAY_TIMEZONE)->year, DocumentSequence::next(
                    self::platformOrganizationId(),
                    DocumentSequence::CERTIFICATE,
                    $issuedAt->copy()->setTimezone(PdfDocumentRenderer::DISPLAY_TIMEZONE)->year,
                ));
                $expiresAt = $issuedAt->copy()->addYears(Certificate::VALIDITY_YEARS);
                $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                $signer = [
                    'name' => trim((string) $data['signer_name']),
                    'document_type' => (string) $data['signer_document_type'],
                    'document_number' => trim((string) $data['signer_document_number']),
                ];

                $snapshot = self::snapshot($locked, $items, $code, $issuedAt, $expiresAt, $signer);
                $contentHash = ManifestLoadCanonical::contentHash($snapshot);
                $bytes = app(CertificatePdfRenderer::class)->render($snapshot, 'data:image/png;base64,'.base64_encode($image['bytes']), self::verificationUrl($token), $contentHash);

                $signatureFile = CertificatePdfRenderer::storeSignature($locked, $code, $image['bytes']);
                $written[] = $signatureFile->storage_path;
                $pdf = CertificatePdfRenderer::storePdf($locked, $code, $bytes, ['content_hash' => $contentHash]);
                $written[] = $pdf->storage_path;

                $available = ! $locked->hasSubgestor();

                $issued = CertificateWorkflowService::transition($locked, $actor, CertificateStatus::ISSUED, [
                    'certificate_code' => $code,
                    'issued_at' => $issuedAt,
                    'expires_at' => $expiresAt,
                    'retain_until' => $expiresAt,
                    'signed_by_user_id' => $actor->id,
                    'signer_name' => $signer['name'],
                    'signer_document_type' => $signer['document_type'],
                    'signer_document_number' => $signer['document_number'],
                    'signature_file_id' => $signatureFile->id,
                    'signature_sha256' => $image['sha256'],
                    'signed_content_hash' => $contentHash,
                    'pdf_file_id' => $pdf->id,
                    'pdf_sha256' => hash('sha256', $bytes),
                    'signed_ip' => isset($context['ip']) ? Str::limit((string) $context['ip'], 45, '') : null,
                    'signed_user_agent' => isset($context['user_agent']) ? Str::limit((string) $context['user_agent'], self::USER_AGENT_MAX, '') : null,
                    'verification_token_hash' => hash('sha256', $token),
                    'verification_token_encrypted' => Crypt::encryptString($token),
                    'delivery_status' => $available ? Certificate::DELIVERY_AVAILABLE : Certificate::DELIVERY_PENDING_ENABLEMENT,
                    'made_available_at' => $available ? $issuedAt : null,
                    'made_available_by' => $available ? $actor->id : null,
                    'version' => $locked->version + 1,
                ]);

                // Spec 028 (FR-021, Clarification 13): certificada (y tratada en un agrupado).
                WasteQuantityLedger::onCertificateChanged($issued, WasteQuantityEvent::SOURCE_CERTIFICATE_ISSUE, $actor);

                SecurityEventLogger::log($context, 'CERTIFICATE_ISSUED', 'SUCCESS', 'Certificado firmado y emitido.', $actor, [
                    'certificate_id' => $issued->id,
                    'certificate_code' => $code,
                    'delivery_status' => $issued->delivery_status,
                    'pdf_sha256' => $issued->pdf_sha256,
                    'acting_organization_id' => $actor->tenant_organization_id,
                ]);

                self::announceIssued($issued);

                return $issued;
            });
        } catch (Throwable $exception) {
            foreach ($written as $path) {
                PdfDocumentRenderer::deleteWritten($path);
            }

            throw $exception;
        }

        return $issued;
    }

    /**
     * Contracts §7 (FR-020, FR-021; Clarifications 14, 18, 27; RN-130 a
     * RN-133). En UNA transacción, con la solicitud y luego el certificado
     * bloqueados (el mismo orden que `CertificateReadiness`): borrador o ya
     * revocado → 422 `NOT_ISSUED`; vencido → 422 `EXPIRED`; versión distinta
     * → 409 `CERTIFICATE_CHANGED`; ISSUED -> REVOKED por el motor con
     * `is_current = false` y `revoked_*`; y el borrador de la nueva versión
     * (`CertificateReadiness`, enlazado y precargado). Si la solicitud ya no
     * está lista (p. ej. su distribución está anulada), no nace ahora: lo
     * prepara `PrepareCertificates` cuando se confirme la nueva distribución.
     * Quién puede revocar lo decide antes `CertificatePolicy::revoke()`.
     *
     * El motivo no va en la auditoría (Clarification 28; puede traer datos
     * personales): queda en la fila y en la línea de tiempo del gestor,
     * Subgestor y staff.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function revoke(Certificate $certificate, User $actor, int $expectedVersion, string $reason, array $context = []): Certificate
    {
        return DB::transaction(function () use ($certificate, $actor, $expectedVersion, $reason, $context) {
            WasteServiceRequest::query()->whereKey($certificate->service_request_id)->lockForUpdate()->first();
            // T042 H1: distribución → certificado, como `annul()` (evita el interbloqueo con una anulación concurrente).
            self::shareLockSourceDistributions($certificate);
            // Spec 028 (orden de bloqueo global): manejos de los grupos de sus lotes antes del certificado.
            CertificateLotAvailability::lockLotsOf($certificate);
            $locked = Certificate::query()->whereKey($certificate->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isIssued() || $locked->isRevoked()) {
                throw CodedUnprocessable::because(self::NOT_ISSUED, 'certificate', 'Solo se revoca un certificado emitido y vigente.');
            }

            if ($locked->isExpired()) {
                throw CodedUnprocessable::because(self::EXPIRED, 'certificate', 'Un certificado vencido no se puede revocar.');
            }

            if ($expectedVersion !== $locked->version) {
                throw CodedConflict::because(self::CERTIFICATE_CHANGED, 'expected_version', 'El certificado cambió mientras lo consultaba. Recárguelo e intente de nuevo.');
            }

            $revoked = CertificateWorkflowService::transition($locked, $actor, CertificateStatus::REVOKED, [
                'is_current' => false,
                'revoked_at' => now(),
                'revoked_by_user_id' => $actor->id,
                'revocation_reason' => trim($reason),
                'version' => $locked->version + 1,
            ]);

            // Spec 028 (FR-011): sus kilos comprometidos vuelven a estar disponibles.
            $released = CertificateLotAvailability::release($revoked);

            WasteQuantityLedger::onCertificateChanged($revoked, WasteQuantityEvent::SOURCE_CERTIFICATE_REVOKE, $actor);

            SecurityEventLogger::log($context, 'CERTIFICATE_LOTS_RELEASED', 'SUCCESS', 'Kilos tratados del certificado revocado liberados.', $actor, [
                'certificate_id' => $revoked->id,
                'commitments' => $released,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            SecurityEventLogger::log($context, 'CERTIFICATE_REVOKED', 'SUCCESS', 'Certificado revocado.', $actor, [
                'certificate_id' => $revoked->id,
                'certificate_code' => $revoked->certificate_code,
                'delivery_status' => $revoked->delivery_status,
                'version' => $revoked->version,
                'acting_organization_id' => $actor->tenant_organization_id,
            ]);

            app(CertificateReadiness::class)->evaluate($revoked->service_request_id, $revoked->gestor_organization_id, $actor, $context);

            return $revoked->fresh();
        });
    }

    /** Research R9: enlace público del QR, en la URL del frontend. */
    public static function verificationUrl(string $token): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/verificar/'.$token;
    }

    /**
     * FR-006 (R5): errores de las fechas de un ítem; vacías no son error en
     * el borrador.
     *
     * @return array<string, string>
     */
    public static function dateErrors(CertificateItem $item, ?string $from, ?string $until, Carbon $today): array
    {
        $errors = [];
        $fromDate = $from === null ? null : Carbon::createFromFormat('!Y-m-d', $from, PdfDocumentRenderer::DISPLAY_TIMEZONE);
        $untilDate = $until === null ? null : Carbon::createFromFormat('!Y-m-d', $until, PdfDocumentRenderer::DISPLAY_TIMEZONE);
        $received = $item->first_received_on?->toDateString();

        if ($fromDate !== null && $received !== null && $fromDate->toDateString() < $received) {
            $errors['treated_from'] = 'La fecha de tratamiento no puede ser anterior a la recepción en planta ('.Carbon::createFromFormat('Y-m-d', $received)->format('d/m/Y').').';
        } elseif ($fromDate !== null && $fromDate->greaterThan($today)) {
            $errors['treated_from'] = 'La fecha de tratamiento no puede ser futura.';
        }

        if ($untilDate !== null && $untilDate->greaterThan($today)) {
            $errors['treated_until'] = 'La fecha de tratamiento no puede ser futura.';
        } elseif ($fromDate !== null && $untilDate !== null && $fromDate->greaterThan($untilDate)) {
            $errors['treated_until'] = 'La fecha "hasta" no puede ser anterior a la fecha "desde".';
        }

        return $errors;
    }

    /** Hoy en Colombia (FR-006: no posterior al día de la firma). */
    public static function today(): Carbon
    {
        return Carbon::now(PdfDocumentRenderer::DISPLAY_TIMEZONE)->startOfDay();
    }

    public static function platformOrganizationId(): int
    {
        $id = Organization::query()->where('is_platform_tenant', true)->orderBy('id')->value('id');

        if ($id === null) {
            throw new LogicException('No existe la organización plataforma para la serie global de certificados.');
        }

        return (int) $id;
    }

    /**
     * T042 H1 (ECO-441, FR-022): bloquea con `FOR SHARE` las distribuciones
     * de las fuentes del certificado ANTES de bloquear el certificado (mismo
     * orden distribución → certificado que `WeightDistributionService::
     * annul()`, que las toma `FOR UPDATE`). Así una anulación concurrente o
     * espera a que esta emisión termine (y entonces ve el emitido: 422
     * `CERTIFIED`) o ya terminó (y aquí se ve anulada). Tras `NOT_DRAFT` y
     * `CERTIFICATE_CHANGED`, alguna anulada o sin confirmar → 422
     * `SOURCES_NOT_CONFIRMED`, antes de consumir número o escribir archivos.
     * El trigger `certificates_issue_requires_confirmed_sources` es la
     * defensa en profundidad.
     *
     * @param  Collection<int, object>  $distributions  de {@see self::shareLockSourceDistributions()}
     */
    private static function assertSourcesConfirmed(Collection $distributions): void
    {
        $unconfirmed = $distributions->contains(fn (object $distribution) => $distribution->confirmed_at === null
            || $distribution->annulled_at !== null
            || $distribution->code !== WeightDistributionStatus::CONFIRMED);

        if ($unconfirmed) {
            throw CodedUnprocessable::because(
                self::SOURCES_NOT_CONFIRMED, 'certificate',
                'La distribución de pesos de este certificado fue anulada o ya no está confirmada. Espere a que se prepare el nuevo borrador.',
            );
        }
    }

    /**
     * T042 H1: las distribuciones de las fuentes del certificado, bloqueadas
     * `FOR SHARE` en orden de id.
     *
     * @return Collection<int, object{id: int, confirmed_at: ?string, annulled_at: ?string, code: string}>
     */
    private static function shareLockSourceDistributions(Certificate $certificate): Collection
    {
        return DB::table('weight_distributions as d')
            ->join('weight_distribution_statuses as st', 'st.id', '=', 'd.weight_distribution_status_id')
            ->whereIn('d.id', fn ($sources) => $sources
                ->select('l.weight_distribution_id')
                ->from('certificate_items as i')
                ->join('certificate_item_sources as s', 's.certificate_item_id', '=', 'i.id')
                ->join('weight_distribution_lines as l', 'l.id', '=', 's.weight_distribution_line_id')
                ->where('i.certificate_id', $certificate->id))
            ->orderBy('d.id')
            ->lock('for share of d')
            ->get(['d.id', 'd.confirmed_at', 'd.annulled_at', 'st.code']);
    }

    /**
     * Bloquea y verifica estado y versión (orden del docblock de la clase).
     */
    private static function lock(Certificate $certificate, int $expectedVersion): Certificate
    {
        $locked = Certificate::query()->whereKey($certificate->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isDraft()) {
            throw self::notDraft();
        }

        if ($expectedVersion !== $locked->version) {
            throw CodedConflict::because(self::CERTIFICATE_CHANGED, 'expected_version', 'El certificado cambió mientras lo editaba. Recárguelo e intente de nuevo.');
        }

        return $locked;
    }

    public static function notDraft(): CodedUnprocessable
    {
        return CodedUnprocessable::because(self::NOT_DRAFT, 'certificate', 'El certificado ya fue emitido y no admite cambios.');
    }

    /**
     * Spec 028 (FR-008 a FR-010; research R4; reemplaza los FR-011 y FR-012
     * de la 025; RN-128, RN-TRT-039): compromete lo tratado de cada lote en
     * orden cronológico ({@see CertificateLotAvailability::allocate()}; si no
     * alcanza, 422 `TREATMENT_PENDING` con `missing` por lote y `pending` por
     * ítem con `item_id`) y copia al ítem las fechas (primer inicio y último
     * fin de los tratamientos usados) y el método (métodos distintos unidos),
     * en la misma transacción, antes de la instantánea. Sin método aplicado,
     * el precargado del catálogo.
     *
     * @param  Collection<int, CertificateItem>  $items
     * @return Collection<int, CertificateItem>
     */
    private static function applyTreatments(Certificate $certificate, Collection $items): Collection
    {
        $treated = CertificateLotAvailability::allocate($certificate);
        $certificate->loadMissing('generatorOrganization:id,legal_name');

        foreach ($items as $item) {
            $dates = $treated[$item->id];
            $method = CertificateTreatmentSummary::joinedMethods($dates['methods']) ?? trim((string) $item->disposal_method);

            // Spec 025 (FR-012), code-review 1: sin método en los tratamientos usados
            // ni en el ítem no se emite (la transacción revierte los compromisos).
            if ($method === '') {
                throw CodedUnprocessable::because(self::TREATMENT_PENDING, 'items', 'Para emitir, los tratamientos del residuo deben registrar el método aplicado.', [
                    'missing' => [],
                    'pending' => [[
                        'item_id' => $item->id,
                        'waste' => ['id' => $item->waste_id, 'name' => $item->waste?->name],
                        'generator' => ['id' => $certificate->generator_organization_id, 'name' => $certificate->generatorOrganization?->legal_name],
                        'balance_kg' => '0.000',
                    ]],
                ]);
            }

            $item->forceFill([
                'treated_from' => $dates['treated_from'],
                'treated_until' => $dates['treated_until'],
                'disposal_method' => $method,
            ])->save();
        }

        return $items;
    }

    /**
     * Research R8: instantánea congelada que se imprime y cuya huella
     * canónica va en el pie (`signed_content_hash`). Corriente RESPEL (Y/A) y
     * peligrosidad como `ManifestLoadIssuer`.
     *
     * @param  Collection<int, CertificateItem>  $items
     * @param  array{name: string, document_type: string, document_number: string}  $signer
     * @return array<string, mixed>
     */
    private static function snapshot(Certificate $certificate, $items, string $code, Carbon $issuedAt, Carbon $expiresAt, array $signer): array
    {
        $certificate->loadMissing([
            'gestorOrganization:id,legal_name,tax_id', 'generatorOrganization:id,legal_name,tax_id',
            'generatorBranch:id,name,address', 'serviceRequest:id,uuid,request_code', 'replaces:id,certificate_code',
        ]);

        $rows = $items->map(fn (CertificateItem $item) => [
            'waste_id' => $item->waste_id,
            'waste_name' => $item->waste?->name,
            'streams' => self::streams($item),
            'hazard' => self::hazard($item),
            'quantity_kg' => bcadd((string) $item->quantity_kg, '0', 3),
            'treated_from' => $item->treated_from?->toDateString(),
            'treated_until' => $item->treated_until?->toDateString(),
            'treatment_name' => $item->treatment_name_snapshot,
            'disposal_method' => $item->disposal_method,
        ])->values()->all();

        return [
            'certificate_uuid' => $certificate->uuid,
            'certificate_code' => $code,
            'version_number' => $certificate->version_number,
            'replaces_code' => $certificate->replaces?->certificate_code,
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
            'service_request' => ['uuid' => $certificate->serviceRequest?->uuid, 'code' => $certificate->serviceRequest?->request_code],
            'gestor' => ['legal_name' => $certificate->gestorOrganization?->legal_name, 'tax_id' => $certificate->gestorOrganization?->tax_id],
            'generator' => ['legal_name' => $certificate->generatorOrganization?->legal_name, 'tax_id' => $certificate->generatorOrganization?->tax_id],
            'branch' => ['name' => $certificate->generatorBranch?->name, 'address' => $certificate->generatorBranch?->address],
            'items' => $rows,
            'total_kg' => array_reduce($rows, fn (string $carry, array $row) => bcadd($carry, $row['quantity_kg'], 3), '0.000'),
            'signer' => $signer,
        ];
    }

    /** Corrientes Y/A del residuo ("Y12, A4"), como `ManifestLoadIssuer`. */
    public static function streams(CertificateItem $item): ?string
    {
        $streams = ($item->waste?->wasteStreams ?? collect())->whereIn('tipo', ['Y', 'A'])->pluck('code')->sort()->values()->implode(', ');

        return $streams === '' ? null : $streams;
    }

    /** Características de peligrosidad, de mayor a menor riesgo ("Tóxico, Inflamable"). */
    public static function hazard(CertificateItem $item): ?string
    {
        $hazard = ($item->waste?->hazardCharacteristics ?? collect())->sortByDesc('risk_level')->pluck('name')->values()->implode(', ');

        return $hazard === '' ? null : $hazard;
    }

    /**
     * FR-012, FR-013, FR-016 (R11): sin Subgestor, disponible para el
     * generador; con Subgestor, por habilitar para él. Después del commit.
     */
    private static function announceIssued(Certificate $certificate): void
    {
        try {
            if ($certificate->delivery_status === Certificate::DELIVERY_AVAILABLE) {
                CertificateAvailable::dispatch($certificate->id, $certificate->generator_organization_id, CertificatePolicy::READ_PERMISSION);
            } else {
                CertificatePendingEnablement::dispatch($certificate->id, (int) $certificate->subgestor_organization_id, CertificatePolicy::MANAGE_PERMISSION);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
