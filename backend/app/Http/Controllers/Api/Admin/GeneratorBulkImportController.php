<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\GeneratorBulkImportResource;
use App\Models\GeneratorBulkImport;
use App\Models\Organization;
use App\Policies\GeneratorBulkImportPolicy;
use App\Services\GeneratorBulkImportStarter;
use App\Services\GeneratorBulkImportTemplate;
use App\Services\SecurityEventLogger;
use App\Services\Spreadsheets\SafeXlsxReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Carga Masiva de Generadores (Excel .xlsx desde 2026-11-02, antes CSV) por Subgestor/Gestor -- autoservicio
 * confirmado por el usuario, 2026-08-11. NO reutiliza
 * `OrganizationController::store()` (exclusivo de `isPlatformStaff()`) --
 * este endpoint es una excepción de autorización nueva y deliberadamente
 * ACOTADA: crea organizaciones ÚNICAMENTE con business_role GENERATOR
 * forzado (ver `GeneratorBulkImportService::createOrganization()`), nunca
 * expone ninguna otra operación de organizaciones (editar/eliminar/asignar
 * otro business_role), y solo para actores cuya organización tenga
 * capacidad `can_transport_waste` (Subgestor) o `can_treat_waste` (Gestor).
 *
 * Reutiliza los permisos que YA gobiernan "esta organización puede
 * vincularse con Generadores" (`generator_subgestor_relationships.create`
 * / `generator_gestor_relationships.create`) -- no se creó un permiso
 * dedicado a "carga masiva" en sí, la carga es solo una versión por lotes
 * de la misma acción que esos permisos ya autorizan una fila a la vez.
 *
 * Anti-role-smuggling (mismo criterio que `BranchController::store()`): un
 * tenant admin SIEMPRE ejecuta la carga en nombre de SU PROPIA
 * organización; solo platform staff puede indicar
 * `on_behalf_of_organization_id` explícito.
 */
class GeneratorBulkImportController extends Controller
{
    public function __construct(private readonly GeneratorBulkImportStarter $starter) {}

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();

        if ($actor->isPlatformStaff()) {
            $request->validate(['on_behalf_of_organization_id' => ['required', 'integer', 'exists:organizations,id']]);
            $actingOrganizationId = $request->integer('on_behalf_of_organization_id');
        } else {
            $actingOrganizationId = $actor->tenant_organization_id;
        }

        $actingOrganization = Organization::query()->find($actingOrganizationId);
        abort_unless($actingOrganization !== null, 422, 'Organización actora inválida.');

        // Hallazgo del /code-review de la spec 001 (2026-11-21), FR-027: el
        // job exige la organización actora activa antes de cada bloque
        // (`ProcessGeneratorBulkImportJob::isStillAuthorized()`); sin esto la
        // subida respondía 202 y la carga fallaba después con "La autorización
        // … cambió". Ningún middleware bloquea hoy a los usuarios de una
        // organización inactiva (`EnsureUserIsActive` solo mira al usuario),
        // así que el actor no staff también se rechaza aquí, con su propio
        // campo porque no eligió la organización.
        if (! $actingOrganization->is_active) {
            throw ValidationException::withMessages($actor->isPlatformStaff()
                ? ['on_behalf_of_organization_id' => ['La organización seleccionada está inactiva.']]
                : ['organization' => ['Tu organización está inactiva.']]);
        }

        $canActAsSubgestor = $actingOrganization->hasCapability('can_transport_waste')
            && $actor->hasPermission('generator_subgestor_relationships.create');
        $canActAsGestor = $actingOrganization->hasCapability('can_treat_waste')
            && $actor->hasPermission('generator_gestor_relationships.create');

        abort_unless($canActAsSubgestor || $canActAsGestor, 403, 'No tiene permiso para registrar Generadores clientes por esta vía.');

        // Solo la plantilla Excel (decisión del usuario, 2026-11-02): el CSV
        // no admite las listas desplegables de ubicación. El contenido real lo
        // valida el lector XLSX del servicio (no confía en la extensión).
        $rules = ['file' => ['required', 'file', 'extensions:xlsx', 'max:5120']];

        // Solo se exige elegir explícitamente cuando la organización actora
        // tiene AMBAS capacidades (caso raro) -- en el caso común (una sola
        // capacidad) se infiere aquí abajo (`$effectiveLinkAs`); el servicio
        // ya no infiere nada (revisión de seguridad H6).
        $rules['link_as'] = $canActAsSubgestor && $canActAsGestor
            ? ['required', 'in:gestor,subgestor']
            : ['sometimes', 'nullable', 'in:gestor,subgestor'];

