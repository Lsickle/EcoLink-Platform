<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteTreatmentApprovalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

// esquema-bd: waste_treatment_approvals -- "Evaluación del Gestor". Acceso
// CRUZADO controlado (patrón distinto del resto del proyecto, que solo
// conoce acceso dual platform-staff-vs-tenant): `organization_id` de ESTA
// fila es SIEMPRE el GESTOR dueño de `branch_treatment_id` -- el Generador
// dueño de `waste_id` puede pertenecer a CUALQUIER otra organización. Ambos
// lados pueden VER la fila (isAccessibleBy()), pero solo el Gestor puede
// EDITARLA/EVALUARLA (isEditableBy()) -- el dueño del residuo únicamente la
// creó al elegir el tratamiento, nunca gestiona sus términos.
//
// `technical_status`/`commercial_status` son ejes INDEPENDIENTES (ver
// WasteController::WasteTreatmentApprovalController y
// Waste::hasViableTreatment()) -- ninguno de los dos se toca vía
// store()/update(), solo vía los endpoints de transición dedicados
// (approveTechnical/rejectTechnical/approveCommercial/rejectCommercial/
// quote/negotiate/cancel), mismo criterio que `Waste::status`.
//
// Sin `created_by`/`updated_by` -- confirmado contra esquema-bd (a
// diferencia de `branch_treatments`/`wastes`, esta tabla no los define).
//
// esquema-bd (item 17/D-WF-02): `technical_status`/`commercial_status` YA NO
// son columnas VARCHAR reales -- se migraron a `technical_status_id`/
// `commercial_status_id` (FK `respel_statuses`, motor de Workflow genérico,
// ver migración `add_respel_status_ids_to_waste_treatment_approvals_table`).
// Enfoque elegido (documentado en el resumen de la tarea, no silencioso):
// se CONSERVAN `technical_status`/`commercial_status` como ATRIBUTOS
// VIRTUALES (accessor + mutator, `Attribute::make()`) que traducen
// transparentemente entre el código CORTO ya esperado por todo el resto del
// código/tests (`PENDING`/`APPROVED`/... , `DRAFT`/`QUOTED`/...) y el código
// PREFIJADO real del catálogo (`TECH_*`/`COM_*`) -- minimiza el radio de
// cambio: el controller, los seeders de demo, la factory y los tests
// existentes siguen leyendo/escribiendo `$approval->technical_status` sin
// enterarse del FK subyacente. Alternativa descartada: reescribir TODOS los
// consumidores para usar `technical_status_id` + código prefijado
// directamente -- más "correcto" en el largo plazo pero mucho mayor riesgo
// de regresión en este lote, sin beneficio inmediato (el corto plazo ya
// necesita el FK para el motor de Workflow, no para exponer el prefijo).
#[Fillable([
    'tenant_organization_id', 'organization_id', 'waste_id', 'branch_treatment_id',
    'forwarded_by_organization_id',
    'delegated_by_organization_id',
    'unit_price', 'currency', 'billing_unit', 'minimum_quantity', 'maximum_quantity',
    'requires_lab_analysis', 'requires_sds', 'requires_special_transport',
    'requires_special_ppe', 'restrictions', 'commercial_notes',
    'technical_notes', 'valid_from', 'valid_until', 'detailed_notes',
    'is_active', 'metadata',
    // Spec 008 (R4): términos comerciales del Subgestor. Sus estados y quién
    // aprobó no son fillable: solo los mueven los endpoints de transición.
    'intermediary_unit_price', 'intermediary_currency', 'intermediary_billing_unit',
    'intermediary_commercial_notes',
])]
class WasteTreatmentApproval extends Model
{
    /** @use HasFactory<WasteTreatmentApprovalFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    /**
     * Prefijos de `respel_statuses.code` por eje (RespelStatusSeeder) --
     * únicos consumidores de la traducción código-corto <-> código-prefijado
     * de los accessors/mutators de abajo.
     */
    private const TECHNICAL_PREFIX = 'TECH_';

    private const COMMERCIAL_PREFIX = 'COM_';

    /**
     * `technical_status`/`commercial_status` no son columnas reales -- deben
     * declararse explícitamente para aparecer en `toArray()`/`toJson()`
     * (contrato de API ya consumido por el frontend/tests: `technical_status:
     * 'APPROVED'`, no `'TECH_APPROVED'`).
     */
    protected $appends = ['technical_status', 'commercial_status', 'intermediary_technical_status', 'intermediary_commercial_status'];

