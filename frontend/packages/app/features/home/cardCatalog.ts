import type { HomeSummaryModule } from './types'

// Spec 017 (T008, data-model "Catálogo de tarjetas"): COPIA del catálogo del
// backend, solo para el test de alineación con el menú
// (`apps/next/features/home/cardCatalog.test.ts`). La pantalla NO lo usa para
// decidir qué tarjetas mostrar: eso lo decide el servidor (research R1/R3).
// Fuente de verdad: una clase por tarjeta en
// `backend/app/Services/HomeSummary/Cards/` (indicada en cada entrada); si
// cambia allí, se cambia aquí.

export type HomeCardAudience = 'tenant' | 'staff'

export type HomeCardCatalogEntry = {
  key: string
  module: HomeSummaryModule
  /** Permisos en OR (= los del ítem del menú destino). Vacío: sin permiso, solo staff. */
  permission: string[]
  audience: HomeCardAudience
  /** Perspectiva de negocio en OR (`business_roles.code`); sin valor, no aplica. */
  businessRoles?: string[]
  /** `href` de ejemplo con la forma del contrato (contracts/api.md, tasks.md). */
  exampleHref: string
  /** Etiqueta del servidor (`label()`); solo documentada en las tarjetas que la fijan en su spec. */
  label?: string
  /** Desglose del servidor (`breakdown()`), sin los conteos; solo donde su spec lo fija. `href`: enlace del contador (spec 019 FR-023). */
  breakdown?: { key: string; label: string; href?: string }[]
}

const TODAY = '2026-11-17'

