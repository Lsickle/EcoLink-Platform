# Data Model: Administración de la bandeja (spec 023)

Migraciones `2026_11_27_00000{1..4}`.

## 1. `notification_events` (cambios)

| Columna | Cambio |
|---|---|
| `exposed_variables` | **nueva** jsonb NOT NULL DEFAULT `'[]'`: `[{"name": "request_number", "description": "Número de la solicitud", "example": "SR-23-ABC123"}]` |
| `recipient_mode` | **nueva** varchar(30) CHECK IN ('ORGANIZATION_PERMISSION','FIXED') |
| `is_active`, `criticality` | pasan a ser administrados; CHECK `NOT (criticality = 'CRITICAL' AND is_active = false)` |
| `default_title`, `default_body` | sin cambio: texto por defecto del sistema (respaldo del render) |

Datos: `criticality = 'CRITICAL'` para `certificate.available`, `certificate.pending_enablement`, `conciliation.awaiting_response`, `weight_distribution.pending`, `manifest_load.signed`, `reception.scheduled` y `relationship.created` (7 críticos; `reception.changed` y `reception.cancelled` quedan NORMAL; `relationship.created` por la revisión de seguridad M1; decisiones del usuario 2026-11-26).

### Variables y destinatarios por aviso (T002, verificado contra cada `toInbox()` el 2026-11-26)

Fuente: `NotificationEventSeeder::VARIABLES` y `::ADMINISTRATION`. `ORG` = `ORGANIZATION_PERMISSION` (pasa por `InboxNotifier::deliverToOrganization()`, vía `OrganizationNotifier`); `FIXED` = usuario concreto, por dirección o por rol de planta.

| Aviso | Variables | Modo |
|---|---|---|
| `service_request.submitted` | generator, request_code | ORG |
| `service_request.intermediary_approved` | subgestor, request_code | ORG |
| `service_request.approved` / `.rejected` | counterparty, request_code | ORG |
| `collection.removed_by_generator` | generator, request_code, route_code | ORG |
| `collection.scheduled` / `.rescheduled` / `.removed` / `.cancelled` / `.not_collected` / `.reassigned` | request_code, request_codes, carrier | ORG |
| `crew.assigned` / `.unassigned` / `.changed` | capacity, route_code | FIXED (usuario del conductor/auxiliar) |
| `unload_request.resources_changed` / `.lines_added` / `.lines_removed` / `.cancelled` | request_number | FIXED (usuarios de la planta por rol) |
| `collection.additional_waste` | waste, generator, request_number | FIXED (usuarios de la planta por rol) |
| `waste_evaluation.requested` | requester, waste | ORG |
| `waste_evaluation.assigned` | gestor, waste, treatment | ORG |
| `waste_evaluation.declined` | recipient, waste | ORG |
| `waste.intermediary_technical_pending` | gestor, waste, treatment | ORG |
| `waste.rejected` | requester, waste | ORG |
| `relationship.created` | organization, role | ORG (decisión del usuario 2026-11-26: los controladores de vínculos entregan la bandeja con `deliverToOrganization()`, misma organización y permiso; el correo no cambia) |
| `conciliation.awaiting_response` | reference_number | ORG |
| `conciliation.agreed` | reference_number | FIXED (al proponente; a su organización solo como respaldo) |
| `reception.scheduled` / `.changed` / `.cancelled` | request_number | FIXED (usuario o dirección) |
| `manifest_load.signed` | manifest_number, carrier | FIXED (usuario o dirección) |
| `weight_distribution.pending` | route_code | ORG |
| `certificate.pending_enablement` / `.available` / `.correction_requested` / `.correction_answered` | certificate_code, gestor | ORG |

Total: 23 ORG y 13 FIXED. Variables (descripción · ejemplo): `request_code` Código de la Solicitud de Cargue · SR-23-ITIEVR9E; `request_codes` Códigos de las Solicitudes de Cargue afectadas · SR-23-ITIEVR9E, SR-23-K4P2QX7M; `request_number` Número de la solicitud de descargue · SOL-12-K4P2QX7M; `route_code` Código del recorrido · RUTA-12-H7D3LQ2A; `reference_number` Número de la conciliación · CNC-2026-000005; `manifest_number` Número del manifiesto de cargue · MAN-2026-000003; `certificate_code` Código del certificado · CER-2026-000001; `waste` Residuo (nombre y código) · Aceite usado (RES-0001); `treatment` Nombre del tratamiento · Incineración; `generator`, `subgestor`, `counterparty`, `carrier`, `requester`, `gestor`, `recipient`, `organization` razones sociales de organizaciones (`requester` puede ser "EcoLink"); `capacity` conductor/auxiliar; `role` Gestor/Subgestor.

**Confirmado**: ninguna variable es un dato personal, nota, motivo, sede ni placa (todas las razones sociales salen de `organizations.legal_name`; `requester` de `waste.rejected` es la razón social del Gestor o "EcoLink"). Los motivos que reciben algunos constructores (`WasteRejected`, `WasteEvaluationDeclined`, `ServiceRequestDecided`) **no** están en `params` y no se exponen.

## 2. `notification_templates` (nueva, nombre canónico)

| Columna | Tipo | Notas |
|---|---|---|
| id, uuid | | |
| notification_event_id | FK RESTRICT | |
| channel | varchar(10) CHECK = 'IN_APP' | el correo queda fuera (Clarification 14) |
| title | varchar(200) | con `{variables}` |
| body | varchar(500) | con `{variables}` |
| version | integer NOT NULL DEFAULT 1 | concurrencia |
| updated_by | FK users NULL | NULL en la migración |
| timestamps | | |

UNIQUE (`notification_event_id`, `channel`).

## 3. `notification_template_recipients` (nueva)

`notification_template_id` FK CASCADE, `role_id` FK RESTRICT; PK compuesta. Vacía = todos los del permiso.

Roles elegibles: `roles` con `is_system = true`, `tenant_organization_id IS NULL` e `is_active = true`.

## 4. `notification_template_versions` (nueva, solo inserción)

| Columna | Tipo |
|---|---|
| id | |
| notification_template_id | FK |
| version | integer; UNIQUE (`notification_template_id`, `version`) |
| title, body | |
| is_active | boolean |
| criticality | varchar(10) |
| role_ids | jsonb |
| reason | varchar(10) CHECK IN ('MIGRATION','EDIT','RESTORE') |
| restored_from_version | integer NULL |
| created_by | FK users NULL |
| created_at | |

Trigger sin UPDATE ni DELETE (única excepción: el `ON DELETE SET NULL` de `created_by` al borrar un usuario) y trigger `BEFORE TRUNCATE ... FOR EACH STATEMENT` (revisión de seguridad B3). CHECKs: `reason`, `criticality`, y `restored_from_version` no nulo si y solo si `reason = 'RESTORE'`.

## 5. `inbox_notifications` (cambio)

`is_test` boolean NOT NULL DEFAULT false (notificación de prueba del administrador).

## Flujo de una notificación

```
evento → InboxNotifier
   evento inactivo ─► nada (correo sigue)
   destinatarios = permiso [∩ roles elegidos, si no queda vacío]
   texto = plantilla vigente ── falla ─► default del sistema + registro
```