    /**
     * Revisión de seguridad T031 (A1), deny-by-default: los campos del
     * Subgestor no se serializan salvo que `TreatmentApprovalPresenter` los
     * haga visibles para el propio Subgestor o EcoLink.
     */
    protected $hidden = [
        'intermediary_technical_status_id', 'intermediary_technical_status',
        'intermediary_technical_approved_at', 'intermediary_technical_approved_by', 'intermediary_technical_notes',
        'intermediary_commercial_status_id', 'intermediary_commercial_status',
        'intermediary_commercial_approved_at', 'intermediary_commercial_approved_by',
        'intermediary_unit_price', 'intermediary_currency', 'intermediary_billing_unit', 'intermediary_commercial_notes',
        'intermediaryTechnicalApprovedBy', 'intermediaryCommercialApprovedBy',
    ];

    /**
     * `technical_status_id`/`commercial_status_id` son NOT NULL sin default
     * de columna (a diferencia de las viejas columnas VARCHAR, que sí tenían
     * `DEFAULT 'PENDING'`/`DEFAULT 'DRAFT'`) -- varios consumidores
     * (`storeForWaste()`, `usePreapprovedMatch()`) crean filas SIN fijar
     * explícitamente el eje técnico/comercial, confiando en que "nace
     * PENDING/DRAFT" (ver docblock de la clase). Se replica ese default a
     * nivel de aplicación en `creating()`, mismo criterio que
     * `WorkflowLog::booted()` para `occurred_at`.
     */
    protected static function booted(): void
    {
        static::creating(function (self $approval) {
            $approval->technical_status_id ??= static::respelStatusIdForCode(self::TECHNICAL_PREFIX.'PENDING');
            $approval->commercial_status_id ??= static::respelStatusIdForCode(self::COMMERCIAL_PREFIX.'DRAFT');

            // Spec 008 (FR-008, R1): con intermediario (reenvío o delegada)
            // nacen la técnica del Subgestor en PENDING y su comercial en
            // DRAFT. La CHECK de la tabla exige ambas si y solo si hay
            // intermediario.
            if ($approval->hasIntermediary()) {
                // La delegada cuenta como la aprobación técnica del Subgestor
                // (FR-005): nace APPROVED; la reenviada, PENDING.
                $approval->intermediary_technical_status_id ??= static::respelStatusIdForCode(
                    self::TECHNICAL_PREFIX.($approval->delegated_by_organization_id !== null ? 'APPROVED' : 'PENDING'),
                );
                $approval->intermediary_commercial_status_id ??= static::respelStatusIdForCode(self::COMMERCIAL_PREFIX.'DRAFT');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'unit_price' => 'decimal:2',
            'minimum_quantity' => 'decimal:2',
            'maximum_quantity' => 'decimal:2',
            'requires_lab_analysis' => 'boolean',
            'requires_sds' => 'boolean',
            'requires_special_transport' => 'boolean',
            'requires_special_ppe' => 'boolean',
            'technical_approved_at' => 'datetime',
            'commercial_approved_at' => 'datetime',
            'intermediary_technical_approved_at' => 'datetime',
            'intermediary_commercial_approved_at' => 'datetime',
            'intermediary_unit_price' => 'decimal:2',
            'valid_from' => 'date',
            'valid_until' => 'date',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    /**
     * Accessor/mutator del eje TÉCNICO -- ver docblock de la clase. `get`
     * traduce `TECH_APPROVED` -> `APPROVED`; `set` traduce en sentido
     * inverso y resuelve el `id` real de `respel_statuses`.
     */
    protected function technicalStatus(): Attribute
    {
        return Attribute::make(
            get: fn () => static::stripPrefix(static::respelStatusCodeForId($this->technical_status_id), self::TECHNICAL_PREFIX),
            set: fn (?string $value) => [
                'technical_status_id' => static::respelStatusIdForCode($value === null ? null : self::TECHNICAL_PREFIX.$value),
            ],
        );
    }

    /**
     * Accessor/mutator del eje COMERCIAL -- mismo criterio que
     * `technicalStatus()`.
     */
    protected function commercialStatus(): Attribute
    {
        return Attribute::make(
            get: fn () => static::stripPrefix(static::respelStatusCodeForId($this->commercial_status_id), self::COMMERCIAL_PREFIX),
            set: fn (?string $value) => [
                'commercial_status_id' => static::respelStatusIdForCode($value === null ? null : self::COMMERCIAL_PREFIX.$value),
            ],
        );
    }

    /**
     * Spec 008 (R1): técnica del Subgestor, mismo patrón que
     * `technicalStatus()`. NULL si la evaluación no tiene intermediario.
     */
    protected function intermediaryTechnicalStatus(): Attribute
    {
        return Attribute::make(
            get: fn () => static::stripPrefix(static::respelStatusCodeForId($this->intermediary_technical_status_id), self::TECHNICAL_PREFIX),
            set: fn (?string $value) => [
                'intermediary_technical_status_id' => static::respelStatusIdForCode($value === null ? null : self::TECHNICAL_PREFIX.$value),
            ],
        );
    }

    /**
     * Spec 008 (R1): comercial del Subgestor, mismo patrón que
     * `commercialStatus()`.
     */
    protected function intermediaryCommercialStatus(): Attribute
    {
        return Attribute::make(
            get: fn () => static::stripPrefix(static::respelStatusCodeForId($this->intermediary_commercial_status_id), self::COMMERCIAL_PREFIX),
            set: fn (?string $value) => [
                'intermediary_commercial_status_id' => static::respelStatusIdForCode($value === null ? null : self::COMMERCIAL_PREFIX.$value),
            ],
        );
    }

    /** Spec 008: la evaluación pasó por un Subgestor (reenvío o delegada). */
    public function hasIntermediary(): bool
    {
        return $this->intermediaryOrganizationId() !== null;
    }

    /**
     * El Subgestor de la cadena. `delegated_by` gana sobre `forwarded_by`,
     * misma regla que `CommercialCounterpartyService::resolveForApproval()`.
     */
    public function intermediaryOrganizationId(): ?int
    {
        $id = $this->delegated_by_organization_id ?? $this->forwarded_by_organization_id;

        return $id === null ? null : (int) $id;
    }

    /**
     * Spec 008 (R3, FR-007): vigente, con la técnica del Gestor aprobada y,
     * si hubo Subgestor, también la suya. Es lo que hace viable la evaluación
     * para una Solicitud de Servicio. Lo comercial no cuenta (FR-010).
     */
    public function isTechnicallyComplete(): bool
    {
        return $this->is_active
            && $this->technical_status === 'APPROVED'
            && ($this->intermediary_technical_status_id === null || $this->intermediary_technical_status === 'APPROVED');
    }

    /** Spec 008 (FR-004): la técnica del Gestor o la del Subgestor fue rechazada. */
    public function isTechnicallyRejected(): bool
    {
        return $this->technical_status === 'REJECTED' || $this->intermediary_technical_status === 'REJECTED';
    }

    /**
     * Spec 008 (R3): versión en consulta de `isTechnicallyComplete()`, para
     * los scopes de viabilidad sin N+1.
     */
    public function scopeTechnicallyComplete(Builder $query): Builder
    {
        $approvedId = static::respelStatusIdForCode(self::TECHNICAL_PREFIX.'APPROVED');

        return $query->where('is_active', true)
            ->where('technical_status_id', $approvedId)
            ->where(fn (Builder $query) => $query->whereNull('intermediary_technical_status_id')
                ->orWhere('intermediary_technical_status_id', $approvedId));
    }

    /**
     * Filas que `$organizationId` ve SOLO como dueño del residuo (ni Gestor
     * evaluador ni Subgestor intermediario). `IS DISTINCT FROM`: las columnas
     * del intermediario suelen ser NULL. Extraído de
     * `WasteTreatmentApprovalController@index` para la spec 017 (T027).
     */
    public function scopeOwnedOnlyBy(Builder $query, int $organizationId): Builder
    {
        return $query
            ->whereRaw('organization_id IS DISTINCT FROM ?', [$organizationId])
            ->whereRaw('forwarded_by_organization_id IS DISTINCT FROM ?', [$organizationId])
            ->whereRaw('delegated_by_organization_id IS DISTINCT FROM ?', [$organizationId])
            ->whereHas('waste', fn (Builder $query) => $query->where('organization_id', $organizationId));
    }

    /**
     * Spec 017 (T019, research R4): evaluaciones que esperan la respuesta
     * técnica de `$organization` (equivalencia en `TreatmentApprovalAwaitingTest`):
     *   - como Gestor evaluador (`organization_id`): técnica TECH_PENDING o
     *     TECH_UNDER_REVIEW;
     *   - como Subgestor (`delegated_by ?? forwarded_by`): su técnica pendiente,
     *     solo con la del Gestor ya aprobada (spec 008 FR-003: el Subgestor
     *     decide después).
     */
    public function scopeAwaitingTechnicalResponseBy(Builder $query, Organization $organization): Builder
    {
        $id = fn (string $code) => static::respelStatusIdForCode(self::TECHNICAL_PREFIX.$code);

        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->where('organization_id', $organization->id)
                ->whereIn('technical_status_id', array_filter([$id('PENDING'), $id('UNDER_REVIEW')])))
            ->orWhere(function (Builder $query) use ($organization, $id) {
                $approved = $id('APPROVED');
                $pending = $id('PENDING');

                // Revisión T036a: sin el estado en el catálogo, `where(col, null)`
                // sería `IS NULL`; la rama no devuelve nada.
                if ($approved === null || $pending === null) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $query->whereRaw('organization_id IS DISTINCT FROM ?', [$organization->id])
                    ->whereRaw('COALESCE(delegated_by_organization_id, forwarded_by_organization_id) = ?', [$organization->id])
                    ->where('technical_status_id', $approved)
                    ->where('intermediary_technical_status_id', $pending);
            }));
    }

    /**
     * Filtro por el estado técnico que VE el Generador dueño (R6): en una
     * cadena, la técnica combinada; en una directa, la del Gestor.
     */
    public function scopeOwnerTechnicalStatusCode(Builder $query, string $shortCode): Builder
    {
        $id = fn (string $code) => static::respelStatusIdForCode(self::TECHNICAL_PREFIX.$code);
        $approved = $id('APPROVED');
        $rejected = $id('REJECTED');

        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->whereNull('intermediary_technical_status_id')->technicalStatusCode($shortCode))
            ->orWhere(fn (Builder $query) => $query->whereNotNull('intermediary_technical_status_id')->where(match ($shortCode) {
                'APPROVED' => fn (Builder $query) => $query->where('technical_status_id', $approved)->where('intermediary_technical_status_id', $approved),
                'REJECTED' => fn (Builder $query) => $query->where('technical_status_id', $rejected)->orWhere('intermediary_technical_status_id', $rejected),
                'PENDING' => fn (Builder $query) => $query->where('technical_status_id', '!=', $rejected)
                    ->where('intermediary_technical_status_id', '!=', $rejected)
                    ->whereNot(fn (Builder $query) => $query->where('technical_status_id', $approved)->where('intermediary_technical_status_id', $approved)),
                default => fn (Builder $query) => $query->whereRaw('1 = 0'),
            })));
    }