        // Mismo mensaje que la carga de Residuos (spec 003, FR-008): pide usar
        // la plantilla, no el genérico de Laravel.
        $data = $request->validate($rules, [
            'file.extensions' => 'El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.',
        ]);

        $linkAs = $data['link_as'] ?? null;
        abort_unless(
            $linkAs === null || ($linkAs === 'gestor' && $canActAsGestor) || ($linkAs === 'subgestor' && $canActAsSubgestor),
            422,
            'link_as no es válido para esta organización.'
        );

        // Spec 001 (FR-001, research R2): lo que hoy rechaza el archivo
        // completo se valida en la petición, sin leer celdas, con el mismo
        // mensaje; si falla no queda ninguna carga en cola.
        $file = $request->file('file');
        SafeXlsxReader::assertReadable($file->getRealPath(), GeneratorBulkImportTemplate::CAPTURE_SHEET);

        // El vínculo efectivo se fija al subir: el job revalida ESE vínculo
        // antes de cada bloque (FR-027) y no lo vuelve a inferir.
        $effectiveLinkAs = $linkAs ?? ($canActAsGestor ? 'gestor' : 'subgestor');

        $import = $this->starter->start($file, $actingOrganization, $actor, $effectiveLinkAs, SecurityEventLogger::contextFromRequest($request));
        $import->setRelation('actingOrganization', $actingOrganization);

        return (new GeneratorBulkImportResource($import))->response()->setStatusCode(202);
    }

    /**
     * Spec 001 (FR-009, aclaración 6, research R7): cargas de los últimos 30
     * días, de la más reciente a la más antigua, con el mismo alcance que
     * `GeneratorBulkImportPolicy::view()`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $actor = $request->user();
        $data = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'on_behalf_of_organization_id' => ['sometimes', 'integer'],
        ]);

        $imports = GeneratorBulkImport::query()
            ->recent()
            ->when(
                $actor->isPlatformStaff(),
                fn ($query) => $query->when(isset($data['on_behalf_of_organization_id']), fn ($query) => $query->where('acting_organization_id', $data['on_behalf_of_organization_id'])),
                fn ($query) => $query->where(function ($query) use ($actor) {
                    $query->where('created_by', $actor->id);

                    if ($actor->tenant_organization_id !== null && $actor->hasPermission(GeneratorBulkImportPolicy::MANAGE_USERS_PERMISSION)) {
                        $query->orWhere('acting_organization_id', $actor->tenant_organization_id);
                    }
                }),
            )
            ->with(['actingOrganization:id,legal_name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($data['per_page'] ?? 20);

        return GeneratorBulkImportResource::collection($imports);
    }

    /**
     * Spec 001 (FR-006, FR-008, research R7): estado, avance y, si terminó,
     * el resultado. Una carga que el actor no puede ver responde igual que una
     * inexistente (mismo 404 que la corrección de correo).
     */
    public function show(Request $request, string $bulkImportUuid): GeneratorBulkImportResource
    {
        $import = GeneratorBulkImport::findVisibleOrFail($request->user(), $bulkImportUuid);
        $import->load(['actingOrganization:id,legal_name', 'errorItems']);

        if ($import->isFinal()) {
            $import->load(['resultItems.invitedUser.status']);
        }

        return new GeneratorBulkImportResource($import);
    }

    /**
     * Plantilla .xlsx con listas desplegables de ubicación (decisión del
     * usuario, 2026-11-02) -- ver `GeneratorBulkImportTemplate`. Misma
     * autorización que `store()`: solo trae catálogos públicos, pero solo
     * tiene sentido para quien puede ejecutar la carga. Platform staff la
     * descarga sin elegir organización (la plantilla no depende de ella).
     */
    public function template(Request $request)
    {
        $actor = $request->user();

        if (! $actor->isPlatformStaff()) {
            $organization = Organization::query()->find($actor->tenant_organization_id);
            $canImport = $organization !== null && (
                ($organization->hasCapability('can_transport_waste') && $actor->hasPermission('generator_subgestor_relationships.create'))
                || ($organization->hasCapability('can_treat_waste') && $actor->hasPermission('generator_gestor_relationships.create'))
            );

            abort_unless($canImport, 403, 'No tiene permiso para registrar Generadores clientes por esta vía.');
        }

        $spreadsheet = GeneratorBulkImportTemplate::build();

        return response()->streamDownload(
            fn () => (new Xlsx($spreadsheet))->save('php://output'),
            'plantilla-carga-masiva-generadores.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }
}
