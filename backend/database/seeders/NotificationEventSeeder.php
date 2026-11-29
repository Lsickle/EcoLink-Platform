<?php

namespace Database\Seeders;

use App\Models\NotificationEvent;
use App\Models\NotificationTemplate;
use App\Models\NotificationTemplateVersion;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Spec 022 (T004, data-model §1 y §3, FR-005): catálogo de tipos de aviso
 * de la bandeja, verificado contra `app/Notifications/` en T002.
 *
 * Textos en español con `{variables}` limitadas a códigos o números del
 * elemento, nombres de organizaciones, nombres de residuos y de tratamientos
 * (Clarification 16) y etiquetas cerradas (FR-002): nunca nombres de
 * personas, notas, motivos, sedes ni placas. Excepción explícita de la spec
 * 027 (US8): el aviso de ocupación nombra la sede propia del destinatario.
 *
 * Spec 023 (T002, T004; research R1, R2, R5; FR-006, FR-009): además
 * siembra las VARIABLES expuestas de cada aviso (nombre, descripción y
 * ejemplo; los parámetros reales de su `toInbox()`) y su `recipient_mode`
 * (ORGANIZATION_PERMISSION si el punto de envío pasa por
 * `InboxNotifier::deliverToOrganization()`; FIXED si va a un usuario
 * concreto, por dirección o por rol de planta). Lo administrado por el staff
 * NO se pisa: en un aviso existente no escribe `is_active` ni `criticality`
 * y nunca toca su plantilla; solo al crear un aviso fija activo, la
 * criticidad inicial (Clarification 6) y su plantilla v1 con el texto por
 * defecto. Idempotente; se corre al desplegar.
 */
