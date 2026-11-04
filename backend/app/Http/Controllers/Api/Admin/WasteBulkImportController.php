<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use App\Services\WasteBulkImportService;
use App\Services\WasteBulkImportTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Carga Masiva de Residuos (Excel .xlsx desde la spec
 * 003-carga-masiva-residuos-excel, 2026-11-03; antes CSV) -- pedido explícito
 * del usuario, 2026-08-11, mismo patrón que `GeneratorBulkImportController`.
 * Reutiliza el permiso que YA gobierna la declaración manual de un residuo
 * (`wastes.create`, ver `WastePolicy::create()`) -- no se creó un permiso
 * dedicado a "carga masiva" en sí.
 *
 * Tres escenarios de `$actingOrganizationId` (`resolveActingOrganization()`,
 * compartido por la carga y la plantilla, research R3):
 * 1) Autoservicio (default): un Generador/Subgestor/Gestor declara SUS
 *    propios residuos -- ya funcionaba así en `WasteController::store()`
 *    sin restricción de business_role, sin cambios de autorización aquí.
 * 2) `on_behalf_of_organization_id` explícito por un actor NO platform
 *    staff: SOLO válido si `$actor->hasActiveGeneratorRelationshipWith()`
 *    -- pieza nueva de este lote (antes, ninguna organización podía crear
 *    residuos a nombre de otra sin ser platform staff).
 * 3) `on_behalf_of_organization_id` por platform staff: sin restricción,
 *    mismo criterio que `GeneratorBulkImportController`.
 */
class WasteBulkImportController extends Controller
{
    use LogsSecurityEvents;

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        Gate::authorize('create', Waste::class);

        $actingOrganization = $this->resolveActingOrganization($request, $actor, 'carga masiva de Residuos');

        // Solo la plantilla Excel (decisión 1 del usuario, 2026-11-03; spec
        // 003, FR-008): el CSV anterior deja de aceptarse. El contenido real
        // lo valida `SafeXlsxReader` (no confía en la extensión).
        // FR-008: el mensaje pide usar la plantilla, no el genérico de Laravel.
        $request->validate(
            ['file' => ['required', 'file', 'mimes:xlsx', 'max:5120']],
            ['file.mimes' => 'El archivo no es un Excel (.xlsx) válido. Descarga la plantilla y vuelve a intentarlo.'],
        );

        $file = $request->file('file');

        // Trazabilidad POR REGISTRO (pedido del usuario, 2026-08-14): el evento
        // agregado de abajo dice cuántos se crearon, pero deja cada residuo sin
        // historia propia -- su pestaña "Actividad" salía vacía y no había forma
        // de saber quién lo creó ni cuándo. Se emite el MISMO evento
        // `WASTE_CREATED` que `WasteController::store()`, con `waste_id` en la
        // metadata, que es por donde filtra `WasteController::activity()`.
        //
        // Desde la spec 003 (hallazgo #4 de la carga de Generadores,
        // 2026-11-03, research R7) se emite dentro de la transacción de cada
        // fila, no al terminar el lote.
        $result = (new WasteBulkImportService)->import($file, $actingOrganization, $actor, function (array $waste) use ($request, $actor, $actingOrganization) {
            $this->logSecurityEvent(
                $request, 'WASTE_CREATED', 'SUCCESS',
                "Residuo '{$waste['name']}' creado por carga masiva.", $actor,
                ['waste_id' => $waste['id'], 'organization_id' => $actingOrganization->id, 'source' => 'BULK_IMPORT'],
            );
        });

        $this->logSecurityEvent(
            $request, 'WASTE_BULK_IMPORT_EXECUTED', 'SUCCESS',
            "Carga masiva de Residuos ejecutada en nombre de la organización #{$actingOrganization->id}: {$result['created']} creados, ".count($result['errors']).' errores.',
            $actor,
            [
                'on_behalf_of_organization_id' => $actingOrganization->id,
                'created' => $result['created'],
                'errors_count' => count($result['errors']),
                // Para ligar cada residuo creado a su archivo de origen
                // (hallazgo #5 de la carga de Generadores, 2026-11-03).
                'file_sha256' => hash_file('sha256', $file->getRealPath()),
                'file_name' => mb_substr($file->getClientOriginalName(), 0, 255), // Hallazgo B2 (especialista-seguridad, 2026-11-03): nombre enviado por el cliente, sin límite de largo.
            ],
        );

        return response()->json($result);
    }

    /**
     * Plantilla .xlsx de la organización resuelta (spec
     * 003-carga-masiva-residuos-excel, FR-001; decisión 4 del usuario,
     * 2026-11-03): trae las sedes activas de esa organización, así que exige
     * EXACTAMENTE la misma autorización que `store()` -- si no, la plantilla
     * filtraría las sedes de una organización a la que no se puede cargar.
     */
    public function template(Request $request): StreamedResponse
    {
        $actor = $request->user();
        Gate::authorize('create', Waste::class);

        $actingOrganization = $this->resolveActingOrganization($request, $actor, 'descarga de la plantilla de carga masiva de Residuos');

        $spreadsheet = WasteBulkImportTemplate::build($actingOrganization);

        return response()->streamDownload(
            fn () => (new Xlsx($spreadsheet))->save('php://output'),
            'plantilla-carga-masiva-residuos.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * Organización a nombre de la cual se carga (o se arma la plantilla), ver
     * los tres escenarios del docblock de la clase.
     */
    private function resolveActingOrganization(Request $request, User $actor, string $attempt): Organization
    {
        if ($actor->isPlatformStaff()) {
            $request->validate(['on_behalf_of_organization_id' => ['required', 'integer', 'exists:organizations,id']]);
            $actingOrganizationId = $request->integer('on_behalf_of_organization_id');
        } elseif ($request->filled('on_behalf_of_organization_id')) {
            $onBehalfOfOrganizationId = $request->integer('on_behalf_of_organization_id');

            // Hallazgo Medio (especialista-seguridad, 2026-08-12): este es el
            // primer endpoint de ESCRITURA cross-tenant del proyecto -- a
            // diferencia de los rechazos de lectura ya auditados, un intento
            // de declarar residuos a nombre de una organización SIN relación
            // activa queda registrado como `SecurityLog` FAILURE (antes solo
            // se logueaba el resultado exitoso final). La plantilla registra
            // el mismo evento (contracts/api.md, spec 003).
            if (! $actor->hasActiveGeneratorRelationshipWith($onBehalfOfOrganizationId)) {
                $this->logSecurityEvent(
                    $request, 'WASTE_BULK_IMPORT_EXECUTED', 'FAILURE',
                    "Intento de {$attempt} a nombre de la organización #{$onBehalfOfOrganizationId} SIN relación comercial activa.",
                    $actor,
                    ['on_behalf_of_organization_id' => $onBehalfOfOrganizationId],
                );

                abort(403, 'No tiene una relación comercial activa con esa organización.');
            }

            $actingOrganizationId = $onBehalfOfOrganizationId;
        } else {
            $actingOrganizationId = $actor->tenant_organization_id;
        }

        $actingOrganization = Organization::query()->find($actingOrganizationId);
        abort_unless($actingOrganization !== null, 422, 'Organización actora inválida.');

        return $actingOrganization;
    }
}
