// Reorganización del sidebar en 7 grupos temáticos desplegables (2026-09-28)
// -- reclasifica los ~60 ítems que antes vivían en arrays planos inline
// dentro de app-sidebar.tsx (navMain/navAdmin/navResiduos/navCatalogs/
// navPlatform) en 7 grupos por dominio de negocio, cada uno con su propio
// color distintivo (ver `colorVar`, consumido por NavMain/globals.css).
//
// IMPORTANTE: este archivo NO cambia ningún `permission` ni `url` respecto
// al array del que salió cada ítem -- son copias literales, solo se movió
// la agrupación. El filtrado por permiso (`hasRequiredPermission`) sigue
// viviendo en app-sidebar.tsx, sin cambios de lógica. La capa NUEVA de
// filtrado (¿la organización tiene este módulo habilitado?) también vive en
// app-sidebar.tsx, usando `SidebarModuleCode` como llave.
//
// "Inicio" y "Plataforma" quedan FUERA de este mecanismo de 2 capas (ver
// `navHomeItems`/`navPlatformItems` al final) -- comportamiento sin cambios.
import type * as React from "react"
import { LINKED_ORGANIZATIONS_URLS } from "@/config/linked-organization-urls"
import type { SidebarAudience } from "@/config/sidebar-visibility"
import {
  AlertTriangleIcon,
  ArchiveIcon,
  AwardIcon,
  BellRingIcon,
  BuildingIcon,
  CalendarClockIcon,
  CalendarDaysIcon,
  CarFrontIcon,
  ChartPieIcon,
  ClipboardCheckIcon,
  ClipboardListIcon,
  DropletsIcon,
  FileSignatureIcon,
  FlaskConicalIcon,
  FlaskRoundIcon,
  GlobeIcon,
  HandshakeIcon,
  IdCardIcon,
  KeyRoundIcon,
  LandPlotIcon,
  LayersIcon,
  LayoutDashboardIcon,
  LayoutGridIcon,
  MailPlusIcon,
  MailSearchIcon,
  MapIcon,
  MapPinIcon,
  MapPinnedIcon,
  NetworkIcon,
  PackageCheckIcon,
  ScaleIcon,
  PackageIcon,
  PackageSearchIcon,
  RecycleIcon,
  SendIcon,
  ShieldAlertIcon,
  ShieldCheckIcon,
  TruckIcon,
  RouteIcon,
  UploadCloudIcon,
  UserCheckIcon,
  UserRoundIcon,
  UsersIcon,
  WarehouseIcon,
  WorkflowIcon,
  Building2Icon,
} from "lucide-react"

// Códigos EXACTOS acordados con el backend (contrato en paralelo, 2026-09-28)
// -- catálogo `sidebar_modules`, 7 filas. `AuthUser.organization_enabled_sidebar_modules`
// y `AdminSidebarModule.code` usan estos mismos strings, no inventar otros.
export type SidebarModuleCode =
  | "ORGANIZACION"
  | "RESIDUOS"
  | "SERVICIOS"
  | "LOGISTICA"
  | "OPERACIONES"
  | "CERTIFICADOS"
  | "ADMINISTRACION"

// Vistas antiguas de programación suelta (anteriores al planificador de
// recorridos, spec 012): se conservan sin cambios, solo con el ícono en azul
// grisáceo para distinguirlas (pedido del usuario, 2026-11-17).
const LEGACY_SCHEDULING_ICON_COLOR = "--sidebar-legacy-programacion"

export type SidebarNavItem = {
  title: string
  url: string
  icon: React.ReactNode
  permission?: string | string[]
  // Ver `iconColorVar` en nav-main.tsx.
  iconColorVar?: string
  // Spec 007 (research R4) -- ver config/sidebar-visibility.ts. 'staff':
  // solo personal de EcoLink; 'tenant': solo organizaciones no-EcoLink.
  audience?: SidebarAudience
  // Códigos de rol organizacional; basta con que la organización tenga uno
  // ACTIVO (FR-001).
  businessRoles?: string[]
}