    /**
     * Filtro por la comercial que VE el Generador dueño (R6): la del
     * Subgestor si hubo intermediario, la del Gestor si es directa.
     */
    public function scopeOwnerCommercialStatusCode(Builder $query, string $shortCode): Builder
    {
        $id = static::respelStatusIdForCode(self::COMMERCIAL_PREFIX.$shortCode);

        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->whereNull('intermediary_commercial_status_id')->where('commercial_status_id', $id))
            ->orWhere('intermediary_commercial_status_id', $id));
    }

    public function technicalRespelStatus(): BelongsTo
    {
        return $this->belongsTo(RespelStatus::class, 'technical_status_id');
    }

    public function commercialRespelStatus(): BelongsTo
    {
        return $this->belongsTo(RespelStatus::class, 'commercial_status_id');
    }

    /**
     * Filtra por código CORTO del eje técnico (ej. `APPROVED`), traduciendo
     * al código prefijado real de `respel_statuses` -- usado por
     * `WasteTreatmentApprovalController::index()`/`preapprovedMatches()` en
     * vez de comparar contra una columna VARCHAR que ya no existe.
     */
    public function scopeTechnicalStatusCode(Builder $query, string $shortCode): Builder
    {
        return $query->where('technical_status_id', static::respelStatusIdForCode(self::TECHNICAL_PREFIX.$shortCode));
    }

    /**
     * Mismo criterio que `scopeTechnicalStatusCode()`, para el eje comercial.
     */
    public function scopeCommercialStatusCode(Builder $query, string $shortCode): Builder
    {
        return $query->where('commercial_status_id', static::respelStatusIdForCode(self::COMMERCIAL_PREFIX.$shortCode));
    }

    /**
     * Resuelve el `id` de `respel_statuses` para un código PREFIJADO
     * (`TECH_*`/`COM_*`). Deliberadamente SIN memoización estática/`once()`:
     * en la suite de tests (RefreshDatabase por transacción + secuencias de
     * Postgres, que NO son transaccionales) un mismo proceso PHP puede ver
     * IDs distintos para el mismo `code` entre tests -- cachear por proceso
     * referenciaría el `id` sembrado por un test anterior ya revertido,
     * produciendo un FK inválido/silencioso. El catálogo es minúsculo (11
     * filas) y esta consulta nunca es un hot path -- el costo de no
     * memoizar es despreciable frente a ese riesgo. `public` porque el
     * controller también lo necesita para resolver el código PREFIJADO
     * destino (`to_status_code`) de una transición del motor de Workflow.
     */
    public static function respelStatusIdForCode(?string $code): ?int
    {
        if ($code === null) {
            return null;
        }

        return RespelStatus::query()->where('code', $code)->value('id');
    }

    /**
     * Inverso de `respelStatusIdForCode()` -- mismo criterio (sin
     * memoización, ver docblock de arriba).
     */
    public static function respelStatusCodeForId(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return RespelStatus::query()->where('id', $id)->value('code');
    }

    private static function stripPrefix(?string $code, string $prefix): ?string
    {
        return $code === null ? null : Str::after($code, $prefix);
    }

    /**
     * El GESTOR evaluador -- dueño de `branch_treatment_id`, requerido.
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * El residuo evaluado -- puede pertenecer a CUALQUIER otra
     * organización distinta de `organization_id` (el Gestor).
     */
    public function waste(): BelongsTo
    {
        return $this->belongsTo(Waste::class);
    }

    public function branchTreatment(): BelongsTo
    {
        return $this->belongsTo(BranchTreatment::class);
    }

    /**
     * Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders
     * reales, 2026-08-09). `NULL` = solicitud creada directamente por el
     * dueño del residuo (comportamiento anterior, sin cambios). No-`NULL` =
     * el Subgestor que reenvió la solicitud en nombre del Generador -- ver
     * `WasteTreatmentApprovalController::storeForWaste()` (quién la fija) y
     * `show()`/`index()`/`indexForWaste()` (ocultamiento condicional de
     * `waste.organization` frente al Gestor evaluador cuando no es NULL).
     */
    public function forwardedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'forwarded_by_organization_id');
    }

    /**
     * Quien REGISTRO esta evaluacion en nombre de un Gestor de referencia
     * (Fase 2, 2026-08-15). NULL = evaluacion normal, hecha por el propio
     * Gestor dentro de EcoLink. Distinto de `forwardedByOrganization()`,
     * que es del lado del RESIDUO -- ver la migracion.
     */
    public function delegatedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'delegated_by_organization_id');
    }

    public function technicalApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technical_approved_by');
    }

    public function commercialApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'commercial_approved_by');
    }

    public function intermediaryTechnicalApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'intermediary_technical_approved_by');
    }

    public function intermediaryCommercialApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'intermediary_commercial_approved_by');
    }

    /**
     * Acceso de LECTURA -- ahora TRES vías (antes dos) pueden ver la fila:
     * el Gestor evaluador (`organization_id`), el dueño del residuo
     * (`waste->organization_id`), y -- cadena Generador -> Subgestor ->
     * Gestor, confirmado por stakeholders reales 2026-08-09 -- el Subgestor
     * que la reenvió (`forwarded_by_organization_id`), para que pueda
     * seguir el estado de lo que reenvió en nombre de su Generador cliente.
     * Además de platform staff. Acceso de solo LECTURA para los tres lados
     * que no son el Gestor evaluador -- ver `isEditableBy()`, sin cambios.
     */
    public function isAccessibleBy(User $actor): bool
    {
        return $actor->isPlatformStaff()
            || $this->organization_id === $actor->tenant_organization_id
            || $this->waste?->organization_id === $actor->tenant_organization_id
            || $this->forwarded_by_organization_id === $actor->tenant_organization_id
            // Spec 008 (FR-009): el Subgestor que registró una delegada
            // gestiona su comercial sobre ella, así que también la ve.
            || $this->delegated_by_organization_id === $actor->tenant_organization_id;
    }

    /**
     * Acceso de ESCRITURA -- SOLO el Gestor evaluador (`organization_id`) o
     * platform staff. El dueño del residuo puede ver pero nunca editar los
     * términos de la evaluación de un Gestor ajeno.
     */
    public function isEditableBy(User $actor): bool
    {
        return $actor->isPlatformStaff() || $this->organization_id === $actor->tenant_organization_id;
    }
}