class NotificationEventSeeder extends Seeder
{
    /**
     * code => [name, category, permission_code, entity_type, default_title, default_body]
     *
     * @var array<string, array{0: string, 1: string, 2: string|null, 3: string, 4: string, 5: string}>
     */
    public const EVENTS = [
        'service_request.submitted' => ['Solicitud de Cargue enviada', 'service_requests', 'service_requests.evaluate', 'SERVICE_REQUEST',
            'Nueva Solicitud de Cargue por evaluar', '{generator} le envió la Solicitud de Cargue {request_code}.'],
        'service_request.intermediary_approved' => ['Solicitud de Cargue aprobada por el Subgestor', 'service_requests', 'service_requests.evaluate', 'SERVICE_REQUEST',
            'Solicitud de Cargue pendiente de su aprobación final', '{subgestor} aprobó la Solicitud de Cargue {request_code}. Ahora le corresponde a usted.'],
        'service_request.approved' => ['Solicitud de Cargue aprobada', 'service_requests', 'service_requests.read', 'SERVICE_REQUEST',
            'Solicitud de Cargue aprobada', '{counterparty} aprobó la Solicitud de Cargue {request_code}.'],
        'service_request.rejected' => ['Solicitud de Cargue rechazada', 'service_requests', 'service_requests.read', 'SERVICE_REQUEST',
            'Solicitud de Cargue rechazada', '{counterparty} rechazó la Solicitud de Cargue {request_code}. Se puede corregir y volver a enviar.'],
        'collection.removed_by_generator' => ['Solicitud cancelada por el Generador', 'logistics', 'transport_schedules.update', 'TRANSPORT_ROUTE',
            'Solicitud cancelada por el Generador', '{generator} canceló la Solicitud de Cargue {request_code}, que estaba en el recorrido {route_code}.'],
        'collection.scheduled' => ['Recolección programada', 'logistics', 'service_requests.read', 'SERVICE_REQUEST',
            'Recolección programada', 'Ya está programada la recolección de su Solicitud de Cargue {request_code} con {carrier}.'],
        'collection.rescheduled' => ['Recolección reprogramada', 'logistics', 'service_requests.read', 'SERVICE_REQUEST',
            'Recolección reprogramada', 'Cambió la recolección de su Solicitud de Cargue {request_code}.'],
        'collection.removed' => ['Recolección retirada', 'logistics', 'service_requests.read', 'SERVICE_REQUEST',
            'Recolección retirada', 'La recolección de su Solicitud de Cargue {request_code} se retiró del recorrido; sus residuos vuelven a quedar pendientes de programar.'],
        'collection.cancelled' => ['Recolección cancelada', 'logistics', 'service_requests.read', 'SERVICE_REQUEST',
            'Recolección cancelada', 'Se canceló el recorrido que iba a recoger los residuos de su Solicitud de Cargue {request_code}.'],
        'collection.not_collected' => ['Residuos no recogidos', 'logistics', 'service_requests.read', 'SERVICE_REQUEST',
            'Residuos no recogidos', 'Los residuos de su Solicitud de Cargue {request_code} no se recogieron; vuelven a quedar pendientes de programar.'],
        'collection.reassigned' => ['Cambio en la recolección', 'logistics', 'service_requests.read', 'SERVICE_REQUEST',
            'Cambio en la recolección', 'Cambió el transporte de la recolección de: {request_codes}.'],
        'crew.assigned' => ['Asignación a un recorrido', 'logistics', null, 'TRANSPORT_ROUTE',
            'Nueva asignación a un recorrido', 'Lo asignaron como {capacity} del recorrido {route_code}.'],
        'crew.unassigned' => ['Retiro de un recorrido', 'logistics', null, 'TRANSPORT_ROUTE',
            'Ya no está asignado a un recorrido', 'Ya no es {capacity} del recorrido {route_code}.'],
        'crew.changed' => ['Cambio en el recorrido asignado', 'logistics', null, 'TRANSPORT_ROUTE',
            'Cambio en su recorrido', 'Cambió el recorrido {route_code}, en el que usted sigue como {capacity}.'],
        'unload_request.resources_changed' => ['Cambio de vehículo o tripulación de una solicitud de descargue', 'reception', null, 'UNLOAD_REQUEST',
            'Cambio de vehículo o tripulación', 'Cambió el vehículo o la tripulación con que llegará la solicitud de descargue {request_number}.'],
        'unload_request.lines_added' => ['Recolecciones agregadas a una solicitud de descargue', 'reception', null, 'UNLOAD_REQUEST',
            'Recolecciones agregadas', 'La solicitud de descargue {request_number} recibió recolecciones traspasadas desde otro recorrido.'],
        'unload_request.lines_removed' => ['Recolecciones retiradas de una solicitud de descargue', 'reception', null, 'UNLOAD_REQUEST',
            'Recolecciones retiradas', 'Algunas recolecciones de la solicitud de descargue {request_number} pasaron a otro recorrido y ya no llegan con ella.'],
        'unload_request.cancelled' => ['Solicitud de descargue cancelada', 'reception', null, 'UNLOAD_REQUEST',
            'Solicitud de descargue cancelada', 'La solicitud de descargue {request_number} se canceló: sus recolecciones pasaron a otro recorrido.'],
        'collection.additional_waste' => ['Residuo adicional en una parada', 'reception', null, 'UNLOAD_REQUEST',
            'Residuo adicional en una solicitud de descargue', 'El transportador agregó en el punto de recolección el residuo {waste} de {generator} a la solicitud de descargue {request_number}.'],
        'waste_evaluation.requested' => ['Evaluación de residuo solicitada', 'wastes', 'treatment_approvals.evaluate', 'WASTE_EVALUATION_REQUEST',
            'Nueva solicitud de evaluación', '{requester} le pidió evaluar el residuo {waste}.'],
        'waste_evaluation.assigned' => ['Tratamiento asignado a un residuo reenviado', 'wastes', 'treatment_approvals.create', 'WASTE_EVALUATION_REQUEST',
            'Tratamiento asignado', '{gestor} asignó el tratamiento {treatment} al residuo {waste}, que usted le reenvió.'],
        'waste_evaluation.declined' => ['Evaluación de residuo declinada', 'wastes', 'wastes.update', 'WASTE_EVALUATION_REQUEST',
            'Solicitud de evaluación declinada', '{recipient} declinó la evaluación del residuo {waste}.'],
        'waste.intermediary_technical_pending' => ['Aprobación técnica del Subgestor pendiente', 'wastes', 'treatment_approvals.evaluate', 'WASTE_TREATMENT_APPROVAL',
            'Aprobación técnica pendiente', '{gestor} aprobó técnicamente el tratamiento {treatment} del residuo {waste}. Falta su aprobación técnica.'],
        'waste.rejected' => ['Residuo devuelto para corrección', 'wastes', 'wastes.update', 'WASTE',
            'Le pidieron corregir un residuo', '{requester} pidió corregir el residuo {waste}, que volvió a Borrador.'],
        'relationship.created' => ['Nuevo vínculo comercial', 'relationships', 'generator_gestor_relationships.read', 'ORGANIZATION',
            'Nuevo vínculo comercial', '{organization} se registró como su {role}.'],
        'conciliation.awaiting_response' => ['Conciliación de peso por responder', 'conciliation', 'conciliations.manage', 'CONCILIATION',
            'Conciliación de peso por responder', 'La conciliación de peso {reference_number} espera la respuesta de su organización.'],
        'conciliation.agreed' => ['Conciliación de peso acordada', 'conciliation', null, 'CONCILIATION',
            'Conciliación de peso acordada', 'Se aceptó la propuesta y la conciliación de peso {reference_number} quedó acordada.'],
        'reception.scheduled' => ['Cita de recepción en planta programada', 'reception', null, 'UNLOAD_REQUEST',
            'Cita de recepción programada', 'Se programó la cita de recepción en planta de la solicitud de descargue {request_number}.'],
        'reception.changed' => ['Cita de recepción en planta cambiada', 'reception', null, 'UNLOAD_REQUEST',
            'Cambio en la cita de recepción', 'Cambió la cita de recepción en planta de la solicitud de descargue {request_number}.'],
        'reception.cancelled' => ['Cita de recepción en planta cancelada', 'reception', null, 'UNLOAD_REQUEST',
            'Cita de recepción cancelada', 'Se canceló la cita de recepción en planta de la solicitud de descargue {request_number}.'],
        'manifest_load.signed' => ['Manifiesto de cargue firmado', 'logistics', null, 'MANIFEST_LOAD',
            'Manifiesto de cargue firmado', 'El manifiesto de cargue {manifest_number} de {carrier} quedó firmado.'],
        'weight_distribution.pending' => ['Descargue por distribuir', 'weight_distribution', 'weight_distributions.manage', 'WEIGHT_DISTRIBUTION',
            'Descargue por distribuir', 'Un descargue del recorrido {route_code} espera que distribuya el peso entre los generadores.'],
        'certificate.pending_enablement' => ['Certificado por habilitar', 'certificates', 'certificates.manage', 'CERTIFICATE',
            'Certificado por habilitar', 'El certificado {certificate_code} de {gestor} espera que lo habilite para el Generador.'],
        'certificate.available' => ['Certificado disponible', 'certificates', 'certificates.read', 'CERTIFICATE',
            'Certificado disponible', 'Ya puede consultar el certificado {certificate_code} de {gestor}.'],
        'certificate.correction_requested' => ['Corrección de certificado pedida', 'certificates', 'certificates.manage', 'CERTIFICATE',
            'Corrección de certificado pedida', 'Le pidieron corregir el certificado {certificate_code}.'],
        'certificate.correction_answered' => ['Corrección de certificado respondida', 'certificates', 'certificates.manage', 'CERTIFICATE',
            'Corrección de certificado respondida', '{gestor} respondió la corrección del certificado {certificate_code}.'],
        // Spec 027 (research R6, FR-021, US8): un espacio de almacenamiento
        // pasó a amarillo o a rojo. Solo bandeja; sin datos de generadores.
        'storage.space_level_reached' => ['Espacio de almacenamiento en alerta', 'storage', 'storage_inventory.operate', 'STORAGE_SPACE',
            'Espacio de almacenamiento en {level}', 'El espacio {space_name} ({area_name}, {floor_name}, sede {branch_name}) llegó al {percent} % de su capacidad.'],
    ];