// Spec 025 (FR-018): grupos del menú que no son un módulo de `sidebar_modules`
// (no existe en el backend). Se habilitan con `moduleCode`.
export type SidebarGroupCode = SidebarModuleCode | "TRATAMIENTOS"

export type SidebarNavGroup = {
  code: SidebarGroupCode
  // Módulo de `sidebar_modules` que habilita el grupo; sin valor, `code`.
  moduleCode?: SidebarModuleCode
  label: string
  colorVar: string
  items: SidebarNavItem[]
}

export const sidebarModuleGroups: SidebarNavGroup[] = [
  {
    code: "ORGANIZACION",
    label: "Organización",
    colorVar: "--sidebar-group-organizacion",
    items: [
      // Plan "CRUD de Sedes (Branches) + Contactos" -- acceso DUAL (platform
      // staff ve todas, un tenant admin solo las suyas).
      { title: "Sucursales", url: "/admin/branches", icon: <WarehouseIcon />, permission: "branches.read" },
      // Spec 012b (US6-2): sedes sin ubicación confirmada, propias (ADMINISTRADOR,
      // staff) y de clientes (LOGÍSTICA y quien programa). Cualquiera de los dos basta.
      {
        title: "Sedes por confirmar",
        url: "/admin/branches/location-review",
        icon: <MapPinnedIcon />,
        permission: ["branches.read", "transport_schedules.update"],
      },
      // Spec 026 (FR-013): diseño de áreas de almacenamiento de las sedes que
      // reciben residuos. La página lista las sedes con enlace a su editor.
      {
        title: "Áreas de almacenamiento",
        url: "/admin/storage-areas",
        icon: <LayoutGridIcon />,
        permission: "storage_areas.read",
        businessRoles: ["GESTOR", "SUBGESTOR"],
      },
      { title: "Contactos", url: "/admin/contacts", icon: <IdCardIcon />, permission: "contacts.read" },
      // Spec 015 (US5, FR-009, contracts §3): tolerancia de descargue de la
      // organización propia (ADMINISTRADOR del gestor o Subgestor; el staff
      // la configura en el detalle de la organización y aquí recibe 403).
      {
        title: "Tolerancia de descargue",
        url: "/admin/my-organization/unload-tolerance",
        icon: <ScaleIcon />,
        permission: "organizations.update_unload_tolerance",
        audience: "tenant",
        businessRoles: ["GESTOR", "SUBGESTOR"],
      },
      {
        title: "Áreas Organizacionales",
        url: "/admin/catalogs/organizational-areas",
        icon: <NetworkIcon />,
        permission: "organizational_areas.read",
      },
      // Spec 007 (FR-002..006, research R3/R4): una entrada por tipo de
      // organización del otro lado, para organizaciones no-EcoLink. Rol
      // organizacional activo + `.read` de CUALQUIERA de sus fuentes. El
      // orden final lo pone `orderOrganizationItems` según el rol principal.
      {
        title: "Gestores",
        url: LINKED_ORGANIZATIONS_URLS.gestores,
        icon: <NetworkIcon />,
        audience: "tenant",
        businessRoles: ["GENERATOR", "SUBGESTOR"],
        permission: ["generator_gestor_relationships.read", "subgestor_gestor_relationships.read"],
      },
      {
        title: "Generadores",
        url: LINKED_ORGANIZATIONS_URLS.generadores,
        icon: <NetworkIcon />,
        audience: "tenant",
        businessRoles: ["GESTOR", "SUBGESTOR"],
        permission: ["generator_gestor_relationships.read", "generator_subgestor_relationships.read"],
      },
      {
        title: "Subgestores",
        url: LINKED_ORGANIZATIONS_URLS.subgestores,
        icon: <NetworkIcon />,
        audience: "tenant",
        businessRoles: ["GENERATOR", "GESTOR"],
        permission: ["generator_subgestor_relationships.read", "subgestor_gestor_relationships.read"],
      },
      // Las tres listas completas quedan solo para el personal de EcoLink
      // (spec 007, FR-007/FR-019).
      // Cadena Generador -> Subgestor -> Gestor (confirmado 2026-08-09).
      {
        title: "Generadores por Subgestor",
        url: "/admin/generator-subgestor-relationships",
        icon: <NetworkIcon />,
        permission: "generator_subgestor_relationships.read",
        audience: "staff",
      },
      // Vínculo comercial DIRECTO Generador -> Gestor (confirmado 2026-08-11).
      {
        title: "Generadores por Gestor",
        url: "/admin/generator-gestor-relationships",
        icon: <NetworkIcon />,
        permission: "generator_gestor_relationships.read",
        audience: "staff",
      },
      // Vínculo Subgestor -> Gestor (2026-08-15). "Gestores/Subgestores
      // Vinculados" desde la spec 007 (FR-019; antes "Gestores Externos
      // Vinculados", spec 006).
      {
        title: "Gestores/Subgestores Vinculados",
        url: "/admin/subgestor-gestor-relationships",
        icon: <NetworkIcon />,
        permission: "subgestor_gestor_relationships.read",
        audience: "staff",
      },
      // Autoservicio de Subgestor/Gestor (confirmado 2026-08-11) -- visible
      // con CUALQUIERA de los dos permisos `.create` (OR).
      {
        title: "Carga Masiva de Generadores",
        url: "/admin/generators/bulk-import",
        icon: <UploadCloudIcon />,
        permission: ["generator_subgestor_relationships.create", "generator_gestor_relationships.create"],
        // Spec 007, FR-008: registra Generadores clientes, así que solo para
        // organizaciones Gestor o Subgestor.
        businessRoles: ["GESTOR", "SUBGESTOR"],
      },
    ],
  },
  {
    code: "RESIDUOS",
    label: "Residuos",
    colorVar: "--sidebar-group-residuos",
    items: [
      // Núcleo del Módulo Residuos -- declaración/clasificación (wizard de 5
      // pasos, `wastes`). Acceso DUAL.
      { title: "Residuos", url: "/admin/wastes", icon: <ClipboardListIcon />, permission: "wastes.read" },
      {
        title: "Carga Masiva de Residuos",
        url: "/admin/wastes/bulk-import",
        icon: <UploadCloudIcon />,
        permission: "wastes.create",
      },
      // "Residuos Preaprobados" (RN-191).
      {
        title: "Residuos Preaprobados",
        url: "/admin/preapproved-wastes",
        icon: <ClipboardCheckIcon />,
        permission: "preapproved_wastes.read",
      },
      // Evaluación del residuo para asignarle tratamiento
      // (`waste_treatment_approvals`). Decisión del usuario 2026-11-06: lo que
      // se evalúa es el residuo -> "Evaluaciones de Residuos", y vive en el
      // grupo Residuos (antes "Evaluaciones de Tratamiento" en Operaciones).
      {
        title: "Evaluaciones de Residuos",
        url: "/admin/treatment-approvals",
        icon: <ClipboardCheckIcon />,
        permission: "treatment_approvals.read",
      },
    ],
  },
  {
    code: "SERVICIOS",
    label: "Servicios",
    colorVar: "--sidebar-group-servicios",
    items: [
      // Solicitudes de Servicio (CU-014, Fase 1b, D-S01/D-S25) -- acceso NO
      // simétrico, ver ServiceRequestPolicy. Decisión del usuario 2026-11-06:
      // en el sidebar se llama "Solicitudes de Cargue" (el cargue de los
      // residuos lo hace otra organización, Gestor o Subgestor).
      {
        title: "Solicitudes de Cargue",
        url: "/admin/service-requests",
        icon: <SendIcon />,
        permission: "service_requests.read",
      },
      // Programación Logística, Fase 4 "Cita de Recepción en Planta" (D-PRG-02).
      // Decisión del usuario 2026-11-06: sale de Logística a Servicios, para
      // hacer las solicitudes de descargue desde aquí.
      {
        title: "Solicitudes de Descargue",
        url: "/admin/unload-requests",
        icon: <PackageSearchIcon />,
        permission: "unload_requests.read",
      },
      // Spec 010 (decisión 4): el Calendario de Recepciones reemplaza la
      // "Agenda de Recepciones en Planta"; la ruta se conserva. Vive en
      // Servicios, junto a las solicitudes que programa (pedido del usuario,
      // 2026-11-07; antes estaba en Logística).
      {
        title: "Calendario de Recepciones",
        url: "/admin/unload-requests/agenda",
        icon: <CalendarClockIcon />,
        permission: "plant_reception_schedules.read",
      },
    ],
  },
  {
    code: "LOGISTICA",
    label: "Logística",
    colorVar: "--sidebar-group-logistica",
    items: [
      // CRUD de Vehículos (RN-VEH-001 a RN-VEH-008, CU-051.1/.2/.3/.4).
      { title: "Vehículos", url: "/admin/vehicles", icon: <CarFrontIcon />, permission: "vehicles.read" },
      {
        title: "Conductores",
        url: "/admin/transport-personnel",
        icon: <UserRoundIcon />,
        permission: "transport_personnel.read",
      },
      // Módulo Programación Logística, Fase 2a (D-PRG-01 a D-PRG-14).
      {
        title: "Programación de Recolección",
        url: "/admin/transport-schedules",
        icon: <TruckIcon />,
        permission: "transport_schedules.read",
        iconColorVar: LEGACY_SCHEDULING_ICON_COLOR,
      },
      // Spec 012 (FR-034): planificador de recorridos de recolección, para
      // Administrador y Logística de la organización que programa.
      {
        title: "Planificador de recorridos",
        url: "/admin/collection-routes",
        icon: <RouteIcon />,
        permission: "transport_schedules.read",
      },
      // Spec 014 (US3, FR-021): recorridos donde la ficha del usuario es el
      // conductor o el auxiliar (rol Conductor/Auxiliar).
      {
        title: "Mis recorridos",
        url: "/admin/my-routes",
        icon: <RouteIcon />,
        permission: "transport_routes.read_assigned",
      },
      // "Dispatch board" (CU-059).
      {
        title: "Rutas de Transporte",
        url: "/admin/transport-schedules/dispatch-board",
        icon: <MapIcon />,
        permission: "transport_routes.read",
        iconColorVar: LEGACY_SCHEDULING_ICON_COLOR,
      },
      // Calendario de programación (shell de UI, 2026-09-28) -- mismo
      // permiso que exige TransportScheduleCalendarScreen (`useRequireAuth`).
      {
        title: "Calendario de Programación",
        url: "/admin/transport-schedules/calendar",
        icon: <CalendarDaysIcon />,
        permission: "transport_schedules.create",
        iconColorVar: LEGACY_SCHEDULING_ICON_COLOR,
      },
      // "Programación por Localidad" (mapa de Bogotá, 2026-09-30) -- vista
      // de solo lectura, gateada por `transport_schedules.read` (mismo
      // permiso que el listado, distinto de `.create` que exige el
      // Calendario porque ese sí programa).
      {
        title: "Programación por Localidad",
        url: "/admin/transport-schedules/locality-map",
        icon: <MapPinnedIcon />,
        permission: "transport_schedules.read",
        iconColorVar: LEGACY_SCHEDULING_ICON_COLOR,
      },
      // Módulo Manifiesto de Cargue, Fase 3.
      {
        title: "Manifiestos de Cargue",
        url: "/admin/manifest-loads",
        icon: <FileSignatureIcon />,
        permission: "manifest_loads.read",
      },
      // Spec 013 (FR-022, US6): conservación vencida, solo personal de
      // EcoLink (el backend responde 403 a cualquier otro).
      {
        title: "Manifiestos con conservación vencida",
        url: "/admin/manifest-loads/retention-expired",
        icon: <ArchiveIcon />,
        permission: "manifest_loads.read",
        audience: "staff",
      },
      // Módulo Manifiesto de Descargue, Fase 5 (última fase del plan).
      {
        title: "Manifiestos de Descargue",
        url: "/admin/manifest-unloads",
        icon: <PackageCheckIcon />,
        permission: "manifest_unloads.read",
      },
      // Spec 015 (T035, US4, FR-013, FR-014b): remanentes y conciliación
      // pendientes de los recorridos de Logística (el staff recibe 403).
      {
        title: "Descargues por resolver",
        url: "/admin/unload-receptions/carrier",
        icon: <ScaleIcon />,
        permission: "transport_schedules.read",
        audience: "tenant",
      },
      // "Modalidad 3" -- gestión de `gestor_carrier_authorizations`.
      {
        title: "Autorizaciones de Transportador",
        url: "/admin/gestor-carrier-authorizations",
        icon: <UserCheckIcon />,
        permission: "gestor_carrier_authorizations.read",
      },
    ],
  },
  {
    code: "OPERACIONES",
    label: "Operaciones",
    colorVar: "--sidebar-group-operaciones",
    items: [
      // Spec 027 (T018): inventario de almacenamiento (ubicar, trasladar y
      // sacar residuos). La página lista las sedes con enlace a su inventario.
      {
        title: "Inventario de almacenamiento",
        url: "/admin/storage-inventory",
        icon: <PackageIcon />,
        permission: "storage_areas.read",
        businessRoles: ["GESTOR", "SUBGESTOR"],
      },
      // Módulo Tratamiento (RN-063/D-R02) -- "Tratamientos de Sucursal",
      // acceso DUAL.
      {
        title: "Tratamientos de Sucursal",
        url: "/admin/branch-treatments",
        icon: <FlaskRoundIcon />,
        permission: "branch_treatments.read",
      },
      // Spec 015 (T032, US2, FR-005): la planta que opera en EcoLink registra
      // el peso recibido (OPERACIONES/ADMINISTRADOR de la receptora; staff 403).
      {
        title: "Recepciones por registrar",
        url: "/admin/unload-receptions",
        icon: <ScaleIcon />,
        // Spec 029: lectura del lado de planta o registrar el peso (cualquiera).
        permission: ["unload_receptions.read", "unload_receptions.weigh"],
        audience: "tenant",
      },
      // Catálogo GLOBAL de tipos de tratamiento ambiental (RN-063/D-R02).
      {
        title: "Tratamientos",
        url: "/admin/catalogs/treatments",
        icon: <FlaskConicalIcon />,
        permission: "treatments.read",
      },
    ],
  },
  // Spec 025 (T012, FR-017, FR-018): registro de tratamientos del gestor
  // (CU-039, CU-040). Organizaciones gestoras y, en solo lectura, el staff de
  // EcoLink (Clarification 10; el staff no pasa por el rol de negocio). No hay un módulo "Tratamientos" en
  // `sidebar_modules`: el grupo se habilita con OPERACIONES (mismo color),
  // donde vive la recepción en planta que lo alimenta.
  {
    code: "TRATAMIENTOS",
    moduleCode: "OPERACIONES",
    label: "Tratamientos",
    colorVar: "--sidebar-group-operaciones",
    items: [
      {
        title: "Pendientes de tratar",
        url: "/admin/treatments/pending",
        icon: <ClipboardCheckIcon />,
        permission: "treatments.executions.read",
        businessRoles: ["GESTOR"],
      },
      {
        title: "Tratamientos",
        url: "/admin/treatments/executions",
        icon: <FlaskConicalIcon />,
        permission: "treatments.executions.read",
        businessRoles: ["GESTOR"],
      },
    ],
  },
  {
    code: "CERTIFICADOS",
    label: "Certificados",
    colorVar: "--sidebar-group-certificados",
    items: [
      // Spec 019 (T025, research R11, FR-020): primer paso de la cadena
      // conciliación -> distribución -> certificado. Tenant y staff (el staff
      // solo consulta; el backend le niega proponer/aceptar).
      {
        title: "Conciliación de pesos",
        url: "/admin/conciliations",
        icon: <HandshakeIcon />,
        permission: "conciliations.read",
      },
      // Spec 020 (T044, US4, FR-020): segundo paso de la cadena. Transportadora,
      // receptora PLATFORM y staff (los dos últimos solo consultan).
      {
        title: "Distribución de pesos",
        url: "/admin/weight-distributions",
        icon: <ChartPieIcon />,
        permission: "weight_distributions.read",
      },
      // Spec 021 (T030, US2, FR-017): último paso de la cadena. Gestor emisor,
      // Subgestor, generador (y su matriz, solo lectura) y staff; cada uno ve
      // las pestañas de su perspectiva.
      {
        title: "Certificados",
        url: "/admin/certificates",
        icon: <AwardIcon />,
        permission: "certificates.read",
      },
    ],
  },
  {
    code: "ADMINISTRACION",
    label: "Administración",
    colorVar: "--sidebar-group-administracion",
    items: [
      { title: "Usuarios", url: "/admin/users", icon: <UsersIcon />, permission: "users.read" },
      { title: "Roles", url: "/admin/roles", icon: <ShieldCheckIcon />, permission: "roles.read" },
      { title: "Permisos", url: "/admin/permissions", icon: <KeyRoundIcon />, permission: "permissions.read" },
      {
        title: "Matriz de Permisos",
        url: "/admin/permissions/matrix",
        icon: <LayoutGridIcon />,
        permission: "permissions.read",
      },
      // Mecanismo de invitación (CU-006.1 modificado). Solo personal de
      // EcoLink con `users.create`, igual que su endpoint
      // (InvitationRequestController@index); antes pedía `users.read` y al
      // Administrador de un cliente le daba 403 (spec 017, aclaración 11).
      {
        title: "Solicitudes de Invitación",
        url: "/admin/invitation-requests",
        icon: <MailPlusIcon />,
        permission: "users.create",
        audience: "staff",
      },
      // CU-021 "Configurar Workflow" (D-WF-01).
      { title: "Workflows", url: "/admin/workflows", icon: <WorkflowIcon />, permission: "workflows.manage" },
      // Spec 023 (T021, FR-017, Clarification 10, research R8): administración
      // de la bandeja de notificaciones (textos globales). Solo personal de
      // EcoLink: el ADMINISTRADOR de un cliente tiene el permiso por rol pero
      // el backend le responde 404.
      {
        title: "Notificaciones",
        url: "/admin/notification-events",
        icon: <BellRingIcon />,
        permission: "notifications.templates.read",
        audience: "staff",
      },
      // Spec 024 (T012, FR-014, research R7): historial de correos con
      // evidencia de envío. Solo personal de EcoLink (la API responde 404 al
      // resto, incluido el ADMINISTRADOR de un cliente).
      {
        title: "Historial de correos",
        url: "/admin/mail-history",
        icon: <MailSearchIcon />,
        permission: "notifications.history.read",
        audience: "staff",
      },
    ],
  },
]

