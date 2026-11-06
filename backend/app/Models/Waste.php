<?php

namespace App\Models;

use App\Services\PreapprovedCatalogPresenter;
use App\Models\Concerns\HasUuid;
use Database\Factories\WasteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

// esquema-bd: wastes -- núcleo del Módulo Residuos (declaración +
// clasificación). Acceso DUAL, mismo patrón exacto que
// `Branch`/`Vehicle`/`BranchTreatment`: platform staff gestiona TODOS los
// residuos, un admin de tenant (o usuario con `wastes.read`) solo los de su
// propia organización -- ver `isAccessibleBy()`/`WastePolicy`. SIN
// restricción de business_role (confirmado por el usuario).
//
// `status` (ciclo de vida BR/DEC/REV/CLS/APR/SUS -- ver constantes) es
// DISTINTO de
// `operational_status_id` (catálogo `waste_operational_statuses`) -- dos
// conceptos distintos, ver docblock de la migración.
//
// `waste_danger` es un campo DERIVADO/CACHE -- NUNCA en el Fillable (nunca
// se acepta como input directo del cliente), se recalcula exclusivamente vía
// `recalculateWasteDanger()` (forceFill), invocado tras cualquier cambio en
// `waste_hazard_characteristics` (ver WasteController::syncHazardCharacteristics()).
// `status`/`last_classification_review_at` tampoco están en el Fillable --
// se gestionan exclusivamente vía los endpoints de transición de workflow
// (submit/reject) y la evaluación del Gestor, nunca vía store()/update().
#[Fillable([
    'tenant_organization_id', 'organization_id', 'branch_id', 'waste_category_id',
    'code', 'name', 'description', 'waste_type_id', 'is_template', 'is_preapproved',
    'preapproved_by_organization_id', 'requires_characterization', 'requires_sds',
    'physical_state_id', 'measurement_unit_id', 'average_weight', 'generation_frequency_id',
    'requires_special_transport', 'requires_special_ppe', 'operational_status_id',
    'quantity', 'generation_date', 'internal_reference', 'operational_notes',
    'is_active', 'metadata', 'created_by', 'updated_by',
])]
class Waste extends Model
{
    /** @use HasFactory<WasteFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    /*
     * Ciclo de vida del residuo (modelo confirmado por el usuario, 2026-08-14).
     *
     *   BR --submit--> DEC --toma--> REV --aprob. técnica--> CLS --aprob. final--> APR
     *                   ^                                                          |
     *                   +---- rechazo técnico (con observación) ----+      EcoLink |
     *                                                                      APR <-> SUS
     *
     * `REV -> CLS` y `CLS -> APR` son AUTOMÁTICAS: las dispara la resolución de
     * la evaluación (`WasteTreatmentApprovalController`), no un botón aparte
     * que se pueda olvidar. El estado del residuo lo gobierna el GESTOR que
     * evalúa, no su dueño.
     *
     * `APR` es lo ÚNICO que habilita una Solicitud de Servicio.
     *
     * `RCH` (Rechazado) se retiró: figuraba en etiquetas y filtros pero ninguna
     * transición lo producía -- rechazar devolvía (y devuelve) a un estado
     * anterior, nunca a RCH.
     */
    public const STATUS_DRAFT = 'BR';

    public const STATUS_DECLARED = 'DEC';

    public const STATUS_IN_REVIEW = 'REV';

    public const STATUS_CLASSIFIED = 'CLS';

    public const STATUS_APPROVED = 'APR';

    public const STATUS_SUSPENDED = 'SUS';

    /** Orden real del flujo de declaración (espejo de `WASTE_DECLARATION_STATUSES` del frontend). */
    public const DECLARATION_FLOW_STATUSES = [
        self::STATUS_DRAFT, self::STATUS_DECLARED, self::STATUS_IN_REVIEW,
        self::STATUS_CLASSIFIED, self::STATUS_APPROVED, self::STATUS_SUSPENDED,
    ];

    /** Estados en los que el residuo NO es visible para una contraparte vinculada. */
    public const STATUSES_HIDDEN_CROSS_TENANT = [self::STATUS_DRAFT];

