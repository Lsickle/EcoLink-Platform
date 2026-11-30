<?php

namespace App\Services\Certificates;

use App\Events\CertificateAvailable;
use App\Events\CertificatePendingEnablement;
use App\Exceptions\CodedConflict;
use App\Exceptions\CodedServiceUnavailable;
use App\Exceptions\CodedUnprocessable;
use App\Models\Certificate;
use App\Models\CertificateItem;
use App\Models\CertificateLotCommitment;
use App\Models\CertificateSignature;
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
 * R9) y spec 029 (FR-003 a FR-005; Clarifications 14 y 15): guardar el
 * borrador y firmar sus casillas; la tercera firma emite.
 *
 * Todo en una transacción con el certificado bloqueado. Orden: emitido → 422
 * `NOT_DRAFT`; `expected_version` distinta → 409 `CERTIFICATE_CHANGED`
 * (FR-011, gana la primera); después las reglas de cada acción. Quién puede
 * actuar lo decide antes `CertificatePolicy` (`edit`; `signSlot` con el
 * permiso de la casilla, spec 029 FR-002); el motor no exige roles en
 * DRAFT -> ISSUED (spec 029, Clarification 11).
 *
 * Firma y emisión (R8), en este orden y en UNA transacción: distribuciones
 * de las fuentes `FOR SHARE` (T042 H1) → manejos de los grupos de sus lotes
 * `FOR UPDATE` (spec 028, orden de bloqueo global; ver
 * {@see CertificateLotAvailability}) → bloqueo del certificado → versión →
 * fuentes confirmadas (`SOURCES_NOT_CONFIRMED`) → identidad del firmante
 * (`SIGNER_IDENTITY_REQUIRED`) → huella del contenido y firmas vigentes
 * (`SLOT_ALREADY_SIGNED`, `SIGNED_CONTENT_CHANGED`) → trazo
 * (`SignatureImageValidator`, `INVALID_SIGNATURE`) → firma guardada. Si es
 * la tercera: lo tratado y aún no comprometido de cada lote alcanza (spec
 * 028, FR-008: `TREATMENT_PENDING` con `missing` por lote) y se compromete
 * en orden cronológico, con las fechas y el método de los tratamientos
 * usados (FR-009, FR-010) → lo asignado es lo firmado
 * (`SIGNED_CONTENT_CHANGED`) → trazos íntegros (`SIGNATURE_TRACE_INVALID`)
 * → número `DocumentSequence::next(plataforma, 'CERTIFICATE', año Bogotá)`
 * (R7) → token (32 bytes base64url; sha256 + cifrado, R9) → PDF → archivos
 * → DRAFT -> ISSUED por el motor con número, fechas, huellas, token y
 * entrega en la MISMA escritura (el trigger congela el emitido y exige las
 * tres firmas, B5) → eventos después del commit. Un fallo revierte todo: no
 * consume número y borra los archivos escritos.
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

    /** Spec 029 (contracts): la casilla ya está firmada. */
    public const SLOT_ALREADY_SIGNED = 'SLOT_ALREADY_SIGNED';

    /** Spec 029 (Clarification 14): lo que se emitiría ya no es lo firmado; 409. */
    public const SIGNED_CONTENT_CHANGED = 'SIGNED_CONTENT_CHANGED';

    /** Spec 029 (Clarification 15): el usuario no tiene persona con nombre y documento. */
    public const SIGNER_IDENTITY_REQUIRED = 'SIGNER_IDENTITY_REQUIRED';

    /** Spec 029 (code-review 5, B4; N2): el trazo guardado se leyó y no es el firmado (422; libera la casilla). */
    public const SIGNATURE_TRACE_INVALID = 'SIGNATURE_TRACE_INVALID';

    /** Spec 029 (N2): el trazo guardado no se pudo leer (503; reintentar, no libera nada). */
    public const SIGNATURE_STORAGE_UNAVAILABLE = 'SIGNATURE_STORAGE_UNAVAILABLE';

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

            // Spec 029 (FR-004; code-review 4, B1): solo se descartan las firmas de un contenido distinto.
            self::discardStaleSignatures($locked, self::draftContentHash($locked), $actor, $context);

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
     * Spec 029 (contracts; FR-003 a FR-005, FR-011; Clarifications 14 y 15):
     * firma la casilla `$data['slot']` del borrador, con los bloqueos de la
     * emisión (orden del docblock de la clase). Quién firma cada casilla lo
     * decide antes `CertificatePolicy::signSlot()`.
     *
     *   - Nombre y documento: los de la persona del usuario, en el servidor
     *     (Clarification 15); sin persona con documento, 422
     *     `SIGNER_IDENTITY_REQUIRED`.
     *   - La huella firmada ({@see self::draftContentHash()}) incluye las
     *     fechas y los métodos que tomaría hoy la asignación (Clarification 14).
     *   - `content_hash` (la huella del detalle que vio el firmante,
     *     obligatoria) distinta de la vigente bajo bloqueo: 409
     *     `SIGNED_CONTENT_CHANGED` sin guardar ni descartar nada, en cualquier
     *     casilla.
     *   - Casilla con una firma del contenido vigente: 422 `SLOT_ALREADY_SIGNED`.
     *   - No es la última casilla: descarta las firmas de otro contenido
     *     (FR-004), valida el trazo (`INVALID_SIGNATURE`), guarda la firma y
     *     sube `version` (code-review 4: quien guarde con la versión vieja
     *     recibe `CERTIFICATE_CHANGED`).
     *   - Es la última: si hay firmas de otro contenido, o si lo que asigna
     *     la emisión difiere de lo firmado, 409 `SIGNED_CONTENT_CHANGED` y se
     *     descartan esas firmas (hay que volver a firmar). Si no, emite en la
     *     MISMA transacción (número, PDF con las tres firmas, QR, compromisos
     *     de lo tratado); un trazo leído que no es el firmado es 422
     *     `SIGNATURE_TRACE_INVALID` y libera esa casilla (B4); si no se puede
     *     leer (disco), 503 `SIGNATURE_STORAGE_UNAVAILABLE` sin descartar
     *     nada (N2: se reintenta). Si la emisión falla, se revierte solo esta
     *     firma.
     *
     * Los rechazos del servicio quedan en la auditoría
     * (`CERTIFICATE_SIGN_REJECTED`) fuera de la transacción revertida (B2).
     *
     * @param  array{expected_version: int, slot: string, signature: string, content_hash: string}  $data
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function sign(Certificate $certificate, User $actor, array $data, array $context = []): Certificate
    {
        $written = [];
        $slot = (string) $data['slot'];

        try {
            return DB::transaction(function () use ($certificate, $actor, $data, $context, $slot, &$written) {
                $sources = self::shareLockSourceDistributions($certificate);
                CertificateLotAvailability::lockLotsOf($certificate);
                $locked = self::lock($certificate, (int) $data['expected_version']);
                // T042 H1: tampoco se firma una casilla con fuentes anuladas o sin confirmar.
                self::assertSourcesConfirmed($sources);
                $signer = self::signerIdentity($actor);
                $contentHash = self::draftContentHash($locked);

                // Clarification 14 (N1): se firma lo que el firmante vio; si cambió, nada se guarda.
                if (! hash_equals($contentHash, (string) $data['content_hash'])) {
                    throw self::signedContentChanged();
                }

                $existing = CertificateSignature::query()->where('certificate_id', $locked->id)->orderBy('id')->get();
                $stale = $existing->filter(fn (CertificateSignature $signature) => $signature->signed_content_hash !== $contentHash);

                if ($existing->contains(fn (CertificateSignature $signature) => $signature->slot === $slot && $signature->signed_content_hash === $contentHash)) {
                    throw CodedUnprocessable::because(self::SLOT_ALREADY_SIGNED, 'slot', 'Esa casilla ya está firmada.');
                }

                $completes = array_diff(array_keys(CertificateSignature::SLOTS), [...$existing->pluck('slot')->all(), $slot]) === [];

                // Clarification 14: la última firma no emite sobre firmas de otro contenido.
                if ($completes && $stale->isNotEmpty()) {
                    throw new CertificateSigningRejected(self::signedContentChanged(), $stale->pluck('id')->values()->all(), self::SIGNED_CONTENT_CHANGED);
                }

                self::discardStaleSignatures($locked, $contentHash, $actor, $context);

                try {
                    $image = SignatureImageValidator::validate((string) $data['signature']);
                } catch (ValidationException $exception) {
                    throw CodedUnprocessable::because(self::INVALID_SIGNATURE, 'signature', (string) collect($exception->errors())->flatten()->first());
                }

                $file = CertificatePdfRenderer::storeSignature($locked, $slot, $image['bytes']);
                $written[] = $file->storage_path;

                $signature = new CertificateSignature;
                $signature->forceFill([
                    'certificate_id' => $locked->id,
                    'slot' => $slot,
                    'user_id' => $actor->id,
                    'signer_name' => $signer['name'],
                    'signer_document_type' => $signer['document_type'],
                    'signer_document_number' => $signer['document_number'],
                    'signature_file_id' => $file->id,
                    'signature_sha256' => $image['sha256'],
                    'signed_content_hash' => $contentHash,
                    'signed_ip' => isset($context['ip']) ? Str::limit((string) $context['ip'], 45, '') : null,
                    'signed_user_agent' => isset($context['user_agent']) ? Str::limit((string) $context['user_agent'], self::USER_AGENT_MAX, '') : null,
                    'signed_at' => Carbon::now()->startOfSecond(),
                ])->save();

                // Code-review 4: la firma cambia el borrador; la versión vieja ya no guarda.
                $locked->forceFill(['version' => $locked->version + 1])->save();

                SecurityEventLogger::log($context, 'CERTIFICATE_SIGNED', 'SUCCESS', 'Casilla del certificado firmada.', $actor, [
                    'certificate_id' => $locked->id,
                    'slot' => $slot,
                    'certificate_signature_id' => $signature->id,
                    'signed_content_hash' => $contentHash,
                    'acting_organization_id' => $actor->tenant_organization_id,
                ]);

                if (! $completes) {
                    return $locked->fresh();
                }

                return self::issueLocked($locked, $actor, $sources, $context, $written);
            });
        } catch (CertificateSigningRejected $rejection) {
            self::deleteWritten($written);
            self::discardRejected($certificate, $rejection, $actor, $context);
            self::logRejected($certificate, $actor, $slot, $rejection->response, $context);

            throw $rejection->response;
        } catch (CodedUnprocessable $exception) {
            self::deleteWritten($written);
            self::logRejected($certificate, $actor, $slot, $exception, $context);

            throw $exception;
        } catch (Throwable $exception) {
            self::deleteWritten($written);

            throw $exception;
        }
    }

    /**
     * Firma, una tras otra, las casillas pendientes que el actor puede firmar
     * (Clarification 3), con el mismo trazo (nombre y documento: los de su
     * persona, Clarification 15) y la huella vigente que calcula por dentro
     * (Clarification 14, N1). Si con eso quedan las tres, emite. Para
     * procesos internos y pruebas; la API firma una casilla por petición
     * (`sign()`).
     *
     * @param  array{expected_version: int, signature: string}  $data
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    public static function issue(Certificate $certificate, User $actor, array $data, array $context = []): Certificate
    {
        $current = $certificate;

        foreach (array_keys(CertificateSignature::SLOTS) as $slot) {
            $current = $current->fresh();

            if ($current->isIssued()) {
                break;
            }

            $taken = CertificateSignature::query()->where('certificate_id', $current->id)->where('slot', $slot)->where('signed_content_hash', self::draftContentHash($current))->exists();

            if ($taken || ! CertificatePolicy::maySignSlotIgnoringState($actor, $current, $slot)) {
                continue;
            }

            $current = self::sign($current, $actor, [...$data, 'slot' => $slot, 'expected_version' => $current->version, 'content_hash' => self::draftContentHash($current)], $context);
        }

        return $current->fresh();
    }

    /**
     * Spec 029 (FR-004; Clarification 14): huella del contenido del borrador
     * que se firma: residuos, cantidades, tratamientos, fuentes y partes, y
     * las fechas y el método que se imprimirían, tal como los tomaría hoy la
     * asignación ({@see CertificateLotAvailability::plan()}). Si cambia lo
     * tratado (p. ej. un tratamiento nuevo), cambia la huella.
     */
    public static function draftContentHash(Certificate $certificate): string
    {
        return self::draftContentHashes([$certificate->id])[$certificate->id];
    }

    /**
     * {@see self::draftContentHash()} de varios borradores a la vez (una
     * vista previa de la asignación para todos; la bandeja, code-review 7).
     *
     * @param  list<int>  $certificateIds
     * @return array<int, string>
     */
    public static function draftContentHashes(array $certificateIds): array
    {
        $certificateIds = array_values(array_unique(array_map('intval', $certificateIds)));

        if ($certificateIds === []) {
            return [];
        }

        $plans = CertificateLotAvailability::plan($certificateIds);
        $hashes = [];

        foreach (self::hashInputs($certificateIds) as $certificateId => [$certificate, $items, $sources]) {
            $hashes[$certificateId] = self::contentHash($certificate, $items, $sources, $plans[$certificateId]['items'] ?? []);
        }

        return $hashes;
    }

    /**
     * {@see self::draftContentHash()} con la vista previa ya calculada (p. ej.
     * `CertificateTreatmentSummary::forCertificate()` del detalle), sin repetir
     * la asignación.
     *
     * @param  array<int, array<string, mixed>>  $treatment  por ítem: `treated_from`, `treated_until`, `methods`
     */
    public static function draftContentHashWith(Certificate $certificate, array $treatment): string
    {
        return self::allocatedContentHash($certificate, $treatment);
    }

    /**
     * Clarification 14: la huella con lo que asignó la emisión
     * ({@see CertificateLotAvailability::allocate()}), para compararla con
     * la firmada.
     *
     * @param  array<int, array{treated_from: ?string, treated_until: ?string, methods: list<string>}>  $treated
     */
    private static function allocatedContentHash(Certificate $certificate, array $treated): string
    {
        [$row, $items, $sources] = self::hashInputs([$certificate->id])[$certificate->id];

        return self::contentHash($row, $items, $sources, $treated);
    }

    /**
     * @param  list<int>  $certificateIds
     * @return array<int, array{0: Certificate, 1: Collection<int, CertificateItem>, 2: Collection<int, object>}>
     */
    private static function hashInputs(array $certificateIds): array
    {
        $certificates = Certificate::query()->whereIn('id', $certificateIds)
            ->get(['id', 'service_request_id', 'generator_organization_id', 'generator_branch_id', 'subgestor_organization_id']);
        $items = CertificateItem::query()->whereIn('certificate_id', $certificateIds)->orderBy('id')
            ->get(['id', 'certificate_id', 'waste_id', 'quantity_kg', 'treatment_id', 'treatment_name_snapshot', 'disposal_method'])
            ->groupBy('certificate_id');
        $sources = DB::table('certificate_item_sources as s')->join('certificate_items as i', 'i.id', '=', 's.certificate_item_id')
            ->whereIn('i.certificate_id', $certificateIds)->orderBy('s.certificate_item_id')->orderBy('s.weight_distribution_line_id')
            ->get(['i.certificate_id', 's.certificate_item_id', 's.weight_distribution_line_id', 's.quantity_kg'])
            ->groupBy('certificate_id');

        return $certificates->mapWithKeys(fn (Certificate $certificate) => [$certificate->id => [
            $certificate,
            $items->get($certificate->id, collect()),
            $sources->get($certificate->id, collect()),
        ]])->all();
    }

    /**
     * @param  Collection<int, CertificateItem>  $items
     * @param  Collection<int, object>  $sources
     * @param  array<int, array<string, mixed>>  $treatment  por ítem: `treated_from`, `treated_until`, `methods`
     */
    private static function contentHash(Certificate $certificate, Collection $items, Collection $sources, array $treatment): string
    {
        return ManifestLoadCanonical::contentHash([
            'certificate_id' => $certificate->id,
            'service_request_id' => $certificate->service_request_id,
            'generator_organization_id' => $certificate->generator_organization_id,
            'generator_branch_id' => $certificate->generator_branch_id,
            'subgestor_organization_id' => $certificate->subgestor_organization_id,
            'items' => $items->map(function (CertificateItem $item) use ($treatment) {
                $treated = $treatment[$item->id] ?? [];
                $fallback = trim((string) $item->disposal_method);

                return [
                    'id' => $item->id,
                    'waste_id' => $item->waste_id,
                    'quantity_kg' => bcadd((string) $item->quantity_kg, '0', 3),
                    'treatment_id' => $item->treatment_id,
                    'treatment_name' => $item->treatment_name_snapshot,
                    // Clarification 14: lo que se imprimiría (el método como lo une `applyTreatments`).
                    'disposal_method' => CertificateTreatmentSummary::joinedMethods($treated['methods'] ?? []) ?? ($fallback === '' ? null : $fallback),
                    'treated_from' => $treated['treated_from'] ?? null,
                    'treated_until' => $treated['treated_until'] ?? null,
                ];
            })->values()->all(),
            'sources' => $sources->map(fn (object $row) => [(int) $row->certificate_item_id, (int) $row->weight_distribution_line_id, bcadd((string) $row->quantity_kg, '0', 3)])->values()->all(),
        ]);
    }

    /**
     * Contracts §4 (FR-007 a FR-010, FR-012, FR-013) y spec 029 (FR-005):
     * emisión con el certificado ya bloqueado y las tres casillas firmadas.
     *
     * @param  Collection<int, object>  $sources
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     * @param  list<string>  $written
     */
    private static function issueLocked(Certificate $locked, User $actor, Collection $sources, array $context, array &$written): Certificate
    {
        self::assertSourcesConfirmed($sources);
        $items = $locked->items()->with(['waste:id,name', 'treatment:id,name'])->get();

        $treated = self::applyTreatments($locked, $items);
        $signatures = CertificateSignature::query()->where('certificate_id', $locked->id)->with('signatureFile')->orderBy('id')->get();

        // Clarification 14: lo asignado tiene que ser lo que firmó cada casilla.
        $allocatedHash = self::allocatedContentHash($locked, $treated);
        $changed = $signatures->filter(fn (CertificateSignature $signature) => $signature->signed_content_hash !== $allocatedHash);

        if ($changed->isNotEmpty()) {
            throw new CertificateSigningRejected(self::signedContentChanged(), $changed->pluck('id')->values()->all(), self::SIGNED_CONTENT_CHANGED);
        }

        // Code-review 5 (B4; N2): el trazo se lee y es el que se firmó.
        $traces = [];
        $broken = collect();
        $unreadable = collect();

        foreach ($signatures as $signature) {
            $bytes = CertificatePdfRenderer::signatureBytes($signature);

            if ($bytes === null) {
                $unreadable->push($signature);
            } elseif (! CertificatePdfRenderer::traceMatches($signature, $bytes)) {
                $broken->push($signature);
            } else {
                $traces[$signature->slot] = 'data:image/png;base64,'.base64_encode($bytes);
            }
        }

        // N2: un fallo de lectura no es un trazo inválido: no se libera nada; se reintenta.
        if ($unreadable->isNotEmpty()) {
            throw CodedServiceUnavailable::because(
                self::SIGNATURE_STORAGE_UNAVAILABLE, 'signature',
                'No se pudo leer el trazo guardado de una firma. Intente emitir de nuevo en unos minutos; las firmas se conservan.',
                ['slots' => $unreadable->pluck('slot')->sort()->values()->all()],
            );
        }

        if ($broken->isNotEmpty()) {
            throw new CertificateSigningRejected(CodedUnprocessable::because(
                self::SIGNATURE_TRACE_INVALID, 'signature',
                'El trazo guardado de una firma no coincide con el firmado. Esa casilla quedó libre: vuelva a firmarla.',
                ['slots' => $broken->pluck('slot')->sort()->values()->all()],
            ), $broken->pluck('id')->values()->all(), self::SIGNATURE_TRACE_INVALID);
        }

        SecurityEventLogger::log($context, 'CERTIFICATE_LOTS_COMMITTED', 'SUCCESS', 'Kilos tratados comprometidos con el certificado.', $actor, [
            'certificate_id' => $locked->id,
            'commitments' => CertificateLotCommitment::query()->where('certificate_id', $locked->id)->whereNull('released_at')->count(),
            'quantity_kg' => TreatmentBalance::kg(CertificateLotCommitment::query()->where('certificate_id', $locked->id)->whereNull('released_at')->sum('quantity_kg')),
            'acting_organization_id' => $actor->tenant_organization_id,
        ]);

        $signatures = $signatures->keyBy('slot');
        $issuedAt = Carbon::now()->startOfSecond();
        $code = sprintf('CER-%d-%06d', $issuedAt->copy()->setTimezone(PdfDocumentRenderer::DISPLAY_TIMEZONE)->year, DocumentSequence::next(
            self::platformOrganizationId(),
            DocumentSequence::CERTIFICATE,
            $issuedAt->copy()->setTimezone(PdfDocumentRenderer::DISPLAY_TIMEZONE)->year,
        ));
        // Spec 029 (FR-009): sin vigencia; se conserva la retención mínima.
        $retainUntil = $issuedAt->copy()->addYears(Certificate::RETENTION_YEARS);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $snapshot = self::snapshot($locked, $items, $code, $issuedAt, $signatures);
        $contentHash = ManifestLoadCanonical::contentHash($snapshot);
        $bytes = app(CertificatePdfRenderer::class)->render($snapshot, $traces, self::verificationUrl($token), $contentHash, CertificatePdfRenderer::gestorLogoDataUri($locked->gestor_organization_id));

        $pdf = CertificatePdfRenderer::storePdf($locked, $code, $bytes, ['content_hash' => $contentHash]);
        $written[] = $pdf->storage_path;

        $available = ! $locked->hasSubgestor();

        $issued = CertificateWorkflowService::transition($locked, $actor, CertificateStatus::ISSUED, [
            'certificate_code' => $code,
            'issued_at' => $issuedAt,
            'expires_at' => null,
            'retain_until' => $retainUntil,
            // Quién completó la última casilla (emitió); las firmas están en `certificate_signatures`.
            'signed_by_user_id' => $actor->id,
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
            'signature_ids' => $signatures->pluck('id')->values()->all(),
            'acting_organization_id' => $actor->tenant_organization_id,
        ]);

        self::announceIssued($issued);

        return $issued;
    }

    /**
     * Spec 029 (FR-004): descarta las firmas parciales cuyo contenido
     * firmado ya no es el del borrador. Sus trazos quedan en `files` sin
     * dueño vivo (huérfanos), como los de un borrador descartado: decisión
     * del usuario, no se borran.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private static function discardStaleSignatures(Certificate $certificate, string $contentHash, User $actor, array $context): void
    {
        $stale = CertificateSignature::query()->where('certificate_id', $certificate->id)->where('signed_content_hash', '<>', $contentHash)->orderBy('id')->get();

        if ($stale->isNotEmpty()) {
            CertificateSignature::query()->whereIn('id', $stale->pluck('id'))->delete();
            self::logDiscarded($certificate, $stale, $actor, $context, 'CONTENT_CHANGED');
        }
    }

    /**
     * Clarification 14 y B4: ya revertida la firma rechazada, descarta en
     * otra transacción las firmas señaladas (si el certificado sigue siendo
     * borrador) y sube `version`.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private static function discardRejected(Certificate $certificate, CertificateSigningRejected $rejection, User $actor, array $context): void
    {
        if ($rejection->signatureIds === []) {
            return;
        }

        DB::transaction(function () use ($certificate, $rejection, $actor, $context) {
            $locked = Certificate::query()->whereKey($certificate->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isDraft()) {
                return;
            }

            $signatures = CertificateSignature::query()->where('certificate_id', $locked->id)->whereIn('id', $rejection->signatureIds)->orderBy('id')->get();

            if ($signatures->isEmpty()) {
                return;
            }

            CertificateSignature::query()->whereIn('id', $signatures->pluck('id'))->delete();
            $locked->forceFill(['version' => $locked->version + 1])->save();
            self::logDiscarded($locked, $signatures, $actor, $context, $rejection->reason);
        });
    }

    /**
     * B3: con las casillas y los ids de las firmas descartadas.
     *
     * @param  Collection<int, CertificateSignature>  $signatures
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private static function logDiscarded(Certificate $certificate, Collection $signatures, ?User $actor, array $context, string $reason): void
    {
        SecurityEventLogger::log($context, 'CERTIFICATE_SIGNATURES_DISCARDED', 'SUCCESS', 'Firmas parciales del certificado descartadas.', $actor, [
            'certificate_id' => $certificate->id,
            'slots' => $signatures->pluck('slot')->sort()->values()->all(),
            'signature_ids' => $signatures->pluck('id')->sort()->values()->all(),
            'reason' => $reason,
            'acting_organization_id' => $actor?->tenant_organization_id,
        ]);
    }

    /**
     * B2: el rechazo de una firma, fuera de la transacción revertida.
     *
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private static function logRejected(Certificate $certificate, User $actor, string $slot, CodedUnprocessable $exception, array $context): void
    {
        SecurityEventLogger::log($context, 'CERTIFICATE_SIGN_REJECTED', 'FAILURE', 'Firma de una casilla del certificado rechazada.', $actor, [
            'certificate_id' => $certificate->id,
            'slot' => $slot,
            'code' => $exception->apiCode,
            'acting_organization_id' => $actor->tenant_organization_id,
        ]);
    }

    /** @param  list<string>  $written */
    private static function deleteWritten(array $written): void
    {
        foreach ($written as $path) {
            PdfDocumentRenderer::deleteWritten($path);
        }
    }

    private static function signedContentChanged(): CodedConflict
    {
        return CodedConflict::because(
            self::SIGNED_CONTENT_CHANGED, 'certificate',
            'El contenido del certificado (p. ej. las fechas o el método del tratamiento) cambió desde que lo revisó. Recargue el certificado y vuelva a firmar.',
        );
    }

    /**
     * Clarification 15 (M2): el nombre y el documento del firmante son los de
     * la persona del usuario; no se toman del cuerpo de la petición.
     *
     * @return array{name: string, document_type: string, document_number: string}
     */
    private static function signerIdentity(User $actor): array
    {
        $person = $actor->person()->first(['id', 'full_name', 'document_type', 'document_number']);
        $name = trim((string) $person?->full_name);
        $type = trim((string) $person?->document_type);
        $number = trim((string) $person?->document_number);

        if ($name === '' || $type === '' || $number === '') {
            throw CodedUnprocessable::because(
                self::SIGNER_IDENTITY_REQUIRED, 'signer',
                'Para firmar, complete su ficha de persona con su nombre y su documento de identidad.',
            );
        }

        return ['name' => mb_substr($name, 0, 200), 'document_type' => mb_substr($type, 0, 20), 'document_number' => mb_substr($number, 0, 50)];
    }

    /**
     * Contracts §7 (FR-020, FR-021; Clarifications 14, 18, 27; RN-130 a
     * RN-133). En UNA transacción, con la solicitud y luego el certificado
     * bloqueados (el mismo orden que `CertificateReadiness`): borrador o ya
     * revocado → 422 `NOT_ISSUED` (spec 029: sin vencimiento); versión distinta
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
     * Devuelve lo asignado por ítem (fechas y métodos) para compararlo con lo
     * firmado (Clarification 14).
     *
     * @param  Collection<int, CertificateItem>  $items
     * @return array<int, array{treated_from: ?string, treated_until: ?string, methods: list<string>}>
     */
    private static function applyTreatments(Certificate $certificate, Collection $items): array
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

        return $treated;
    }

    /**
     * Research R8: instantánea congelada que se imprime y cuya huella
     * canónica va en el pie (`signed_content_hash`). Spec 029 (FR-006 a
     * FR-008): sin vigencia, corriente, peligrosidad ni método; con las
     * organizaciones transportadoras y sus placas, y las tres firmas
     * (`format` 2; los emitidos antes no cambian).
     *
     * @param  Collection<int, CertificateItem>  $items
     * @param  Collection<string, CertificateSignature>  $signatures  por casilla
     * @return array<string, mixed>
     */
    private static function snapshot(Certificate $certificate, $items, string $code, Carbon $issuedAt, Collection $signatures): array
    {
        // `load` (no `loadMissing`): la emisión pudo cargar antes las partes sin el NIT (el PDF salía con "NIT —").
        $certificate->load([
            'gestorOrganization:id,legal_name,tax_id', 'generatorOrganization:id,legal_name,tax_id',
            'generatorBranch:id,name,address', 'serviceRequest:id,uuid,request_code', 'replaces:id,certificate_code',
        ]);

        $rows = $items->map(fn (CertificateItem $item) => [
            'waste_id' => $item->waste_id,
            'waste_name' => $item->waste?->name,
            'quantity_kg' => bcadd((string) $item->quantity_kg, '0', 3),
            'treated_from' => $item->treated_from?->toDateString(),
            'treated_until' => $item->treated_until?->toDateString(),
            'treatment_name' => $item->treatment_name_snapshot,
        ])->values()->all();

        return [
            'format' => 2,
            'certificate_uuid' => $certificate->uuid,
            'certificate_code' => $code,
            'version_number' => $certificate->version_number,
            'replaces_code' => $certificate->replaces?->certificate_code,
            'issued_at' => $issuedAt,
            'service_request' => ['uuid' => $certificate->serviceRequest?->uuid, 'code' => $certificate->serviceRequest?->request_code],
            'gestor' => ['legal_name' => $certificate->gestorOrganization?->legal_name, 'tax_id' => $certificate->gestorOrganization?->tax_id],
            'generator' => ['legal_name' => $certificate->generatorOrganization?->legal_name, 'tax_id' => $certificate->generatorOrganization?->tax_id],
            'branch' => ['name' => $certificate->generatorBranch?->name, 'address' => $certificate->generatorBranch?->address],
            'carriers' => self::carriers($certificate),
            'items' => $rows,
            'total_kg' => array_reduce($rows, fn (string $carry, array $row) => bcadd($carry, $row['quantity_kg'], 3), '0.000'),
            'signatures' => collect(CertificateSignature::SLOTS)->map(fn (string $label, string $slot) => [
                'slot' => $slot,
                'label' => $label,
                'name' => $signatures[$slot]->signer_name ?? null,
                'document_type' => $signatures[$slot]->signer_document_type ?? null,
                'document_number' => $signatures[$slot]->signer_document_number ?? null,
                'signed_at' => isset($signatures[$slot]) ? $signatures[$slot]->signed_at?->toIso8601ZuluString() : null,
            ])->values()->all(),
        ];
    }

    /**
     * Spec 029 (FR-007, Clarification 7): organizaciones que transportaron
     * los residuos del certificado (la del recorrido de cada recepción de sus
     * fuentes: el gestor, el generador en autotransporte o el Subgestor),
     * con la placa de cada recorrido ("Sin placa" si no tiene vehículo).
     *
     * @return list<array{legal_name: ?string, tax_id: ?string, plates: list<string>}>
     */
    public static function carriers(Certificate $certificate): array
    {
        $rows = DB::table('certificate_item_sources as s')
            ->join('certificate_items as i', 'i.id', '=', 's.certificate_item_id')
            ->join('weight_distribution_lines as l', 'l.id', '=', 's.weight_distribution_line_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_routes as tr', 'tr.id', '=', 'r.transport_route_id')
            ->join('organizations as o', 'o.id', '=', 'tr.organization_id')
            ->leftJoin('unload_requests as ur', 'ur.id', '=', 'r.unload_request_id')
            ->leftJoin('vehicles as v', 'v.id', '=', DB::raw('COALESCE(tr.vehicle_id, ur.vehicle_id)'))
            ->where('i.certificate_id', $certificate->id)
            ->distinct()
            ->orderBy('o.legal_name')->orderBy('o.id')->orderBy('tr.id')
            ->get(['o.id', 'o.legal_name', 'o.tax_id', 'tr.id as route_id', 'v.plate_number']);

        return $rows->groupBy('id')->map(fn ($routes) => [
            'legal_name' => $routes->first()->legal_name,
            'tax_id' => $routes->first()->tax_id,
            'plates' => $routes->unique('route_id')->map(fn (object $route) => $route->plate_number ?? 'Sin placa')->unique()->values()->all(),
        ])->values()->all();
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