    /**
     * Spec 023 (T002): catálogo de variables, name => [descripción, ejemplo].
     * Solo códigos o números del elemento, nombres de organizaciones, de
     * residuos y de tratamientos y etiquetas cerradas (FR-006, RN-NOT-047):
     * ninguna es un nombre de persona, nota, motivo, sede ni placa.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const VARIABLES = [
        'request_code' => ['Código de la Solicitud de Cargue', 'SR-23-ITIEVR9E'],
        'request_codes' => ['Códigos de las Solicitudes de Cargue afectadas, separados por comas', 'SR-23-ITIEVR9E, SR-23-K4P2QX7M'],
        'request_number' => ['Número de la solicitud de descargue', 'SOL-12-K4P2QX7M'],
        'route_code' => ['Código del recorrido', 'RUTA-12-H7D3LQ2A'],
        'reference_number' => ['Número de la conciliación de peso', 'CNC-2026-000005'],
        'manifest_number' => ['Número del manifiesto de cargue', 'MAN-2026-000003'],
        'certificate_code' => ['Código del certificado', 'CER-2026-000001'],
        'waste' => ['Residuo: su nombre y, si lo tiene, su código', 'Aceite usado (RES-0001)'],
        'treatment' => ['Nombre del tratamiento', 'Incineración'],
        'generator' => ['Razón social del Generador', 'Industrias Andinas S.A.S.'],
        'subgestor' => ['Razón social del Subgestor', 'Recolecciones del Norte S.A.S.'],
        'counterparty' => ['Razón social de la organización que decidió la solicitud', 'Gestión Ambiental S.A.S.'],
        'carrier' => ['Razón social de la transportadora', 'Transportes Verdes S.A.S.'],
        'requester' => ['Razón social de la organización que hizo la solicitud (o "EcoLink" si fue la plataforma)', 'Industrias Andinas S.A.S.'],
        'gestor' => ['Razón social del Gestor', 'Gestión Ambiental S.A.S.'],
        'recipient' => ['Razón social de la organización que declinó la evaluación', 'Gestión Ambiental S.A.S.'],
        'organization' => ['Razón social de la organización que se vinculó', 'Gestión Ambiental S.A.S.'],
        'capacity' => ['Papel en el recorrido: "conductor" o "auxiliar"', 'conductor'],
        'role' => ['Papel de la organización vinculada: "Gestor" o "Subgestor"', 'Gestor'],
        // Spec 027 (US8, FR-021): el aviso de ocupación. `branch_name` es una
        // excepción explícita de la US8 a la regla "sin sedes": el aviso solo
        // lo recibe la organización dueña de la sede.
        'space_name' => ['Nombre del espacio de almacenamiento', 'A1'],
        'area_name' => ['Nombre del área de almacenamiento', 'Bodega A'],
        'floor_name' => ['Nombre del piso de almacenamiento', 'Piso 1'],
        'branch_name' => ['Nombre de la sede (propia) del espacio', 'Planta Mosquera'],
        'level' => ['Nivel de ocupación alcanzado: "amarillo" o "rojo"', 'amarillo'],
        'percent' => ['Porcentaje de ocupación del espacio', '75.00'],
    ];

    /**
     * Spec 023 (T002): parámetros reales de cada `toInbox()` y modo de
     * destinatarios. code => [variables, recipient_mode].
     *
     * @var array<string, array{0: list<string>, 1: string}>
     */
    public const ADMINISTRATION = [
        'service_request.submitted' => [['generator', 'request_code'], self::ORG],
        'service_request.intermediary_approved' => [['subgestor', 'request_code'], self::ORG],
        'service_request.approved' => [['counterparty', 'request_code'], self::ORG],
        'service_request.rejected' => [['counterparty', 'request_code'], self::ORG],
        'collection.removed_by_generator' => [['generator', 'request_code', 'route_code'], self::ORG],
        'collection.scheduled' => [['request_code', 'request_codes', 'carrier'], self::ORG],
        'collection.rescheduled' => [['request_code', 'request_codes', 'carrier'], self::ORG],
        'collection.removed' => [['request_code', 'request_codes', 'carrier'], self::ORG],
        'collection.cancelled' => [['request_code', 'request_codes', 'carrier'], self::ORG],
        'collection.not_collected' => [['request_code', 'request_codes', 'carrier'], self::ORG],
        'collection.reassigned' => [['request_code', 'request_codes', 'carrier'], self::ORG],
        // Al usuario del conductor o auxiliar (CollectionRouteReassignmentNotifier::notifyPersonnel).
        'crew.assigned' => [['capacity', 'route_code'], self::FIXED],
        'crew.unassigned' => [['capacity', 'route_code'], self::FIXED],
        'crew.changed' => [['capacity', 'route_code'], self::FIXED],
        // A los usuarios de la planta receptora por rol (CollectionRouteReassignmentNotifier).
        'unload_request.resources_changed' => [['request_number'], self::FIXED],
        'unload_request.lines_added' => [['request_number'], self::FIXED],
        'unload_request.lines_removed' => [['request_number'], self::FIXED],
        'unload_request.cancelled' => [['request_number'], self::FIXED],
        'collection.additional_waste' => [['waste', 'generator', 'request_number'], self::FIXED],
        'waste_evaluation.requested' => [['requester', 'waste'], self::ORG],
        'waste_evaluation.assigned' => [['gestor', 'waste', 'treatment'], self::ORG],
        'waste_evaluation.declined' => [['recipient', 'waste'], self::ORG],
        'waste.intermediary_technical_pending' => [['gestor', 'waste', 'treatment'], self::ORG],
        'waste.rejected' => [['requester', 'waste'], self::ORG],
        // Decisión del usuario 2026-11-26: los controladores de vínculos
        // entregan la bandeja con `deliverToOrganization()` (admite roles).
        'relationship.created' => [['organization', 'role'], self::ORG],
        'conciliation.awaiting_response' => [['reference_number'], self::ORG],
        // Al usuario que propuso; solo si ya no está, a su organización.
        'conciliation.agreed' => [['reference_number'], self::FIXED],
        // Por usuario o dirección de los destinatarios de la cita / del manifiesto.
        'reception.scheduled' => [['request_number'], self::FIXED],
        'reception.changed' => [['request_number'], self::FIXED],
        'reception.cancelled' => [['request_number'], self::FIXED],
        'manifest_load.signed' => [['manifest_number', 'carrier'], self::FIXED],
        'weight_distribution.pending' => [['route_code'], self::ORG],
        'certificate.pending_enablement' => [['certificate_code', 'gestor'], self::ORG],
        'certificate.available' => [['certificate_code', 'gestor'], self::ORG],
        'certificate.correction_requested' => [['certificate_code', 'gestor'], self::ORG],
        'certificate.correction_answered' => [['certificate_code', 'gestor'], self::ORG],
        // Spec 027 (R6): a OPERACIONES y ADMINISTRADOR de la dueña de la sede (`storage_inventory.operate`).
        'storage.space_level_reached' => [['space_name', 'area_name', 'floor_name', 'branch_name', 'level', 'percent'], self::ORG],
    ];