    /**
     * Estados que impiden pedir una evaluación nueva. Al borrador invisible se
     * suma `SUS`: un residuo retirado de circulación no debe volver a
     * ofrecerse a un Gestor. Un `APR` sí puede reenviarse -- una evaluación
     * adicional no lo hace retroceder (lo garantiza `syncWasteStatus()`).
     */
    public const STATUSES_NOT_FORWARDABLE = [self::STATUS_DRAFT, self::STATUS_SUSPENDED];

    /**
     * Origen preaprobado (spec 004, research D1): elegido con la tarjeta
     * "Residuo Preaprobado". La clasificación queda fija (FR-008).
     */
    public const PREAPPROVED_SOURCE_TEMPLATE = 'TEMPLATE';

    /**
     * Origen preaprobado (spec 004, research D1): elegido con la sugerencia
     * pasiva. La clasificación sigue editable (FR-017b).
     */
    public const PREAPPROVED_SOURCE_SUGGESTION = 'SUGGESTION';

    /** Prefijo del código interno que propone el sistema (RN-047). */
    public const CODE_PREFIX = 'RES-';

    /**
     * RN-047 ("todo residuo deberá poseer un código interno único"): si nadie
     * escribió un código, el residuo nace con el consecutivo de su
     * organización -- cubre el alta manual, la carga masiva y los
     * preaprobados por igual. El usuario puede cambiarlo después (decisión
     * del usuario, 2026-11-03).
     */
    protected static function booted(): void
    {
        static::creating(function (Waste $waste) {
            if (blank($waste->code) && $waste->organization_id !== null) {
                $waste->code = self::nextCodeFor($waste->organization_id);
            }
        });
    }