export const HOME_CARD_CATALOG: HomeCardCatalogEntry[] = [
  // Cards/RoutesTodayCard.php (T010)
  {
    key: 'routes_today',
    module: 'LOGISTICA',
    permission: ['transport_schedules.read'],
    audience: 'tenant',
    exampleHref: `/admin/collection-routes?date=${TODAY}`,
  },
  // Cards/ToScheduleCard.php (T011)
  {
    key: 'to_schedule',
    module: 'LOGISTICA',
    permission: ['transport_schedules.read'],
    audience: 'tenant',
    exampleHref: `/admin/collection-routes?date=${TODAY}&panel=pending`,
  },
  // Cards/UnloadsToResolveCard.php (T013). Spec 019 (T024, R9, FR-023): pierde
  // el desglose "Fuera de tolerancia (30 días)" (lo cubre `conciliations_pending`)
  // y su enlace deja de pedir `since=30d`.
  {
    key: 'unloads_to_resolve',
    module: 'LOGISTICA',
    permission: ['transport_schedules.read'],
    audience: 'tenant',
    exampleHref: '/admin/unload-receptions/carrier',
    breakdown: [{ key: 'pending_unload', label: 'Remanentes por descargar' }],
  },
  // Cards/MyRoutesTodayCard.php (T028). Con un solo recorrido En ruta hoy el
  // backend enlaza a `/admin/collection-routes/{id}`: el editor abre con
  // `transport_routes.read_assigned` (spec 014), aunque el ítem del menú de esa
  // ruta (Planificador) pida `transport_schedules.read`; por eso el ejemplo
  // comparable con el menú es `/admin/my-routes`.
  // Aclaración 27: pasa a "Mis recorridos" (hoy más En ruta de días
  // anteriores); la key puede cambiar a `my_routes` (por confirmar).
  {
    key: 'my_routes_today',
    module: 'LOGISTICA',
    permission: ['transport_routes.read_assigned'],
    audience: 'tenant',
    exampleHref: '/admin/my-routes',
  },
  // Aclaración 25: "Sedes por confirmar" se divide en dos, una por pestaña,
  // cada una con el permiso de esa pestaña (research R2). Sin el staff
  // (aclaración 1). Clases por confirmar con el backend.
  // Cards/OwnBranchesToConfirmCard.php
  {
    key: 'own_branches_to_confirm',
    module: 'ORGANIZACION',
    permission: ['branches.read'],
    audience: 'tenant',
    exampleHref: '/admin/branches/location-review?scope=own',
  },
  // Cards/ClientBranchesToConfirmCard.php
  {
    key: 'client_branches_to_confirm',
    module: 'ORGANIZACION',
    permission: ['transport_schedules.update'],
    audience: 'tenant',
    exampleHref: '/admin/branches/location-review?scope=schedulable',
  },
  // Cards/LoadRequestsAwaitingCard.php (T021)
  {
    key: 'load_requests_awaiting',
    module: 'SERVICIOS',
    permission: ['service_requests.read'],
    audience: 'tenant',
    businessRoles: ['GESTOR', 'SUBGESTOR'],
    exampleHref: '/admin/service-requests?awaiting=me',
  },
  // Cards/UnloadRequestsAwaitingCard.php (T021)
  {
    key: 'unload_requests_awaiting',
    module: 'SERVICIOS',
    permission: ['unload_requests.read'],
    audience: 'tenant',
    businessRoles: ['GESTOR', 'SUBGESTOR'],
    exampleHref: '/admin/unload-requests?awaiting=me',
  },
  // Aclaraciones 14–15: "Solicitudes en curso" se dividió en dos tarjetas.
  // Cards/LoadRequestsInProgressCard.php (T026)
  {
    key: 'load_requests_in_progress',
    module: 'SERVICIOS',
    permission: ['service_requests.read'],
    audience: 'tenant',
    businessRoles: ['GENERATOR'],
    exampleHref: '/admin/service-requests?status=in_progress&own=1',
  },
  // Cards/UnloadRequestsInProgressCard.php (T026)
  {
    key: 'unload_requests_in_progress',
    module: 'SERVICIOS',
    permission: ['unload_requests.read'],
    audience: 'tenant',
    businessRoles: ['GENERATOR'],
    exampleHref: '/admin/unload-requests?status=in_progress&own=1',
  },
  // Cards/ReceptionsTodayCard.php (T024)
  {
    key: 'receptions_today',
    module: 'SERVICIOS',
    permission: ['plant_reception_schedules.read'],
    audience: 'tenant',
    businessRoles: ['GESTOR', 'SUBGESTOR'],
    // Aclaración 16: abre en la planta con citas (o la primera si hay varias).
    exampleHref: `/admin/unload-requests/agenda?date=${TODAY}&branch=27`,
  },
  // Cards/EvaluationsAwaitingCard.php (T021)
  {
    key: 'evaluations_awaiting',
    module: 'RESIDUOS',
    permission: ['treatment_approvals.read'],
    audience: 'tenant',
    businessRoles: ['GESTOR', 'SUBGESTOR'],
    exampleHref: '/admin/treatment-approvals?awaiting=me',
  },
  // Cards/EvaluationsWaitingCard.php (T027)
  {
    key: 'evaluations_waiting',
    module: 'RESIDUOS',
    permission: ['treatment_approvals.read'],
    audience: 'tenant',
    businessRoles: ['GENERATOR'],
    exampleHref: '/admin/treatment-approvals?technical_status=PENDING&perspective=owner',
  },
  // Cards/ReceptionsToRegisterCard.php (T023)
  {
    key: 'receptions_to_register',
    module: 'OPERACIONES',
    permission: ['unload_receptions.weigh'],
    audience: 'tenant',
    exampleHref: '/admin/unload-receptions?status=DECLARED',
  },
  // Cards/ConciliationsPendingCard.php (spec 019, T024, research R9, FR-023):
  // sin ventana de días, los dos lados (transportador y receptora). Enlaza a
  // `?tab=awaiting_me`, o a `?tab=to_conciliate` si nada espera respuesta;
  // cada contador del desglose enlaza a su pestaña.
  {
    key: 'conciliations_pending',
    module: 'CERTIFICADOS',
    permission: ['conciliations.read'],
    audience: 'tenant',
    exampleHref: '/admin/conciliations?tab=awaiting_me',
    label: 'Conciliaciones de peso',
    breakdown: [
      { key: 'awaiting_me', label: 'Esperan tu respuesta', href: '/admin/conciliations?tab=awaiting_me' },
      { key: 'to_conciliate', label: 'Por conciliar', href: '/admin/conciliations?tab=to_conciliate' },
    ],
  },
  // Cards/InvitationRequestsCard.php (T030)
  {
    key: 'invitation_requests',
    module: 'PLATAFORMA',
    permission: ['users.create'],
    audience: 'staff',
    exampleHref: '/admin/invitation-requests',
  },
  // Cards/OrganizationsToReviewCard.php (T030), aclaración 4.
  {
    key: 'organizations_to_review',
    module: 'PLATAFORMA',
    permission: [],
    audience: 'staff',
    exampleHref: '/admin/organizations?status=PRO&active=0',
  },
  // Cards/RetentionExpiredCard.php (T030)
  {
    key: 'retention_expired',
    module: 'PLATAFORMA',
    permission: ['manifest_loads.read'],
    audience: 'staff',
    exampleHref: '/admin/manifest-loads/retention-expired',
  },
]