// "Catálogos del Sistema" (decisión del usuario, 2026-11-03): catálogos
// GLOBALES que solo gestiona el personal de EcoLink -- salieron de
// "Organización" (ubicación, tipos de sucursal) y "Residuos" (RESPEL). Fuera
// del mecanismo de módulos: gate por `is_platform_staff` como "Plataforma", y
// además por el permiso de cada ítem. El backend rechaza la escritura a quien
// no sea staff; la LECTURA sigue abierta porque los formularios de todas las
// organizaciones usan estos valores.
export const navSystemCatalogItems: SidebarNavItem[] = [
  // Batch 1/3 de Catálogos Maestros (geografía en cascada, D-P01).
  { title: "Países", url: "/admin/catalogs/countries", icon: <GlobeIcon />, permission: "geography.read", iconColorVar: "--sidebar-group-organizacion" },
  { title: "Departamentos", url: "/admin/catalogs/departments", icon: <MapIcon />, permission: "geography.read", iconColorVar: "--sidebar-group-organizacion" },
  { title: "Municipios", url: "/admin/catalogs/municipalities", icon: <MapPinIcon />, permission: "geography.read", iconColorVar: "--sidebar-group-organizacion" },
  { title: "Localidades", url: "/admin/catalogs/localities", icon: <LandPlotIcon />, permission: "geography.read", iconColorVar: "--sidebar-group-organizacion" },
  { title: "Tipos de Sucursal", url: "/admin/catalogs/branch-types", icon: <Building2Icon />, permission: "branch_types.read", iconColorVar: "--sidebar-group-organizacion" },
  // Batch 2/3 y 3/3 de Catálogos Maestros (RESPEL).
  {
    title: "Categoría de Residuo",
    url: "/admin/catalogs/waste-categories",
    icon: <LayersIcon />,
    permission: "waste_categories.read",
    iconColorVar: "--sidebar-group-residuos",
  },
  { title: "Estado Físico", url: "/admin/catalogs/physical-states", icon: <DropletsIcon />, permission: "physical_states.read", iconColorVar: "--sidebar-group-residuos" },
  { title: "Tipos de Embalaje", url: "/admin/catalogs/packaging-types", icon: <PackageIcon />, permission: "packaging_types.read", iconColorVar: "--sidebar-group-residuos" },
  {
    title: "Estados del Embalaje",
    url: "/admin/catalogs/packaging-conditions",
    icon: <ShieldAlertIcon />,
    permission: "packaging_conditions.read",
    iconColorVar: "--sidebar-group-residuos",
  },
  {
    title: "Características de Peligrosidad",
    url: "/admin/catalogs/hazard-characteristics",
    icon: <AlertTriangleIcon />,
    permission: "hazard_characteristics.read",
    iconColorVar: "--sidebar-group-residuos",
  },
  // Segunda tanda (decisión del usuario, 2026-11-03): Corrientes Y/A salió de
  // "Residuos"; Tipos de Vehículo y Códigos UN, de "Logística".
  {
    title: "Corrientes Y/A",
    url: "/admin/waste-streams",
    icon: <RecycleIcon />,
    permission: "waste_streams.read",
    iconColorVar: "--sidebar-group-residuos",
  },
  {
    title: "Tipos de Vehículo",
    url: "/admin/catalogs/vehicle-types",
    icon: <TruckIcon />,
    permission: "vehicle_types.read",
    iconColorVar: "--sidebar-group-logistica",
  },
  { title: "Códigos UN", url: "/admin/un-codes", icon: <TruckIcon />, permission: "un_codes.read", iconColorVar: "--sidebar-group-logistica" },
]

// Fuera del mecanismo de 2 capas -- siempre visible, sin gate de permiso ni
// de módulo (comportamiento sin cambios respecto al `navMain` original).
export const navHomeItems: SidebarNavItem[] = [{ title: "Inicio", url: "/", icon: <LayoutDashboardIcon /> }]

// Fuera del mecanismo de 2 capas -- gate exclusivo por `is_platform_staff`
// (NO por permiso RBAC ni por módulo habilitado), comportamiento sin
// cambios respecto al `navPlatform` original.
export const navPlatformItems: SidebarNavItem[] = [
  { title: "Organizaciones", url: "/admin/organizations", icon: <BuildingIcon /> },
]
