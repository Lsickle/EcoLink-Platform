<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\MeasurementUnit;
use App\Models\SecurityLog;
use App\Models\UnCode;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteOperationalStatus;
use App\Models\WasteStream;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use App\Notifications\WasteRejectedNotification;
use App\Services\CommercialCounterpartyService;
use App\Services\TreatmentApprovalPresenter;
use App\Services\OrganizationNotifier;
use App\Services\PreapprovedTreatmentInheritanceService;
use App\Services\WasteEvaluationStatusService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Núcleo del Módulo Residuos (declaración + clasificación). Acceso DUAL,
 * mismo patrón exacto que `VehicleController`/`BranchTreatmentController`:
 * platform staff gestiona TODOS los residuos; un admin de tenant (o usuario
 * con `wastes.read`) solo los de su propia organización -- ver
 * `Waste::isAccessibleBy()`/`WastePolicy`. SIN restricción de business_role
 * (confirmado por el usuario: "cualquier rol de negocio puede registrar
 * residuos").
 *
 * Workflow de declaración (`wastes.status`, SIN motor de workflow
 * configurable, confirmado por el usuario): BR (Borrador, inicial) -> DEC
 * (Declarado) -> REV (En Revisión) -> CLS (Clasificado); RCH (Rechazado,
 * reversible a BR desde DEC o REV). Endpoints dedicados
 * (submit/reject), cada uno gateado por su PROPIO
 * permiso (`wastes.submit`/`.review`/`.classify`/`.reject`) -- a diferencia
 * de activate()/deactivate() (que SÍ siguen el patrón doble-permiso ya
 * establecido: `Gate::authorize('update', ...)` + el permiso específico).
 */
class WasteController extends Controller
{
    use LogsSecurityEvents;

    // Incluye los eventos de EVALUACIÓN (2026-08-14): antes la pestaña
    // Actividad solo mostraba el ciclo de declaración, así que una evaluación
    // ya resuelta -- con tratamiento asignado -- no dejaba ningún rastro
    // visible en el residuo. Para que estos eventos crucen el filtro
    // `metadata->waste_id`, `WasteTreatmentApprovalController` ahora los
    // registra con `waste_id` (antes solo llevaban
    // `waste_treatment_approval_id` + `organization_id`).
    private const WASTE_EVENTS = [
        'WASTE_CREATED', 'WASTE_UPDATED', 'WASTE_ACTIVATED', 'WASTE_DEACTIVATED',
        'WASTE_SUBMITTED', 'WASTE_REVIEW_STARTED', 'WASTE_CLASSIFIED', 'WASTE_REJECTED',
        'WASTE_TREATMENT_APPROVAL_CREATED', 'WASTE_TREATMENT_APPROVAL_UPDATED',
        'WASTE_TREATMENT_APPROVAL_QUOTED', 'WASTE_TREATMENT_APPROVAL_NEGOTIATING',
        'WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED', 'WASTE_TREATMENT_APPROVAL_TECHNICAL_REJECTED',
        'WASTE_TREATMENT_APPROVAL_COMMERCIAL_APPROVED', 'WASTE_TREATMENT_APPROVAL_COMMERCIAL_REJECTED',
        'WASTE_TREATMENT_APPROVAL_CANCELLED', 'WASTE_TREATMENT_APPROVAL_PREAPPROVED_MATCH_USED',
        // Spec 004 (research D8, FR-019): origen preaprobado y herencia al declarar.
        'WASTE_PREAPPROVED_SOURCE_SET', 'WASTE_TREATMENT_APPROVAL_PREAPPROVED_INHERITED',
        'WASTE_PREAPPROVED_INHERITANCE_SKIPPED', 'WASTE_PREAPPROVED_SOURCE_CLEARED',
        'WASTE_PREAPPROVED_ACCESS_DENIED',
        // Transiciones que ahora dispara la EVALUACION (2026-08-14), mas la
        // suspension/reactivacion exclusiva de EcoLink.
        'WASTE_APPROVED', 'WASTE_RETURNED_TO_DECLARED', 'WASTE_SUSPENDED', 'WASTE_REACTIVATED',
        // Fase 2: asignacion en nombre de un Gestor de referencia.
        'WASTE_TREATMENT_APPROVAL_DELEGATED',
        // Spec 006: solicitudes de evaluación a un Gestor o Subgestor.
        'WASTE_EVALUATION_REQUESTED', 'WASTE_EVALUATION_FORWARDED', 'WASTE_EVALUATION_ASSIGNED', 'WASTE_EVALUATION_DECLINED',
        // Spec 008 (revisión T031 A2): técnica y comercial del Subgestor. Son
        // las acciones de la contraparte real del Generador en una cadena.
        'WASTE_TREATMENT_APPROVAL_SUB_TECH_APPROVED', 'WASTE_TREATMENT_APPROVAL_SUB_TECH_REJECTED',
        'WASTE_TREATMENT_APPROVAL_SUB_QUOTED', 'WASTE_TREATMENT_APPROVAL_SUB_NEGOTIATING',
        'WASTE_TREATMENT_APPROVAL_SUB_COM_APPROVED', 'WASTE_TREATMENT_APPROVAL_SUB_COM_REJECTED',
        'WASTE_TREATMENT_APPROVAL_SUB_CANCELLED',
    ];

    /**
     * Spec 008 (revisión T031 A2): eventos del eje del GESTOR sobre una
     * evaluación. En una cadena con Subgestor, el Generador no los ve: su
     * contraparte es el Subgestor (FR-013, SC-004).
     */
    private const GESTOR_AXIS_EVENTS = [
        'WASTE_TREATMENT_APPROVAL_UPDATED',
        'WASTE_TREATMENT_APPROVAL_QUOTED', 'WASTE_TREATMENT_APPROVAL_NEGOTIATING',
        'WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED', 'WASTE_TREATMENT_APPROVAL_TECHNICAL_REJECTED',
        'WASTE_TREATMENT_APPROVAL_COMMERCIAL_APPROVED', 'WASTE_TREATMENT_APPROVAL_COMMERCIAL_REJECTED',
        'WASTE_TREATMENT_APPROVAL_CANCELLED',
    ];

    /**
     * `organization_id` como filtro SOLO tiene efecto para platform staff --
     * mismo criterio que `VehicleController::index()`.
     */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Waste::class);
        $actor = $request->user();

        $search = $request->input('search');
        $organizationId = $request->input('organization_id');
        // Spec 005 (FR-022, research R4): sin filtro `branch_id`. Un residuo
        // de Generador ya no tiene sede: aplica en todas salvo exclusión
        // (`branch_waste_exclusions`), y el filtro no tenía consumidor.
        $wasteCategoryId = $request->input('waste_category_id');
        $status = $request->input('status');
        $operationalStatusId = $request->input('operational_status_id');
        $withViableTreatment = $request->boolean('with_viable_treatment');
        $pendingEvaluation = $request->boolean('pending_evaluation');

        $sortableColumns = ['name', 'code', 'status', 'created_at'];
        $sort = in_array($request->input('sort'), $sortableColumns, true) ? $request->input('sort') : 'created_at';
        $direction = strtolower((string) $request->input('direction')) === 'asc' ? 'asc' : 'desc';

        $wastes = Waste::query()
            ->when(! $actor->isPlatformStaff(), fn ($query) => $this->applyOrganizationVisibility($query, $actor))
            ->when($actor->isPlatformStaff() && $organizationId, fn ($query) => $query->where('organization_id', $organizationId))
            ->when($search, function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'ILIKE', "%{$search}%")
                        ->orWhere('code', 'ILIKE', "%{$search}%");
                });
            })
            ->when($wasteCategoryId, fn ($query) => $query->where('waste_category_id', $wasteCategoryId))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($operationalStatusId, fn ($query) => $query->where('operational_status_id', $operationalStatusId))
            // Gap de contrato (frontend, wizard de Solicitudes de Servicio,
            // Paso 2): scopeWithViableTreatment() ya existía en el modelo
            // pero nunca se exponía como filtro -- forzaba un workaround
            // N+1 en el cliente. Filtro ADITIVO, no reemplaza el scoping de
            // organización de arriba.
            ->when($withViableTreatment, fn ($query) => $query->withViableTreatment())
            // "Bandeja de pendientes" (corrección del modelo de negocio,
            // 2026-08-12): combinado con `applyOrganizationVisibility()` de
            // arriba, es la vista compartida que ve cualquier Gestor/
            // Subgestor con relación activa -- residuos de sus Generadores
            // clientes que todavía no tienen ninguna evaluación aprobada.
            // Un residuo ya APROBADO (o SUSPENDIDO) NO es trabajo pendiente,
            // aunque su evaluacion no cumpla `withoutViableTreatment()` --
            // sin esto se quedaba para siempre en la bandeja del Gestor como
            // si nadie lo hubiera evaluado. Se consulta aparte, con el filtro
            // de estado `APR` (decision del usuario, 2026-08-18).
            ->when($pendingEvaluation, fn ($query) => $this->applyPendingEvaluation($query))
            // Spec 005 (FR-022): sin `branch:id,name`; la sede del residuo ya no se muestra.
            ->with([
                'organization:id,legal_name', 'wasteCategory:id,code,name', 'wasteDangerCharacteristic:code,name',
                // Spec 008 (T028): para `evaluation_summary`, sin N+1.
                'treatmentApprovals' => fn ($query) => $query->where('is_active', true)->select(TreatmentApprovalPresenter::SUMMARY_COLUMNS),
            ])
            ->orderBy($sort, $direction)
            ->paginate($request->integer('per_page', 15));

        // Spec 008 (R7, T028): estado técnico y comercial por separado, según
        // quién mira. La relación se retira de la respuesta.
        $presenter = new TreatmentApprovalPresenter;
        $wastes->getCollection()->each(function (Waste $waste) use ($presenter, $actor) {
            $waste->evaluation_summary = $presenter->wasteEvaluationSummary($waste, $actor);
            $waste->unsetRelation('treatmentApprovals');
        });

        return response()->json([
            ...$wastes->toArray(),
            'kpis' => $this->statusKpis($actor),
        ]);
    }

    public function show(Request $request, Waste $waste)
    {
        Gate::authorize('view', $waste);
        $actor = $request->user();

        $waste->load([
            'organization:id,legal_name',
            // Spec 005 (FR-022): sin `branch:id,name` (ver index()).
            'wasteCategory',
            'wasteType',
            'physicalState',
            'measurementUnit',
            'generationFrequency',
            'operationalStatus',
            'wasteStreamAssignments.wasteStream',
            'wasteUnCodes.unCode',
            'wasteHazardCharacteristics.hazardCharacteristic',
            'wasteDangerCharacteristic:code,name',
            'createdBy:id,username',
            'updatedBy:id,username',
        ]);

        // Waste::hasViableTreatment() ya existía como método del modelo
        // (lote de Evaluación del Gestor), pero nunca se exponía en la
        // respuesta JSON -- el frontend necesita este booleano para el
        // badge "Tratamiento Viable" sin duplicar la regla de negocio en el
        // cliente. Se fija explícitamente aquí (no vía $appends/accessor en
        // el modelo) porque no hay un patrón ya establecido en el proyecto
        // para exponer un método de dominio como campo derivado, y esto
        // evita que Waste::toArray() lo calcule (consulta adicional) en
        // contextos donde no se necesita (ej. index()).
        $waste->has_viable_treatment = $waste->hasViableTreatment();

        // Spec 008 (R7, T028): estado técnico y comercial de la evaluación
        // vigente más avanzada, según quién mira.
        $waste->load(['treatmentApprovals' => fn ($query) => $query->where('is_active', true)->select(TreatmentApprovalPresenter::SUMMARY_COLUMNS)]);
        $waste->evaluation_summary = (new TreatmentApprovalPresenter)->wasteEvaluationSummary($waste, $actor);
        $waste->unsetRelation('treatmentApprovals');

        // Qué diálogo de evaluación ofrece el frontend; la autorización real
        // vive en `WastePolicy` (reutilizada vía Gate::allows para no
        // duplicarla). Spec 006 (research R3): 'request' para el dueño o
        // EcoLink (abre el modal de contrapartes, sin tratamientos), 'offer'
        // para el Gestor vinculado ("Ofrecer mi tratamiento") y `null` para
        // los demás. Antes eran 'owner'/'forward'/'offer': el Subgestor ya no
        // reenvía desde el residuo, lo hace sobre su solicitud (FR-010).
        $treatmentApprovalMode = null;
        if (Gate::allows('requestEvaluation', $waste)) {
            $treatmentApprovalMode = 'request';
        } elseif (Gate::allows('offerTreatment', $waste)) {
            $treatmentApprovalMode = 'offer';
        }
        $waste->treatment_approval_mode = $treatmentApprovalMode;

        // WF-WST-014 (decisión 2026-11-05): si el actor puede pedir corrección
        // ahora mismo, para que el frontend no duplique la regla. Mismo
        // patrón que `treatment_approval_mode`.
        // Spec 006 (FR-018): quién lo sigue evaluando, solo para el dueño y el
        // personal de EcoLink. El Generador ve la contraparte visible (FR-013);
        // EcoLink, además, la cadena Subgestor -> Gestor (`forwarded_to`).
        if ($waste->isAccessibleBy($actor)) {
            $waste->evaluating_organizations = app(WasteEvaluationStatusService::class)
                ->evaluatingOrganizations($waste, revealChain: $actor->isPlatformStaff());
        }

        // Spec 006 (FR-002, FR-020): el botón "Registrar Evaluación Externa"
        // solo para EcoLink o un Subgestor vinculado; nunca para el dueño.
        $waste->can_register_delegated_evaluation = Gate::allows('registerDelegatedEvaluation', $waste);

        $waste->can_reject = Gate::allows('reject', $waste)
            && in_array($waste->status, [Waste::STATUS_DECLARED, Waste::STATUS_IN_REVIEW], true);

        // Spec 004, FR-014: de qué preaprobado salió el residuo (se conserva
        // después de declarar). Forma en contracts/api.md. Solo para el lado
        // dueño o EcoLink (/code-review punto 5, mismo criterio que A1): un
        // Gestor/Subgestor vinculado ve el residuo pero no de qué Gestor
        // -- posible competidor -- ni de qué preaprobado salió.
        $waste->preapproved_source = $waste->isAccessibleBy($actor) ? $waste->preapprovedSourceSummary($actor) : null;

        return response()->json(['waste' => $waste]);
    }

    /**
     * Código que el sistema propone para un residuo nuevo (RN-047) -- el
     * asistente lo muestra prellenado y editable. Mismo scoping que `store()`:
     * un tenant admin siempre recibe el de SU organización.
     */
    public function nextCode(Request $request)
    {
        Gate::authorize('create', Waste::class);
        $actor = $request->user();

        if ($actor->isPlatformStaff()) {
            $request->validate(['organization_id' => ['required', 'integer', 'exists:organizations,id']]);
        }

        $organizationId = $actor->isPlatformStaff()
            ? $request->integer('organization_id')
            : $actor->tenant_organization_id;

        return response()->json(['code' => Waste::nextCodeFor($organizationId)]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Waste::class);
        $actor = $request->user();

        // Anti-role-smuggling (mismo criterio que
        // VehicleController::store()): un tenant admin SIEMPRE crea en SU
        // propia organización, sin importar lo que venga en el payload.
        $organizationId = $actor->isPlatformStaff()
            ? $request->integer('organization_id')
            : $actor->tenant_organization_id;

        $rules = $this->validationRules();

        if ($actor->isPlatformStaff()) {
            $rules['organization_id'] = ['required', 'integer', 'exists:organizations,id'];
        }

        $data = $request->validate($rules);
        $data['organization_id'] = $organizationId;

        // Defaults a nivel de aplicación (esquema-bd: FK NOT NULL sin
        // default de esquema posible) -- OPERATIONAL/KG/ACTIVE.
        $data['waste_type_id'] ??= $this->defaultCatalogId(WasteType::class, 'OPERATIONAL');
        $data['measurement_unit_id'] ??= $this->defaultCatalogId(MeasurementUnit::class, 'KG');
        $data['operational_status_id'] ??= $this->defaultCatalogId(WasteOperationalStatus::class, 'ACTIVE');

        // `waste_danger`/`status`/`last_classification_review_at` NUNCA se
        // aceptan del cliente -- ver docblock de Waste. `is_active` siempre
        // nace en true, `is_template`/`is_preapproved`/
        // `preapproved_by_organization_id` quedan en su default de esquema
        // (false/false/NULL) salvo que el cliente los envíe explícitamente
        // (is_template sí es editable por el usuario, preapproved_* NO --
        // ver alcance de este lote).
        unset($data['preapproved_by_organization_id']);
        $data['is_active'] = true;
        $data['created_by'] = $actor->id;
        $data['updated_by'] = $actor->id;

        try {
            $waste = Waste::query()->create($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'code' => ['Ya existe un residuo con este código en la organización.'],
            ]);
        }

        $this->logSecurityEvent(
            $request, 'WASTE_CREATED', 'SUCCESS',
            "Residuo '{$waste->name}' creado.", $actor,
            ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id],
        );

        return response()->json(['waste' => $waste->fresh(['organization:id,legal_name', 'wasteType', 'measurementUnit', 'operationalStatus'])], 201);
    }

    /**
     * `organization_id` NO editable tras creación -- mismo criterio que
     * `Branch`/`Vehicle`/`BranchTreatment`.
     */
    public function update(Request $request, Waste $waste)
    {
        Gate::authorize('update', $waste);
        $actor = $request->user();

        $rules = $this->validationRules(sometimes: true);
        $data = $request->validate($rules);
        unset($data['organization_id'], $data['preapproved_by_organization_id']);

        // El estado operativo (is_active) se gestiona vía
        // activate()/deactivate(); el workflow de declaración (status) vía
        // submit()/reject() y la evaluación del Gestor -- ninguno editable
        // aquí, mismo criterio granular que el resto del proyecto.
        unset($data['is_active']);

        $waste->fill($data);
        $waste->updated_by = $actor->id;

        try {
            $waste->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'code' => ['Ya existe un residuo con este código en la organización.'],
            ]);
        }

        $this->logSecurityEvent(
            $request, 'WASTE_UPDATED', 'SUCCESS',
            "Residuo '{$waste->name}' modificado.", $actor,
            ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id],
        );

        return response()->json(['waste' => $waste->fresh(['organization:id,legal_name', 'wasteType', 'measurementUnit', 'operationalStatus'])]);
    }

    public function activate(Request $request, Waste $waste)
    {
        Gate::authorize('update', $waste);
        abort_unless($request->user()->hasPermission('wastes.activate'), 403, 'No tiene permiso para activar residuos.');

        $waste->forceFill(['is_active' => true, 'updated_by' => $request->user()->id])->save();

        $this->logSecurityEvent(
            $request, 'WASTE_ACTIVATED', 'SUCCESS',
            "Residuo '{$waste->name}' activado.", $request->user(),
            ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id],
        );

        return response()->json(['waste' => $waste->fresh()]);
    }

    public function deactivate(Request $request, Waste $waste)
    {
        Gate::authorize('update', $waste);
        abort_unless($request->user()->hasPermission('wastes.deactivate'), 403, 'No tiene permiso para inactivar residuos.');

        $waste->forceFill(['is_active' => false, 'updated_by' => $request->user()->id])->save();

        $this->logSecurityEvent(
            $request, 'WASTE_DEACTIVATED', 'SUCCESS',
            "Residuo '{$waste->name}' inactivado.", $request->user(),
            ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id],
        );

        return response()->json(['waste' => $waste->fresh()]);
    }

    /**
     * BR -> DEC. Valida que tenga al menos 1 corriente Y/A o código UN
     * asignado, y los campos requeridos del wizard completos -- regla de
     * aplicación (no constraint de columna), ver docblock de la migración de
     * `wastes`.
     */
    public function submit(Request $request, Waste $waste, PreapprovedTreatmentInheritanceService $inheritance)
    {
        Gate::authorize('submit', $waste);

        if ($waste->status !== Waste::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede declarar un residuo en estado Borrador.'],
            ]);
        }

        $missing = [];

        if (blank($waste->name)) {
            $missing['name'] = ['El nombre es obligatorio para declarar el residuo.'];
        }

        foreach (['waste_category_id', 'quantity', 'measurement_unit_id', 'generation_frequency_id'] as $field) {
            if (blank($waste->{$field})) {
                $missing[$field] = ["El campo {$field} es obligatorio para declarar el residuo."];
            }
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        // RN-041 / D-R01, corregida por el usuario el 2026-11-05, y RN-044.
        // Antes se exigía SIEMPRE al menos una corriente Y/A o un código UN,
        // pero las corrientes Y/A son todas RESPEL: un residuo no peligroso no
        // tenía ninguna aplicable y no se podía declarar. Ahora:
        //   R1: con característica de peligrosidad -> al menos una corriente
        //       Y/A o un código UN.
        //   R2 (RN-044): con corriente Y/A -> al menos una característica.
        // Sin características ni corrientes, todo es opcional (un código UN
        // solo, sin características, también vale).
        $hasWasteStreams = $waste->wasteStreamAssignments()->exists();
        $hasHazardCharacteristics = $waste->wasteHazardCharacteristics()->exists();
        $classificationErrors = [];

        if ($hasHazardCharacteristics && ! $hasWasteStreams && ! $waste->wasteUnCodes()->exists()) {
            $classificationErrors['waste_stream_ids'] = ['Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.'];
        }

        if ($hasWasteStreams && ! $hasHazardCharacteristics) {
            $classificationErrors['hazard_characteristic_ids'] = ['Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).'];
        }

        if ($classificationErrors !== []) {
            throw ValidationException::withMessages($classificationErrors);
        }

        // Ficha de seguridad obligatoria para declarar un residuo peligroso
        // (decisión del usuario, 2026-11-03; revierte en parte la del
        // 2026-08-13, que la dejaba solo como exigencia del tratamiento: el
        // Gestor puede seguir pidiéndola al evaluar). Ver Waste::isHazardous().
        if ($waste->isHazardous() && ! $waste->hasActiveSds()) {
            throw ValidationException::withMessages([
                'sds' => ['La ficha de seguridad (SDS) es obligatoria para declarar un residuo peligroso (con corriente Y/A o característica de peligrosidad).'],
            ]);
        }

        // Spec 004 (research D3): declarar y heredar van en la MISMA
        // transacción, después de todas las validaciones de arriba (FR-011,
        // FR-017b, SC-003). Si la herencia falla a mitad, tampoco se declara.
        [$inheritedApproval, $warning] = DB::transaction(function () use ($request, $waste, $inheritance) {
            // Hallazgo B1 (especialista-seguridad, 2026-11-04): dos `submit`
            // simultáneos pasaban ambos el chequeo de Borrador de arriba y
            // declaraban/heredaban dos veces. Se relee con bloqueo de fila y
            // se vuelve a exigir Borrador.
            $locked = Waste::query()->whereKey($waste->id)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== Waste::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => ['Solo se puede declarar un residuo en estado Borrador.'],
                ]);
            }

            $waste->setRawAttributes($locked->getAttributes(), true);
            $waste->forceFill(['status' => Waste::STATUS_DECLARED, 'updated_by' => $request->user()->id])->save();

            $this->logSecurityEvent(
                $request, 'WASTE_SUBMITTED', 'SUCCESS',
                "Residuo '{$waste->name}' declarado.", $request->user(),
                ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id],
            );

            return $this->inheritPreapprovedSource($request, $waste, $inheritance);
        });

        return response()->json([
            'waste' => $waste->fresh(),
            'inherited_treatment_approval' => $inheritedApproval?->fresh(['organization:id,legal_name', 'branchTreatment.treatment', 'branchTreatment.branch:id,name']),
            'preapproved_warning' => $warning,
        ]);
    }

    /**
     * Herencia del tratamiento preaprobado al declarar (spec 004, research
     * D3). Revalida el origen elegido en Borrador:
     * - visibilidad para la organización dueña (FR-001..FR-004, FR-013);
     * - en `SUGGESTION`, ≥1 corriente Y/A o código UN en común (FR-017b); en
     *   `TEMPLATE` no se exige, la clasificación es la del origen;
     * - sin evaluación activa del mismo tratamiento de sede (FR-012).
     *
     * Válido: hereda (técnico APPROVED del origen, comercial DRAFT) y el
     * residuo queda APR (spec 008, T013: reemplaza el CLS de FR-011). Inválido: queda DEC, se limpia el
     * origen y se devuelve el aviso (FR-013). El origen válido se conserva
     * después de declarar (FR-014).
     *
     * @return array{0: ?WasteTreatmentApproval, 1: ?string}
     */
    private function inheritPreapprovedSource(Request $request, Waste $waste, PreapprovedTreatmentInheritanceService $inheritance): array
    {
        if ($waste->preapproved_source_approval_id === null) {
            return [null, null];
        }

        $source = $waste->preapprovedSourceApproval;
        $reason = $source === null
            ? PreapprovedTreatmentInheritanceService::REASON_NOT_VISIBLE
            : $inheritance->canInherit($waste, $source);

        if ($reason === null) {
            return [$inheritance->inherit($waste, $source, $request->user()), null];
        }

        $mode = $waste->preapproved_source_mode;
        $waste->forceFill(['preapproved_source_approval_id' => null, 'preapproved_source_mode' => null])->save();

        $this->logSecurityEvent(
            $request, 'WASTE_PREAPPROVED_INHERITANCE_SKIPPED', 'SUCCESS',
            "Residuo '{$waste->name}' declarado sin heredar el tratamiento preaprobado ({$reason}).", $request->user(),
            [
                'waste_id' => $waste->id,
                'organization_id' => $waste->organization_id,
                'reason' => $reason,
                'mode' => $mode,
                'source_approval_id' => $source?->id,
                'source_waste_id' => $source?->waste_id,
            ],
        );

        return [null, PreapprovedTreatmentInheritanceService::WARNINGS[$reason]];
    }

    /**
     * WF-WST-014, pedir corrección: DEC|REV -> BR (reversible). Guarda
     * `reason` en `security_logs` (metadata). Quién puede hacerlo lo decide
     * `WastePolicy::reject()` (decisión 2026-11-05: el Gestor vinculado y el
     * personal de EcoLink, ya no el dueño).
     *
     * `startReview()` (DEC->REV) y `classify()` (REV->CLS) se retiraron
     * (decisión 2026-11-05): desde la del 2026-08-14 esas transiciones las
     * dispara la evaluación del Gestor (`WasteEvaluationStatusService::
     * syncWasteStatus()`).
     */
    public function reject(Request $request, Waste $waste)
    {
        Gate::authorize('reject', $waste);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $actor = $request->user();
        // Spec 006 (FR-013): si el Gestor evalúa a través de un Subgestor, el
        // correo nombra al Subgestor -- la contraparte del Generador --, no al
        // Gestor real. Se resuelve antes de cerrar las solicitudes.
        $requestedBy = (new CommercialCounterpartyService)->visibleActorNameFor($waste, $actor);

        DB::transaction(function () use ($request, $actor, $waste, $data) {
            // Spec 006, T029b M5: el residuo se bloquea antes de leer su estado.
            $locked = Waste::query()->lockForUpdate()->findOrFail($waste->id);

            if (! in_array($locked->status, [Waste::STATUS_DECLARED, Waste::STATUS_IN_REVIEW], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Solo se puede rechazar un residuo en estado Declarado o En Revisión.'],
                ]);
            }

            $locked->forceFill(['status' => Waste::STATUS_DRAFT, 'updated_by' => $actor->id])->save();

            // Spec 006, T029b A1 (decisión del usuario, 2026-11-05): las
            // solicitudes de evaluación vivas (raíces e hijas) se cierran solas.
            // Con el residuo en Borrador nadie podría atenderlas, y al volver a
            // declarar el Generador pide de nuevo. Sin correos de declinación:
            // el Generador ya recibe el de corrección.
            $closedIds = WasteEvaluationRequest::query()
                ->where('waste_id', $locked->id)
                ->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($closedIds !== []) {
                WasteEvaluationRequest::query()->whereKey($closedIds)->update([
                    'status' => WasteEvaluationRequest::STATUS_DECLINED,
                    'decline_reason' => WasteEvaluationRequest::CLOSED_BY_CORRECTION_REASON,
                    'declined_by' => $actor->id,
                    'declined_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->logSecurityEvent(
                $request, 'WASTE_REJECTED', 'SUCCESS',
                "Residuo '{$locked->name}' rechazado: {$data['reason']}", $actor,
                ['waste_id' => $locked->id, 'organization_id' => $locked->organization_id, 'reason' => $data['reason'], 'closed_evaluation_request_ids' => $closedIds],
            );
        });

        // WF-WST-014 (decisión 2026-11-05): aviso al Generador DESPUÉS de la
        // transición, mismo orden que `ServiceRequestApprovalService`: si algo
        // falla antes, no se avisa de algo que no ocurrió. Lo reciben quienes
        // pueden corregir el residuo (`wastes.update`).

        OrganizationNotifier::notify(
            $waste->organization_id,
            'wastes.update',
            new WasteRejectedNotification($waste->fresh(), $requestedBy, $data['reason']),
        );

        return response()->json(['waste' => $waste->fresh()]);
    }

    /**
     * Reemplaza la pivote COMPLETA de corrientes Y/A asignadas -- mismo
     * patrón que `BranchTreatmentController::syncAllowedWasteStreams()`.
     */
    public function syncWasteStreams(Request $request, Waste $waste)
    {
        Gate::authorize('update', $waste);
        $this->assertClassificationNotLocked($waste, 'waste_stream_ids');

        $data = $request->validate([
            'waste_stream_ids' => ['present', 'array'],
            'waste_stream_ids.*' => [
                'integer', 'distinct',
                Rule::exists('waste_streams', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
        ]);

        $this->assertWasteStreamsAccessibleBy($data['waste_stream_ids'], $request->user());

        $waste->replaceWasteStreams($data['waste_stream_ids'], $request->user()->id);

        return response()->json(['waste' => $waste->fresh(['wasteStreamAssignments.wasteStream', 'wasteDangerCharacteristic:code,name'])]);
    }

    /**
     * Mismo patrón exacto que syncWasteStreams(), eje Códigos UN.
     */
    public function syncUnCodes(Request $request, Waste $waste)
    {
        Gate::authorize('update', $waste);
        $this->assertClassificationNotLocked($waste, 'un_code_ids');

        $data = $request->validate([
            'un_code_ids' => ['present', 'array'],
            'un_code_ids.*' => [
                'integer', 'distinct',
                Rule::exists('un_codes', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
        ]);

        $this->assertUnCodesAccessibleBy($data['un_code_ids'], $request->user());

        $waste->replaceUnCodes($data['un_code_ids'], $request->user()->id);

        return response()->json(['waste' => $waste->fresh(['wasteUnCodes.unCode', 'wasteDangerCharacteristic:code,name'])]);
    }

    /**
     * Reemplaza la pivote completa de características de peligrosidad Y
     * recalcula `waste_danger` (Waste::recalculateWasteDanger()) -- multi-
     * select real sobre un catálogo 100% global, sin problema de IDOR
     * cross-tenant (a diferencia de WasteStream/UnCode).
     */
    public function syncHazardCharacteristics(Request $request, Waste $waste)
    {
        Gate::authorize('update', $waste);
        $this->assertClassificationNotLocked($waste, 'hazard_characteristic_ids');

        $data = $request->validate([
            'hazard_characteristic_ids' => ['present', 'array'],
            'hazard_characteristic_ids.*' => [
                'integer', 'distinct',
                Rule::exists('hazard_characteristics', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
        ]);

        $waste->replaceHazardCharacteristics($data['hazard_characteristic_ids'], $request->user()->id);

        return response()->json(['waste' => $waste->fresh(['wasteHazardCharacteristics.hazardCharacteristic', 'wasteDangerCharacteristic:code,name'])]);
    }

    /**
     * Un residuo PREAPPROVED (catálogo de referencia del Gestor) solo se
     * modifica por `PreapprovedWasteController`, bajo `PreapprovedWastePolicy`.
     * Para las acciones que autorizan con `Gate` lo impone `WastePolicy`
     * (/code-review de la spec 004, 2026-11-04). `suspend()`/`reactivate()`
     * no pasan por la Policy (son exclusivas de EcoLink), así que aquí va el
     * mismo 403.
     */
    private function assertNotPreapprovedReference(Waste $waste): void
    {
        abort_if($waste->isPreapprovedReference(), 403, 'Un residuo preaprobado solo se gestiona desde Residuos Preaprobados.');
    }

    /**
     * Spec 004, FR-008 / research D5: un residuo armado con la tarjeta
     * "Residuo Preaprobado" (origen TEMPLATE) tiene la clasificación fija,
     * porque la validez del tratamiento preaprobado depende de ella. Aplica
     * en TODOS los estados y también al personal de EcoLink: la regla es del
     * residuo, no del actor. Va después de `Gate::authorize()` para no
     * cambiar la respuesta de quien no puede editar (sigue siendo 403).
     */
    private function assertClassificationNotLocked(Waste $waste, string $field): void
    {
        if ($waste->isClassificationLocked()) {
            throw ValidationException::withMessages([
                $field => ['La clasificación viene de un residuo preaprobado y no se puede modificar.'],
            ]);
        }
    }

    /**
     * POST /admin/wastes/{waste}/suspend -- APROBADO -> SUSPENDIDO.
     *
     * Un residuo aprobado NO retrocede (confirmado por el usuario,
     * 2026-08-14): ya arrastra solicitudes de servicio, programaciones y
     * posiblemente certificados emitidos. Devolverlo a Borrador rompería esa
     * trazabilidad. Suspender lo retira de circulación conservandola intacta.
     *
     * Exclusivo de EcoLink: ni el Gestor, ni el Subgestor, ni el Generador
     * pueden hacerlo -- se solicita por soporte.
     */
    public function suspend(Request $request, Waste $waste)
    {
        $this->assertPlatformStaffCanSuspend($request);
        $this->assertNotPreapprovedReference($waste);

        if ($waste->status !== Waste::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede suspender un residuo Aprobado.'],
            ]);
        }

        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $waste->forceFill(['status' => Waste::STATUS_SUSPENDED, 'updated_by' => $request->user()->id])->save();

        $this->logSecurityEvent(
            $request, 'WASTE_SUSPENDED', 'SUCCESS',
            "Residuo '{$waste->name}' suspendido: {$data['reason']}", $request->user(),
            ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id, 'reason' => $data['reason']],
        );

        return response()->json(['waste' => $waste->fresh()]);
    }

    /**
     * POST /admin/wastes/{waste}/reactivate -- SUSPENDIDO -> APROBADO.
     * Vuelve a la aprobación que ya tenía, sin repetir la evaluación.
     */
    public function reactivate(Request $request, Waste $waste)
    {
        $this->assertPlatformStaffCanSuspend($request);
        $this->assertNotPreapprovedReference($waste);

        if ($waste->status !== Waste::STATUS_SUSPENDED) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede reactivar un residuo Suspendido.'],
            ]);
        }

        $waste->forceFill(['status' => Waste::STATUS_APPROVED, 'updated_by' => $request->user()->id])->save();

        $this->logSecurityEvent(
            $request, 'WASTE_REACTIVATED', 'SUCCESS',
            "Residuo '{$waste->name}' reactivado.", $request->user(),
            ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id],
        );

        return response()->json(['waste' => $waste->fresh()]);
    }

    /**
     * DOS chequeos, no uno: el permiso `wastes.suspend` Y pertenecer al tenant
     * plataforma. El permiso solo no basta -- un admin de tenant podría tenerlo
     * asignado por error y esto es una accion reservada a EcoLink.
     */
    private function assertPlatformStaffCanSuspend(Request $request): void
    {
        abort_unless($request->user()->isPlatformStaff(), 403, 'Solo el staff de la plataforma puede suspender o reactivar un residuo.');
        abort_unless($request->user()->hasPermission('wastes.suspend'), 403, 'No tiene permiso para suspender o reactivar residuos.');
    }

    /**
     * Tab "Actividad" -- mismo patrón que `BranchTreatmentController::activity()`.
     */
    public function activity(Request $request, Waste $waste)
    {
        abort_unless($request->user()->hasPermission('audit.read'), 403, 'No tiene permiso para consultar la auditoría de residuos.');
        // MISMA accesibilidad que `WastePolicy::view()` (2026-08-14): antes
        // solo `isAccessibleBy()` -- dueño o platform staff -- así que un
        // Gestor/Subgestor vinculado veía el residuo y su evaluación pero
        // recibía 403 en la pestaña Actividad. Incoherente: si puede ver el
        // residuo, puede ver su trazabilidad.
        //
        // Se replican los tres caminos en vez de llamar a
        // `Gate::authorize('view')` a propósito: la política exige ADEMÁS
        // `wastes.read`, y este endpoint siempre se gateó con `audit.read`.
        // Delegar en ella sumaría un permiso que nadie pidió y podría dejar
        // fuera a un auditor que hoy sí entra.
        abort_unless(
            $waste->isAccessibleBy($request->user())
                || $waste->isForwardableBySubgestor($request->user())
                || $waste->isForwardableByGestor($request->user()),
            403,
            'No tiene acceso a este residuo.',
        );

        // Spec 006 (FR-013): del lado del Generador, los eventos de un Gestor
        // que evalúa a través de un Subgestor muestran la organización del
        // Subgestor como actor, sin el usuario del Gestor; y los eventos
        // internos de la cadena (reenvío, declinación de un reenvío) no se
        // muestran. El personal de EcoLink y los demás lo ven todo.
        $isGeneratorSide = ! $request->user()->isPlatformStaff() && $waste->isAccessibleBy($request->user());
        $hiddenEvaluators = $isGeneratorSide ? (new CommercialCounterpartyService)->hiddenEvaluatorsFor($waste) : [];

        // Spec 008 (revisión T031 A2): del lado del Generador se excluyen AL
        // LEER los eventos del eje del Gestor de las evaluaciones con
        // intermediario. Cubre los logs ya escritos sin modificarlos (RN-158).
        $chainApprovalIds = $isGeneratorSide
            ? WasteTreatmentApproval::query()
                ->withTrashed()
                ->where('waste_id', $waste->id)
                ->where(fn ($query) => $query->whereNotNull('forwarded_by_organization_id')->orWhereNotNull('delegated_by_organization_id'))
                ->pluck('id')
                ->map(fn ($id) => (string) $id)
                ->all()
            : [];

        $logs = SecurityLog::query()
            ->whereIn('event_type', self::WASTE_EVENTS)
            ->where('metadata->waste_id', $waste->id)
            ->when($isGeneratorSide, fn ($query) => $query->whereRaw("coalesce((metadata->>'hidden_from_generator')::boolean, false) = false"))
            ->when($chainApprovalIds !== [], fn ($query) => $query->where(fn ($query) => $query
                ->whereNotIn('event_type', self::GESTOR_AXIS_EVENTS)
                ->orWhereNull('metadata->waste_treatment_approval_id')
                ->orWhereNotIn(DB::raw("metadata->>'waste_treatment_approval_id'"), $chainApprovalIds)))
            // Spec 006, T029b M3: un tercero vinculado (ni dueño ni EcoLink)
            // solo ve los eventos de solicitudes de evaluación en las que su
            // organización es la solicitante o la destinataria.
            ->when(! $isGeneratorSide && ! $request->user()->isPlatformStaff(), fn ($query) => $query->where(fn ($query) => $query
                ->where('event_type', 'not like', 'WASTE_EVALUATION\_%')
                ->orWhere('metadata->requested_by_organization_id', (string) $request->user()->tenant_organization_id)
                ->orWhere('metadata->recipient_organization_id', (string) $request->user()->tenant_organization_id)))
            ->with('user:id,username,tenant_organization_id')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15));

        $logs->getCollection()->transform(function ($log) use ($hiddenEvaluators, $chainApprovalIds) {
            $masked = $log->user !== null ? ($hiddenEvaluators[$log->user->tenant_organization_id] ?? null) : null;

            return [
                'event_type' => $log->event_type,
                'description' => $this->activityDescriptionFor($log, $chainApprovalIds),
                'actor' => $masked !== null || $log->user === null ? null : ['id' => $log->user->id, 'username' => $log->user->username],
                // Spec 006: organización que se muestra como actor cuando se
                // oculta el usuario de un Gestor (null en los demás casos).
                'actor_organization' => $masked !== null ? ['id' => $masked->id, 'legal_name' => $masked->legal_name] : null,
                'created_at' => $log->occurred_at,
            ];
        });

        return response()->json($logs);
    }

    /**
     * Decisión del usuario 2026-11-06 (M4): la vuelta a Declarado por un
     * rechazo del GESTOR de una cadena lleva su motivo en la descripción; al
     * Generador se le muestra neutral. Se neutraliza AL LEER (no al escribir)
     * para cubrir también los logs ya escritos sin modificarlos (RN-158) y
     * conservar el motivo para el Subgestor, el Gestor y EcoLink. Si rechazó
     * el Subgestor (`rejected_by=INTERMEDIARY`), su motivo sí se muestra.
     *
     * @param  list<string>  $chainApprovalIds  vacío salvo del lado del Generador
     */
    private function activityDescriptionFor(SecurityLog $log, array $chainApprovalIds): string
    {
        $approvalId = $log->metadata['waste_treatment_approval_id'] ?? null;

        if ($log->event_type === 'WASTE_RETURNED_TO_DECLARED'
            && $approvalId !== null
            && in_array((string) $approvalId, $chainApprovalIds, true)
            && ($log->metadata['rejected_by'] ?? null) !== 'INTERMEDIARY') {
            return 'Residuo devuelto a Declarado tras un rechazo técnico.';
        }

        return $log->description;
    }

    /**
     * Tab "Evidencias" del wizard (Paso 4) -- lista los archivos ACTIVOS de
     * este residuo (esquema-bd: `files`, `entity_type='WASTE'`), agrupados
     * por `file_category` (`WASTE_PHOTO`/`SDS`/`ADDITIONAL_DOCUMENT`).
     * Misma autorización dual que el resto del controller (`view`, ya
     * exige `wastes.read` + accesibilidad vía `WastePolicy`).
     */
    public function files(Request $request, Waste $waste)
    {
        Gate::authorize('view', $waste);

        $fileCategory = $request->input('file_category');

        $files = File::query()
            ->where('entity_type', 'WASTE')
            ->where('entity_id', $waste->id)
            ->where('is_active', true)
            ->when($fileCategory, fn ($query) => $query->where('file_category', $fileCategory))
            ->orderByDesc('uploaded_at')
            ->get()
            ->groupBy('file_category');

        return response()->json(['files' => $files]);
    }

    private function statusKpis($actor): array
    {
        $base = Waste::query()->when(
            ! $actor->isPlatformStaff(),
            fn ($query) => $this->applyOrganizationVisibility($query, $actor),
        );

        // Un conteo por estado del flujo y el de "Pendientes de evaluación"
        // para las fichas de un clic del listado (pedido del usuario,
        // 2026-11-03). Un solo GROUP BY para todos los estados.
        $byStatus = (clone $base)->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'total' => (clone $base)->count(),
            'active' => (clone $base)->where('is_active', true)->count(),
            'inactive' => (clone $base)->where('is_active', false)->count(),
            'by_status' => collect(Waste::DECLARATION_FLOW_STATUSES)
                ->mapWithKeys(fn (string $status) => [$status => (int) ($byStatus[$status] ?? 0)])
                ->all(),
            'pending_evaluation' => $this->applyPendingEvaluation(clone $base)->count(),
        ];
    }

    /**
     * "Bandeja de pendientes": residuos sin evaluación aprobada que todavía
     * son trabajo pendiente -- un residuo ya APROBADO o SUSPENDIDO no lo es
     * (decisión del usuario, 2026-08-18). Compartido por el filtro
     * `pending_evaluation` de `index()` y su conteo en `statusKpis()`, para
     * que la ficha y el filtro no puedan divergir.
     */
    private function applyPendingEvaluation($query)
    {
        return $query->withoutViableTreatment()
            ->whereNotIn('status', [Waste::STATUS_APPROVED, Waste::STATUS_SUSPENDED]);
    }

    /**
     * Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders
     * reales, 2026-08-09): un actor de tenant ve sus PROPIOS residuos MÁS
     * los de sus Generadores clientes (relación activa en
     * `generator_subgestor_relationships`) -- vacío/sin efecto si el actor
     * no es Subgestor de nadie. Usado por `index()`/`statusKpis()`, NUNCA
     * por `show()` (que delega en `WastePolicy::view()` ->
     * `Waste::isForwardableBySubgestor()`, misma regla, evaluada por fila).
     *
     * Corrección del modelo de negocio, 2026-08-12: se agrega la misma unión
     * contra `generator_gestor_relationships` -- un Gestor con relación
     * activa también debe ver de inmediato los residuos de su Generador
     * cliente (sin que nadie le solicite evaluación primero), mismo criterio
     * ya aplicado a `WastePolicy::view()`/`Waste::isForwardableByGestor()`.
     */
    /**
     * Corrección del modelo de negocio confirmada por el usuario, 2026-08-12
     * (resuelta tras la pasada de `especialista-seguridad`): la visibilidad
     * cross-tenant (Subgestor/Gestor vinculado) arranca desde `DEC`
     * ("Declarado") en adelante -- NUNCA mientras el residuo sigue en `BR`
     * (Borrador, potencialmente a medio llenar/con datos de prueba). El
     * dueño (`organization_id` propio) NO tiene esta restricción -- sigue
     * viendo sus propios Borradores sin importar el estado, mismo criterio
     * que `Waste::isForwardableByGestor()`/`isForwardableBySubgestor()`
     * abajo (mismo filtro, para que `view()`/`index()` queden consistentes).
     */
    private function applyOrganizationVisibility($query, $actor)
    {
        return $query->where(function ($query) use ($actor) {
            $query->where('organization_id', $actor->tenant_organization_id)
                ->orWhere(function ($query) use ($actor) {
                    // Solo el Borrador se oculta. Un Suspendido SI se sigue
                    // viendo: retirarlo de circulacion no borra su historia.
                    $query->where('status', '!=', Waste::STATUS_DRAFT)
                        ->where(function ($query) use ($actor) {
                            $query->whereIn('organization_id', GeneratorSubgestorRelationship::query()
                                ->where('subgestor_organization_id', $actor->tenant_organization_id)
                                ->where('is_active', true)
                                ->pluck('generator_organization_id'))
                                ->orWhereIn('organization_id', GeneratorGestorRelationship::query()
                                    ->where('gestor_organization_id', $actor->tenant_organization_id)
                                    ->where('is_active', true)
                                    ->pluck('generator_organization_id'));
                        });
                });
        });
    }

    /**
     * `organization_id` se maneja aparte (ver store()/update()).
     * `waste_danger`/`status`/`last_classification_review_at` NUNCA se
     * exponen aquí -- ver docblock de la clase.
     */
    private function validationRules(bool $sometimes = false): array
    {
        $required = $sometimes ? 'sometimes' : 'required';

        return [
            // Spec 005 (FR-015/FR-022, research R4): `branch_id` ya no se
            // acepta. Fuera de las reglas, si llega se ignora y no se guarda;
            // la columna se conserva sin uso para residuos de Generador (su
            // eliminación queda como deuda). `PreapprovedWasteController` la
            // sigue validando a propósito (fuera de alcance).
            'waste_category_id' => ['sometimes', 'nullable', 'integer', 'exists:waste_categories,id'],
            // RN-047: al crear, vacío = el modelo asigna el consecutivo
            // (`Waste::booted()`); al editar, si viene, no puede quedar vacío.
            'code' => $sometimes ? ['sometimes', 'required', 'string', 'max:50'] : ['sometimes', 'nullable', 'string', 'max:50'],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            // Hallazgo M2(a), especialista-seguridad (2026-11-04): el tipo
            // PREAPPROVED solo nace en `PreapprovedWasteController::store()`
            // (con su evaluación técnica y su Policy propia); por esta vía un
            // residuo ordinario se haría pasar por preaprobado.
            'waste_type_id' => ['sometimes', 'integer', Rule::exists('waste_types', 'id')->whereNot('code', 'PREAPPROVED')],
            'is_template' => ['sometimes', 'boolean'],
            // Las "características especiales" (`requires_characterization`,
            // `requires_sds`, `requires_special_transport`,
            // `requires_special_ppe`) NO se aceptan aquí desde 2026-08-13
            // (confirmado por el usuario): no las diligencia el Generador al
            // declarar, las marca el GESTOR al evaluar el residuo para
            // asignarle tratamiento -- son exigencias de ESE tratamiento, no
            // propiedades intrínsecas del residuo. Viven ahora en
            // `waste_treatment_approvals` (ver WasteTreatmentApprovalController::
            // validationRules()). Las columnas homónimas de `wastes` se
            // conservan por los Residuos Preaprobados, que también crea el
            // Gestor (ver PreapprovedWasteController).
            'physical_state_id' => ['sometimes', 'nullable', 'integer', 'exists:physical_states,id'],
            'measurement_unit_id' => ['sometimes', 'integer', 'exists:measurement_units,id'],
            'average_weight' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'generation_frequency_id' => ['sometimes', 'nullable', 'integer', 'exists:generation_frequencies,id'],
            'operational_status_id' => ['sometimes', 'integer', 'exists:waste_operational_statuses,id'],
            'quantity' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'generation_date' => ['sometimes', 'nullable', 'date'],
            'internal_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'operational_notes' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /**
     * Resuelve el id de un valor de catálogo por su `code` -- usado para los
     * defaults de aplicación (OPERATIONAL/KG/ACTIVE) que el esquema no puede
     * expresar como default de FK. Falla explícito si el catálogo no está
     * sembrado (nunca inventa un id).
     *
     * @param  class-string<Model>  $modelClass
     */
    private function defaultCatalogId(string $modelClass, string $code): int
    {
        $id = $modelClass::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo {$modelClass} sin el valor por defecto '{$code}' sembrado.");
        }

        return $id;
    }

    /**
     * Mismo hallazgo de seguridad ya corregido en
     * `BranchTreatmentController` (IDOR): `WasteStream` admite registros
     * privados por tenant -- la regla `exists` de la validación NO verifica
     * accesibilidad, solo existencia.
     */
    private function assertWasteStreamsAccessibleBy(array $wasteStreamIds, $actor): void
    {
        $accessibleCount = WasteStream::query()
            ->whereKey($wasteStreamIds)
            ->get()
            ->filter(fn (WasteStream $wasteStream) => $wasteStream->isAccessibleBy($actor))
            ->count();

        if ($accessibleCount !== count($wasteStreamIds)) {
            throw ValidationException::withMessages([
                'waste_stream_ids' => ['Una o más corrientes indicadas no son accesibles.'],
            ]);
        }
    }

    /**
     * Mismo criterio que assertWasteStreamsAccessibleBy(), eje Códigos UN.
     */
    private function assertUnCodesAccessibleBy(array $unCodeIds, $actor): void
    {
        $accessibleCount = UnCode::query()
            ->whereKey($unCodeIds)
            ->get()
            ->filter(fn (UnCode $unCode) => $unCode->isAccessibleBy($actor))
            ->count();

        if ($accessibleCount !== count($unCodeIds)) {
            throw ValidationException::withMessages([
                'un_code_ids' => ['Uno o más códigos UN indicados no son accesibles.'],
            ]);
        }
    }
}
