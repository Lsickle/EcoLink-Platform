<?php

namespace Database\Seeders;

use App\Models\NotificationEvent;
use Illuminate\Database\Seeder;

/**
 * Spec 022 (T004, data-model §1 y §3, FR-005): catálogo de tipos de aviso
 * de la bandeja, verificado contra `app/Notifications/` en T002.
 *
 * Textos en español con `{variables}` limitadas a códigos o números del
 * elemento, nombres de organizaciones, nombres de residuos y de tratamientos
 * (Clarification 16) y etiquetas cerradas (FR-002): nunca nombres de
 * personas, notas, motivos, sedes ni placas.
 *
 * Criticidad: todos NORMAL hasta que la spec 024 decida cuáles son críticos.
 * Idempotente (`updateOrCreate` por `code`); se corre al desplegar. Desde la
 * spec 023 los textos serán administrables y este seeder deberá dejar de
 * sobrescribirlos.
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
    ];

    public function run(): void
    {
        foreach (self::EVENTS as $code => [$name, $category, $permissionCode, $entityType, $title, $body]) {
            NotificationEvent::query()->updateOrCreate(['code' => $code], [
                'name' => $name,
                'category' => $category,
                'criticality' => 'NORMAL',
                'permission_code' => $permissionCode,
                'entity_type' => $entityType,
                'default_title' => $title,
                'default_body' => $body,
                'is_active' => true,
            ]);
        }
    }
}