    /** Spec 023 (Clarification 6; decisión del usuario 2026-11-26: de recepción solo `reception.scheduled`): críticos al crear el aviso. */
    public const INITIAL_CRITICAL = [
        'certificate.available', 'certificate.pending_enablement', 'conciliation.awaiting_response',
        'weight_distribution.pending', 'manifest_load.signed', 'reception.scheduled',
        // Revisión de seguridad M1 (decisión del usuario 2026-11-26): un vínculo nuevo debe verse siempre.
        'relationship.created',
    ];

    private const ORG = NotificationEvent::RECIPIENTS_ORGANIZATION_PERMISSION;

    private const FIXED = NotificationEvent::RECIPIENTS_FIXED;

    public function run(): void
    {
        DB::transaction(function () {
            foreach (self::EVENTS as $code => [$name, $category, $permissionCode, $entityType, $title, $body]) {
                [$variables, $recipientMode] = self::ADMINISTRATION[$code];
                $event = NotificationEvent::query()->firstOrNew(['code' => $code]);

                if (! $event->exists) {
                    $event->is_active = true;
                    $event->criticality = in_array($code, self::INITIAL_CRITICAL, true) ? NotificationEvent::CRITICAL : NotificationEvent::NORMAL;
                }

                $event->fill([
                    'name' => $name,
                    'category' => $category,
                    'permission_code' => $permissionCode,
                    'entity_type' => $entityType,
                    'default_title' => $title,
                    'default_body' => $body,
                    'exposed_variables' => self::exposedVariables($variables),
                    'recipient_mode' => $recipientMode,
                ])->save();

                self::ensureTemplate($event);
            }
        });
    }

    /**
     * @param  list<string>  $names
     * @return list<array{name: string, description: string, example: string}>
     */
    public static function exposedVariables(array $names): array
    {
        return array_map(fn (string $name) => ['name' => $name, 'description' => self::VARIABLES[$name][0], 'example' => self::VARIABLES[$name][1]], $names);
    }

    /** R2: solo si el aviso no tiene plantilla; nunca toca una existente. */
    private static function ensureTemplate(NotificationEvent $event): void
    {
        if ($event->template()->exists()) {
            return;
        }

        $template = NotificationTemplate::query()->forceCreate([
            'notification_event_id' => $event->id,
            'channel' => NotificationTemplate::CHANNEL_IN_APP,
            'title' => $event->default_title,
            'body' => $event->default_body,
            'version' => 1,
        ]);

        NotificationTemplateVersion::query()->forceCreate([
            'notification_template_id' => $template->id,
            'version' => 1,
            'title' => $template->title,
            'body' => $template->body,
            'is_active' => $event->is_active,
            'criticality' => $event->criticality,
            'role_ids' => [],
            'reason' => NotificationTemplateVersion::REASON_MIGRATION,
        ]);
    }
}
