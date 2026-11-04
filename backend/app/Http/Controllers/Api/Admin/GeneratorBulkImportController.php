<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\GeneratorBulkImportService;
use App\Services\GeneratorBulkImportTemplate;
use Illuminate\Http\Request;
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
    use LogsSecurityEvents;

    public function store(Request $request)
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
        // capacidad) se infiere automáticamente, ver
        // `GeneratorBulkImportService::linkToActingOrganization()`.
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

        $file = $request->file('file');

        // Trazabilidad POR REGISTRO (pedido del usuario, 2026-08-14): el evento
        // agregado de abajo solo dice cuántos se crearon. Cada organización,
        // sede y usuario creados aquí quedaban sin historia propia -- sus
        // pestañas "Actividad" salían vacías, sin quién ni cuándo. Se emiten
        // los MISMOS eventos que la creación individual
        // (`ORGANIZATION_CREATED`/`BRANCH_CREATED`/`USER_CREATED_BY_ADMIN`) y
        // con la MISMA clave de metadata por la que filtra cada `activity()`,
        // o no aparecerían aunque el evento existiera.
        //
        // Desde 2026-11-03 (hallazgo #4, especialista-seguridad) se emiten
        // dentro de la transacción de cada Generador, no al terminar el lote.
        $result = (new GeneratorBulkImportService)->import($file, $actingOrganization, $actor, $linkAs, function (array $generator) use ($request, $actor) {
            if (! $generator['was_existing']) {
                $this->logSecurityEvent(
                    $request, 'ORGANIZATION_CREATED', 'SUCCESS',
                    "Organización '{$generator['legal_name']}' creada por carga masiva de Generadores.", $actor,
                    ['organization_id' => $generator['organization_id'], 'source' => 'BULK_IMPORT'],
                );
            }

            foreach ($generator['branch_ids'] as $branchId) {
                $this->logSecurityEvent(
                    $request, 'BRANCH_CREATED', 'SUCCESS',
                    "Sucursal creada por carga masiva de Generadores para '{$generator['legal_name']}'.", $actor,
                    ['branch_id' => $branchId, 'organization_id' => $generator['organization_id'], 'source' => 'BULK_IMPORT'],
                );
            }

            if ($generator['user_id'] !== null) {
                $this->logSecurityEvent(
                    $request, 'USER_CREATED_BY_ADMIN', 'SUCCESS',
                    "Usuario administrador '{$generator['username']}' creado por carga masiva de Generadores.", $actor,
                    ['user_id' => $generator['user_id'], 'organization_id' => $generator['organization_id'], 'source' => 'BULK_IMPORT'],
                );
            }

            // Hallazgo #5 (2026-11-03): el vínculo da acceso a los residuos
            // del Generador, así que deja el MISMO evento que el alta
            // individual (`GeneratorGestorRelationshipController::store()` y
            // su gemelo Subgestor). Si ya estaba activo, no se registra nada.
            $relationship = $generator['relationship'];
            if ($relationship['created']) {
                $role = $relationship['link_as'] === 'gestor' ? 'Gestor' : 'Subgestor';
                $prefix = $relationship['link_as'] === 'gestor' ? 'gestor' : 'subgestor';
                $this->logSecurityEvent(
                    $request, 'GENERATOR_'.strtoupper($prefix).'_RELATIONSHIP_CREATED', 'SUCCESS',
                    "Generador (organización #{$relationship['generator_organization_id']}) registrado como cliente del {$role} #{$relationship['acting_organization_id']} por carga masiva.", $actor,
                    [
                        "generator_{$prefix}_relationship_id" => $relationship['id'],
                        'generator_organization_id' => $relationship['generator_organization_id'],
                        "{$prefix}_organization_id" => $relationship['acting_organization_id'],
                        'source' => 'BULK_IMPORT',
                    ],
                );
            }
        });

        $this->logSecurityEvent(
            $request, 'GENERATOR_BULK_IMPORT_EXECUTED', 'SUCCESS',
            "Carga masiva de Generadores ejecutada en nombre de la organización #{$actingOrganization->id}: {$result['created']} creados, {$result['linked_existing']} vinculados a organizaciones existentes, ".count($result['errors']).' errores.',
            $actor,
            [
                'on_behalf_of_organization_id' => $actingOrganization->id,
                'created' => $result['created'],
                'linked_existing' => $result['linked_existing'],
                'errors_count' => count($result['errors']),
                // Para ligar cada vínculo/creación a su archivo de origen
                // (hallazgo #5, 2026-11-03).
                'file_sha256' => hash_file('sha256', $file->getRealPath()),
                'file_name' => mb_substr($file->getClientOriginalName(), 0, 255), // Hallazgo B2 (especialista-seguridad, 2026-11-03): nombre enviado por el cliente, sin límite de largo.
            ],
        );

        return response()->json($result);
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