    /**
     * Siguiente `RES-NNNN` de la organización: uno más que el mayor código con
     * ese formato, contando también los eliminados para no reutilizar un
     * número ya visto en rótulos o reportes. Los códigos escritos a mano con
     * otro formato no cuentan. Dos altas simultáneas pueden calcular el mismo
     * número; el índice único `(organization_id, code)` rechaza la segunda.
     */
    public static function nextCodeFor(int $organizationId): string
    {
        $highest = static::withTrashed()
            ->where('organization_id', $organizationId)
            ->whereRaw('code ~ ?', ['^'.self::CODE_PREFIX.'[0-9]+$'])
            ->max(DB::raw('CAST(SUBSTRING(code FROM '.(strlen(self::CODE_PREFIX) + 1).') AS BIGINT)'));

        return self::CODE_PREFIX.str_pad((string) ((int) $highest + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Spec 006 US8 (T029c): `preapproved_by_organization_id` es el id del
     * Gestor del preaprobado heredado. Se oculta en TODA serialización del
     * residuo (deny-by-default): ninguna pantalla lo usa y el origen visible
     * ya viaja enmascarado en `preapproved_source`. Se sigue leyendo en el
     * servidor como atributo normal.
     */
    protected $hidden = ['preapproved_by_organization_id'];

    protected function casts(): array
    {
        return [
            'is_template' => 'boolean',
            'is_preapproved' => 'boolean',
            'requires_characterization' => 'boolean',
            'requires_sds' => 'boolean',
            'average_weight' => 'decimal:2',
            'requires_special_transport' => 'boolean',
            'requires_special_ppe' => 'boolean',
            'last_classification_review_at' => 'datetime',
            'quantity' => 'decimal:2',
            'generation_date' => 'date',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function wasteCategory(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class);
    }

    public function wasteType(): BelongsTo
    {
        return $this->belongsTo(WasteType::class);
    }

    public function physicalState(): BelongsTo
    {
        return $this->belongsTo(PhysicalState::class);
    }

    public function measurementUnit(): BelongsTo
    {
        return $this->belongsTo(MeasurementUnit::class);
    }

    public function generationFrequency(): BelongsTo
    {
        return $this->belongsTo(GenerationFrequency::class);
    }

    public function operationalStatus(): BelongsTo
    {
        return $this->belongsTo(WasteOperationalStatus::class);
    }

    public function preapprovedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'preapproved_by_organization_id');
    }

    /**
     * Evaluación técnica del preaprobado del que sale este residuo (spec 004,
     * research D1, FR-014). `preapproved_source_approval_id` y
     * `preapproved_source_mode` NO están en el Fillable: solo los escriben los
     * endpoints dedicados, con `forceFill()`.
     */
    public function preapprovedSourceApproval(): BelongsTo
    {
        return $this->belongsTo(WasteTreatmentApproval::class, 'preapproved_source_approval_id');
    }

    /** FR-008: la clasificación de un residuo armado con la tarjeta "Residuo Preaprobado" es fija. */
    public function isClassificationLocked(): bool
    {
        return $this->preapproved_source_mode === self::PREAPPROVED_SOURCE_TEMPLATE;
    }

    /**
     * esquema-bd, punto 14: waste_stream_assignments (pivote N:M residuo<->
     * corriente Y/A, CON historial) -- relación hasMany hacia el modelo
     * pivote dedicado (permite eager-load anidado `wasteStreamAssignments.wasteStream`
     * en show(), a diferencia de un belongsToMany plano).
     */
    public function wasteStreamAssignments(): HasMany
    {
        return $this->hasMany(WasteStreamAssignment::class);
    }

    /**
     * Vista N:M plana, usada por `syncWasteStreams()` para el reemplazo
     * completo -- mismo mecanismo que `BranchTreatment::allowedWasteStreams()`.
     */
    public function wasteStreams(): BelongsToMany
    {
        return $this->belongsToMany(
            WasteStream::class,
            'waste_stream_assignments',
            'waste_id',
            'waste_stream_id',
        )->withPivot(['id', 'is_primary', 'classification_source', 'classified_at', 'classified_by', 'created_by']);
    }

    /**
     * esquema-bd, punto 14: waste_un_codes (pivote N:M residuo<->código UN,
     * espejo estructural de waste_stream_assignments).
     */
    public function wasteUnCodes(): HasMany
    {
        return $this->hasMany(WasteUnCode::class);
    }

    public function unCodes(): BelongsToMany
    {
        return $this->belongsToMany(
            UnCode::class,
            'waste_un_codes',
            'waste_id',
            'un_code_id',
        )->withPivot(['id', 'is_primary', 'classification_source', 'classified_at', 'classified_by', 'valid_from', 'valid_until', 'created_by']);
    }

    /**
     * esquema-bd, punto 14 (D-R04 revisado): waste_hazard_characteristics
     * (multi-select real, resuelve `waste_danger` -- ver
     * recalculateWasteDanger()).
     */
    public function wasteHazardCharacteristics(): HasMany
    {
        return $this->hasMany(WasteHazardCharacteristic::class);
    }

    public function hazardCharacteristics(): BelongsToMany
    {
        return $this->belongsToMany(
            HazardCharacteristic::class,
            'waste_hazard_characteristics',
            'waste_id',
            'hazard_characteristic_id',
        )->withPivot(['id', 'created_by']);
    }

    /**
     * Reemplazo completo de la clasificación con la forma de fila de la
     * clasificación manual (`classification_source=MANUAL`, quién y cuándo).
     * Compartido por `WasteController::sync*()` y `PreapprovedSourceApplier`
     * (/code-review de la spec 004, punto 8). No valida accesibilidad: eso es
     * de quien llama.
     *
     * @param  iterable<int>  $wasteStreamIds
     */
    public function replaceWasteStreams(iterable $wasteStreamIds, int $actorId): void
    {
        $this->wasteStreams()->sync(collect($wasteStreamIds)->mapWithKeys(fn ($id) => [$id => [
            'tenant_organization_id' => $this->tenant_organization_id,
            'organization_id' => $this->organization_id,
            'classification_source' => 'MANUAL',
            'classified_by' => $actorId,
            'classified_at' => now(),
            'created_by' => $actorId,
        ]])->all());
    }

    /** @param  iterable<int>  $unCodeIds */
    public function replaceUnCodes(iterable $unCodeIds, int $actorId): void
    {
        $this->unCodes()->sync(collect($unCodeIds)->mapWithKeys(fn ($id) => [$id => [
            'classification_source' => 'MANUAL',
            'classified_by' => $actorId,
            'classified_at' => now(),
            'created_by' => $actorId,
        ]])->all());
    }

    /**
     * Reemplaza las características de peligrosidad y recalcula
     * `waste_danger` (`recalculateWasteDanger()`).
     *
     * @param  iterable<int>  $hazardCharacteristicIds
     */
    public function replaceHazardCharacteristics(iterable $hazardCharacteristicIds, int $actorId): void
    {
        $this->hazardCharacteristics()->sync(
            collect($hazardCharacteristicIds)->mapWithKeys(fn ($id) => [$id => ['created_by' => $actorId]])->all()
        );
        $this->recalculateWasteDanger();
    }

    /**
     * Residuo PELIGROSO a efectos de exigir la ficha de seguridad al declarar
     * (decisión del usuario, 2026-11-03): al menos una corriente Y o A (los
     * dos listados de residuos peligrosos) o al menos una característica de
     * peligrosidad. Mismo criterio que el asistente de declaración.
     */
    public function isHazardous(): bool
    {
        return $this->wasteStreams()->whereIn('waste_streams.tipo', ['Y', 'A'])->exists()
            || $this->hazardCharacteristics()->exists();
    }

    /** Tiene una ficha de seguridad (SDS) vigente: máx. 1 activa (FileController). */
    public function hasActiveSds(): bool
    {
        return $this->activeSdsQuery()->exists();
    }

    /** La ficha de seguridad (SDS) vigente, si la hay (máx. 1 activa). */
    public function activeSdsFile(): ?File
    {
        return $this->activeSdsQuery()->latest('uploaded_at')->first();
    }

    /**
     * Resumen de la SDS vigente para las respuestas JSON (spec 004, FR-016b,
     * contracts/api.md): sin rutas de almacenamiento ni hash.
     *
     * @return array{id: int, original_filename: string, uploaded_at: mixed}|null
     */
    public function activeSdsSummary(): ?array
    {
        $file = $this->activeSdsFile();

        return $file === null ? null : [
            'id' => $file->id,
            'original_filename' => $file->original_filename,
            'uploaded_at' => $file->uploaded_at,
        ];
    }

    /** @return Builder<File> */
    private function activeSdsQuery(): Builder
    {
        return File::query()
            ->where('entity_type', 'WASTE')
            ->where('entity_id', $this->id)
            ->where('file_category', 'SDS')
            ->where('is_active', true);
    }

    /** Residuo de referencia de un Gestor (catálogo `waste_types.code = PREAPPROVED`). */
    public function isPreapprovedReference(): bool
    {
        return $this->waste_type_id !== null
            && $this->waste_type_id === WasteType::preapprovedTypeId();
    }

    /**
     * Origen preaprobado para las respuestas JSON (spec 004, FR-014,
     * contracts/api.md `GET wastes/{waste}`): de qué preaprobado y de qué
     * Gestor salió el residuo, y en qué modo. `null` sin origen.
     *
     * @return array{mode: string, treatment_approval_id: int, preapproved_waste: array{id: int, name: string}|null, organization: array{id: int, legal_name: string}|null}|null
     */
    public function preapprovedSourceSummary(?User $viewer = null): ?array
    {
        if ($this->preapproved_source_approval_id === null) {
            return null;
        }

        $approval = $this->preapprovedSourceApproval()->with(['waste:id,name', 'organization:id,legal_name'])->first();

        // Spec 006 US8 (T029c): el Generador dueño que llega al Gestor solo a
        // través de un Subgestor ve al Subgestor. EcoLink, el Subgestor y el
        // Gestor siguen viendo al Gestor.
        $generatorId = $viewer !== null && $approval !== null
            ? PreapprovedCatalogPresenter::generatorViewerOrganizationId($viewer, $this)
            : null;

        if ($generatorId !== null) {
            $intermediary = app(PreapprovedCatalogPresenter::class)
                ->visibleIntermediariesFor($generatorId, collect([(int) $approval->organization_id]))[(int) $approval->organization_id] ?? null;

            if ($intermediary !== null) {
                return [
                    'mode' => $this->preapproved_source_mode,
                    'treatment_approval_id' => $this->preapproved_source_approval_id,
                    'preapproved_waste' => $approval->waste ? ['id' => $approval->waste->id, 'name' => $approval->waste->name] : null,
                    'organization' => $intermediary,
                ];
            }
        }

        return [
            'mode' => $this->preapproved_source_mode,
            'treatment_approval_id' => $this->preapproved_source_approval_id,
            'preapproved_waste' => $approval?->waste ? ['id' => $approval->waste->id, 'name' => $approval->waste->name] : null,
            'organization' => $approval?->organization ? ['id' => $approval->organization->id, 'legal_name' => $approval->organization->legal_name] : null,
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * esquema-bd: waste_treatment_approvals -- "Evaluación del Gestor".
     * `organization_id` de esas filas es el GESTOR evaluador, NUNCA el
     * dueño de este residuo -- ver docblock de WasteTreatmentApproval.
     */
    public function treatmentApprovals(): HasMany
    {
        return $this->hasMany(WasteTreatmentApproval::class);
    }

    /**
     * Spec 005 (FR-001): sedes de la organización donde este residuo NO se
     * genera. Reemplaza a `branch_id`, obsoleta para residuos de Generador
     * (FR-022, research R4).
     */
    public function excludedBranches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_waste_exclusions')
            ->withPivot(['id', 'organization_id', 'created_by'])
            ->withTimestamps();
    }

    /**
     * Spec 005 (FR-001): residuos que aplican en la sede, es decir, sin
     * exclusión en ella. Lo usan la pestaña Residuos de la sede y los
     * residuos elegibles de una solicitud de servicio (FR-011).
     *
     * Consulta `branch_waste_exclusions` DIRECTAMENTE y no la relación
     * `excludedBranches()`: la relación aplicaría el scope `SoftDeletes` de
     * `Branch` y una sede borrada dejaría de excluir aquí, mientras que la
     * validación de ítems de `ServiceRequestController` (que también lee la
     * tabla directa) sí lo rechazaría (revisión de código, spec 005).
     *
     * @param  Builder<Waste>  $query
     */
    public function scopeAppliesToBranch(Builder $query, int $branchId): Builder
    {
        return $query->whereNotExists(fn ($exclusions) => $exclusions
            ->selectRaw('1')
            ->from('branch_waste_exclusions')
            ->whereColumn('branch_waste_exclusions.waste_id', 'wastes.id')
            ->where('branch_waste_exclusions.branch_id', $branchId));
    }

    /**
     * Eje de aislamiento tenant-vs-platform-staff -- mismo criterio y misma
     * firma que `Branch::isAccessibleBy()`/`Vehicle::isAccessibleBy()`.
     */
    public function isAccessibleBy(User $actor): bool
    {
        return $actor->isPlatformStaff() || $this->organization_id === $actor->tenant_organization_id;
    }

    /**
     * Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders
     * reales, 2026-08-09; NO reemplaza `isAccessibleBy()`, es una vía
     * ADICIONAL de solo VER + solicitar evaluación, nunca de editar/
     * clasificar/rechazar -- ver `WastePolicy::view()`/`requestEvaluation()`).
     * `true` si existe una relación `generator_subgestor_relationships`
     * ACTIVA donde este residuo pertenece al Generador y el actor pertenece
     * al Subgestor autorizado, Y el residuo ya salió de Borrador (`status !=
     * 'BR'`, corrección confirmada por el usuario 2026-08-12 tras la pasada
     * de `especialista-seguridad`: la visibilidad cruzada arranca en
     * "Declarado", no mientras el Generador todavía lo está armando).
     */
    public function isForwardableBySubgestor(User $actor): bool
    {
        return ! in_array($this->status, self::STATUSES_NOT_FORWARDABLE, true)
            && GeneratorSubgestorRelationship::query()
                ->where('generator_organization_id', $this->organization_id)
                ->where('subgestor_organization_id', $actor->tenant_organization_id)
                ->where('is_active', true)
                ->exists();
    }

    /**
     * Corrección del modelo de negocio confirmada por el usuario, 2026-08-12:
     * un residuo YA DECLARADO (`status != 'BR'`, ver docblock de
     * `isForwardableBySubgestor()`) debe ser visible automáticamente para
     * CUALQUIER Gestor con relación comercial ACTIVA hacia el Generador dueño
     * -- sin que nadie tenga que "solicitar evaluación" primero. Mismo patrón
     * exacto que `isForwardableBySubgestor()` de arriba, pero consultando
     * `generator_gestor_relationships` -- y, a diferencia del Subgestor (que
     * solo puede REENVIAR el residuo a un Gestor ajeno), el Gestor con esta
     * relación puede además OFRECER su propio tratamiento directamente (ver
     * `WasteTreatmentApprovalController::storeForWaste()`), porque él mismo
     * es quien evaluaría/trataría el residuo -- no un intermediario.
     */
    public function isForwardableByGestor(User $actor): bool
    {
        return ! in_array($this->status, self::STATUSES_NOT_FORWARDABLE, true)
            && GeneratorGestorRelationship::query()
                ->where('generator_organization_id', $this->organization_id)
                ->where('gestor_organization_id', $actor->tenant_organization_id)
                ->where('is_active', true)
                ->exists();
    }

    /**
     * "Tratamiento viable": existe AL MENOS UNA evaluación activa con el eje
     * TÉCNICO aprobado.
     *
     * El eje COMERCIAL dejó de exigirse (confirmado por el usuario,
     * 2026-08-14): los stakeholders priorizan la viabilización técnica, y el
     * proceso comercial -- precio, condiciones -- ocurre FUERA de la
     * plataforma y ANTES de declarar el residuo. Exigirlo aquí bloqueaba el
     * flujo por información que se completa después, cuando llegue.
     *
     * Spec 008 (R3, FR-007): "viable" = alguna evaluación técnicamente
     * completa (`WasteTreatmentApproval::scopeTechnicallyComplete()`): la
     * técnica del Gestor y, si hubo Subgestor, también la suya. La Solicitud
     * de Servicio exige además el residuo en APR.
     */
    public function hasViableTreatment(): bool
    {
        return $this->treatmentApprovals()->technicallyComplete()->exists();
    }

    /**
     * Scope equivalente a hasViableTreatment(), para filtrar un listado
     * (ej. selector de residuos elegibles para Solicitud de Servicio) sin
     * una consulta N+1 por fila.
     */
    public function scopeWithViableTreatment(Builder $query): Builder
    {
        return $query->whereHas('treatmentApprovals', fn (Builder $query) => $query->technicallyComplete());
    }

    /**
     * Inverso exacto de `scopeWithViableTreatment()` -- "pendiente de
     * evaluación" (corrección del modelo de negocio, 2026-08-12): un residuo
     * SIN ninguna evaluación con ambos ejes aprobados. Combinado con la
     * visibilidad cross-tenant ya existente (`WasteController::
     * applyOrganizationVisibility()`), es la consulta que alimenta la
     * "bandeja compartida" de un Gestor/Subgestor vinculado -- no requiere
     * columna ni migración nueva, siempre queda sincronizado porque se
     * calcula en cada consulta.
     */
    public function scopeWithoutViableTreatment(Builder $query): Builder
    {
        return $query->whereDoesntHave('treatmentApprovals', fn (Builder $query) => $query->technicallyComplete());
    }

    /**
     * `waste_danger` (derivado/cache, esquema-bd punto 14, L-38): se
     * recalcula como la característica de MAYOR `risk_level` entre las
     * seleccionadas en `waste_hazard_characteristics` para este residuo.
     * Guarda el `code` de esa característica, o NULL si no hay ninguna
     * seleccionada. Invocado desde el modelo (no el controller) después de
     * cualquier cambio en la pivote -- ver
     * WasteController::syncHazardCharacteristics().
     */
    public function recalculateWasteDanger(): void
    {
        $topCharacteristic = $this->hazardCharacteristics()
            ->orderByDesc('risk_level')
            ->first();

        $this->forceFill(['waste_danger' => $topCharacteristic?->code])->save();
    }

    /**
     * Resuelve el `code` cacheado en `waste_danger` a la fila completa de
     * `hazard_characteristics` (para que la UI pueda mostrar `name`, no el
     * código corto -- pedido explícito del usuario, la peligrosidad debe
     * leerse siempre con la palabra completa). `code` es UNIQUE en el
     * catálogo (ver HazardCharacteristicSeeder), por eso alcanza con un
     * `belongsTo` simple sin pasar por la pivote `waste_hazard_characteristics`.
     */
    public function wasteDangerCharacteristic(): BelongsTo
    {
        return $this->belongsTo(HazardCharacteristic::class, 'waste_danger', 'code');
    }
}
