import type {
  NotificationEventDetail,
  NotificationEventRow,
  NotificationTemplateVersion,
} from 'app/features/admin/notificationEventsTypes'

export const ROLES = {
  admin: { id: 1, code: 'ADMINISTRADOR', name: 'Administrador' },
  logistics: { id: 2, code: 'LOGÍSTICA', name: 'Logística' },
  operations: { id: 3, code: 'OPERACIONES', name: 'Operaciones' },
}

export function eventDetail(overrides: Partial<NotificationEventDetail> = {}): NotificationEventDetail {
  return {
    code: 'service_request.submitted',
    name: 'Solicitud de servicio enviada',
    category: 'service_requests',
    permission_code: 'service_requests.read',
    recipient_mode: 'ORGANIZATION_PERMISSION',
    is_active: true,
    criticality: 'NORMAL',
    template: { title: 'Solicitud enviada', body: '{request_number} de {generator_name}', version: 3, invalid_variables: [] },
    defaults: { title: 'Solicitud de servicio enviada', body: 'Nueva solicitud {request_number}' },
    variables: [
      { name: 'request_number', description: 'Número de la solicitud', example: 'SR-23-ABC123' },
      { name: 'generator_name', description: 'Organización generadora', example: 'Generador Andes' },
    ],
    roles: [],
    available_roles: [ROLES.admin, ROLES.logistics, ROLES.operations],
    limits: { title: 200, body: 500 },
    permissions: { manage: true },
    ...overrides,
  }
}

export function eventRow(overrides: Partial<NotificationEventRow> = {}): NotificationEventRow {
  return {
    code: 'service_request.submitted',
    name: 'Solicitud de servicio enviada',
    category: 'service_requests',
    is_active: true,
    criticality: 'NORMAL',
    recipient_mode: 'ORGANIZATION_PERMISSION',
    permission_code: 'service_requests.read',
    role_count: 0,
    roles: [],
    updated_at: '2026-11-26T10:00:00-05:00',
    updated_by: { name: 'Ana Admin' },
    ...overrides,
  }
}

export function version(overrides: Partial<NotificationTemplateVersion> = {}): NotificationTemplateVersion {
  return {
    version: 1,
    reason: 'MIGRATION',
    title: 'Solicitud de servicio enviada',
    body: 'Nueva solicitud {request_number}',
    is_active: true,
    criticality: 'NORMAL',
    roles: [],
    changed_fields: [],
    restored_from_version: null,
    created_by: null,
    created_at: '2026-11-26T08:00:00-05:00',
    ...overrides,
  }
}
