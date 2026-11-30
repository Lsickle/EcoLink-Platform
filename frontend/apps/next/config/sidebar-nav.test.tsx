import { describe, expect, test } from 'vitest'
import { sidebarModuleGroups } from './sidebar-nav'

const items = sidebarModuleGroups.flatMap((group) => group.items)
const byUrl = (url: string) => items.find((candidate) => candidate.url === url)

describe('sidebar-nav', () => {
  // Spec 007, FR-019: el título pasa de "Gestores Externos Vinculados" (spec
  // 006) a "Gestores/Subgestores Vinculados", y la entrada queda para staff.
  test('el vínculo Subgestor -> Gestor se llama "Gestores/Subgestores Vinculados" y es solo para staff', () => {
    const item = byUrl('/admin/subgestor-gestor-relationships')

    expect(item?.title).toBe('Gestores/Subgestores Vinculados')
    expect(item?.audience).toBe('staff')
    expect(items.some((candidate) => candidate.title === 'Gestores Externos Vinculados')).toBe(false)
  })

  test('las listas de EcoLink conservan url y permiso, con audience staff (FR-007)', () => {
    expect(byUrl('/admin/generator-gestor-relationships')).toMatchObject({
      title: 'Generadores por Gestor',
      audience: 'staff',
      permission: 'generator_gestor_relationships.read',
    })
    expect(byUrl('/admin/generator-subgestor-relationships')).toMatchObject({
      title: 'Generadores por Subgestor',
      audience: 'staff',
      permission: 'generator_subgestor_relationships.read',
    })
  })

  // Spec 007, FR-002..005 y research R3: una entrada por contraparte, con los
  // roles que la habilitan y los `.read` de sus fuentes (cualquiera basta).
  test('entradas por perspectiva para organizaciones no-EcoLink', () => {
    expect(byUrl('/admin/linked-organizations/gestores')).toMatchObject({
      title: 'Gestores',
      audience: 'tenant',
      businessRoles: ['GENERATOR', 'SUBGESTOR'],
      permission: ['generator_gestor_relationships.read', 'subgestor_gestor_relationships.read'],
    })
    expect(byUrl('/admin/linked-organizations/generadores')).toMatchObject({
      title: 'Generadores',
      audience: 'tenant',
      businessRoles: ['GESTOR', 'SUBGESTOR'],
      permission: ['generator_gestor_relationships.read', 'generator_subgestor_relationships.read'],
    })
    expect(byUrl('/admin/linked-organizations/subgestores')).toMatchObject({
      title: 'Subgestores',
      audience: 'tenant',
      businessRoles: ['GENERATOR', 'GESTOR'],
      permission: ['generator_subgestor_relationships.read', 'subgestor_gestor_relationships.read'],
    })
  })

  test('"Carga Masiva de Generadores" exige rol Gestor o Subgestor (FR-008)', () => {
    expect(byUrl('/admin/generators/bulk-import')?.businessRoles).toEqual(['GESTOR', 'SUBGESTOR'])
  })

  // Spec 012b (US6, T115): "Sedes por confirmar" en Organización para
  // ADMINISTRADOR (branches.read), LOGÍSTICA (transport_schedules.update) y staff.
  test('"Sedes por confirmar" está en Organización con branches.read o transport_schedules.update', () => {
    const organization = sidebarModuleGroups.find((group) => group.code === 'ORGANIZACION')
    expect(organization?.items.find((item) => item.url === '/admin/branches/location-review')).toMatchObject({
      title: 'Sedes por confirmar',
      permission: ['branches.read', 'transport_schedules.update'],
    })
  })

  // Spec 012, FR-034: el planificador va en Logística para Administrador y
  // Logística (ambos tienen `transport_schedules.read`).
  test('"Planificador de recorridos" está en Logística con transport_schedules.read', () => {
    const logistics = sidebarModuleGroups.find((group) => group.code === 'LOGISTICA')
    expect(logistics?.items.find((item) => item.url === '/admin/collection-routes')).toMatchObject({
      title: 'Planificador de recorridos',
      permission: 'transport_schedules.read',
    })
  })

  // Spec 014 (T055, US3): el Conductor/Auxiliar ve sus recorridos asignados.
  test('"Mis recorridos" está en Logística con transport_routes.read_assigned', () => {
    const logistics = sidebarModuleGroups.find((group) => group.code === 'LOGISTICA')
    expect(logistics?.items.find((item) => item.url === '/admin/my-routes')).toMatchObject({
      title: 'Mis recorridos',
      permission: 'transport_routes.read_assigned',
    })
  })

  // Spec 013 (T087, FR-022): los manifiestos con conservación vencida, en
  // Logística y solo para el personal de EcoLink.
  test('"Manifiestos con conservación vencida" está en Logística, solo para el personal de EcoLink', () => {
    const logistics = sidebarModuleGroups.find((group) => group.code === 'LOGISTICA')
    expect(logistics?.items.find((item) => item.url === '/admin/manifest-loads/retention-expired')).toMatchObject({
      title: 'Manifiestos con conservación vencida',
      audience: 'staff',
      permission: 'manifest_loads.read',
    })
  })

  // Spec 015 (T032, T035): la planta registra el peso; Logística sigue sus descargues.
  test('"Recepciones por registrar" (planta) y "Descargues por resolver" (Logística), solo tenants', () => {
    const plant = sidebarModuleGroups.find((group) => group.code === 'OPERACIONES')?.items.find((item) => item.url === '/admin/unload-receptions')
    // Spec 029: lectura del lado de planta (`.read`) o registrar el peso (`.weigh`), cualquiera de los dos.
    expect(plant).toMatchObject({ title: 'Recepciones por registrar', permission: ['unload_receptions.read', 'unload_receptions.weigh'], audience: 'tenant' })
    const carrier = sidebarModuleGroups.find((group) => group.code === 'LOGISTICA')?.items.find((item) => item.url === '/admin/unload-receptions/carrier')
    expect(carrier).toMatchObject({ title: 'Descargues por resolver', permission: 'transport_schedules.read', audience: 'tenant' })
  })

  // Spec 015 (US5, contracts §3): la tolerancia propia, para el ADMINISTRADOR del gestor o Subgestor.
  test('"Tolerancia de descargue" en Organización, solo tenants Gestor/Subgestor con el permiso', () => {
    const item = sidebarModuleGroups.find((group) => group.code === 'ORGANIZACION')?.items.find((entry) => entry.url === '/admin/my-organization/unload-tolerance')
    expect(item).toMatchObject({
      title: 'Tolerancia de descargue',
      permission: 'organizations.update_unload_tolerance',
      audience: 'tenant',
      businessRoles: ['GESTOR', 'SUBGESTOR'],
    })
  })

  // Spec 026 (FR-013): el diseño de áreas va en Organización, junto a las sedes.
  test('spec 026 FR-013 "Áreas de almacenamiento" en Organización, para gestores y subgestores con storage_areas.read', () => {
    const items = sidebarModuleGroups.find((group) => group.code === 'ORGANIZACION')?.items ?? []
    const index = items.findIndex((entry) => entry.url === '/admin/storage-areas')
    expect(items[index]).toMatchObject({
      title: 'Áreas de almacenamiento',
      permission: 'storage_areas.read',
      businessRoles: ['GESTOR', 'SUBGESTOR'],
    })
    expect(items[index]?.audience).toBeUndefined()
    // Justo después de las entradas de sedes.
    expect(items[index - 1]?.url).toBe('/admin/branches/location-review')
  })

  // Spec 027 (T018): el inventario es operación diaria; va en Operaciones.
  test('spec 027 FR-016 "Inventario de almacenamiento" en Operaciones, para gestores y subgestores con storage_areas.read', () => {
    const item = sidebarModuleGroups.find((group) => group.code === 'OPERACIONES')?.items.find((entry) => entry.url === '/admin/storage-inventory')
    expect(item).toMatchObject({ title: 'Inventario de almacenamiento', permission: 'storage_areas.read', businessRoles: ['GESTOR', 'SUBGESTOR'] })
  })

  // Spec 020 (T044, US4, FR-020): la bandeja de distribución va en Certificados,
  // después de "Conciliación de pesos" (cadena conciliación -> distribución -> certificado).
  test('"Distribución de pesos" está en Certificados con weight_distributions.read, después de la conciliación', () => {
    const certificates = sidebarModuleGroups.find((group) => group.code === 'CERTIFICADOS')
    const urls = certificates?.items.map((item) => item.url) ?? []
    expect(certificates?.items.find((item) => item.url === '/admin/weight-distributions')).toMatchObject({
      title: 'Distribución de pesos',
      permission: 'weight_distributions.read',
    })
    expect(urls.indexOf('/admin/weight-distributions')).toBe(urls.indexOf('/admin/conciliations') + 1)
  })

  // Spec 021 (T030, US2, FR-017): la bandeja de certificados cierra la cadena,
  // después de "Distribución de pesos".
  test('"Certificados" está en Certificados con certificates.read, después de la distribución de pesos', () => {
    const certificates = sidebarModuleGroups.find((group) => group.code === 'CERTIFICADOS')
    const urls = certificates?.items.map((item) => item.url) ?? []
    expect(certificates?.items.find((item) => item.url === '/admin/certificates')).toMatchObject({
      title: 'Certificados',
      permission: 'certificates.read',
    })
    expect(urls.indexOf('/admin/certificates')).toBe(urls.indexOf('/admin/weight-distributions') + 1)
  })
  // Spec 023 (T021, FR-017, Clarification 10, research R8): la administración
  // de la bandeja va en Administración, solo para el personal de EcoLink.
  test('spec 023 FR-017 "Notificaciones" está en Administración con notifications.templates.read, solo staff', () => {
    const administration = sidebarModuleGroups.find((group) => group.code === 'ADMINISTRACION')
    expect(administration?.items.find((item) => item.url === '/admin/notification-events')).toMatchObject({
      title: 'Notificaciones',
      permission: 'notifications.templates.read',
      audience: 'staff',
    })
  })
  // Spec 024 (T012, FR-014, research R7): historial de correos, solo staff.
  test('spec 024 FR-014 "Historial de correos" está en Administración con notifications.history.read, solo staff', () => {
    const administration = sidebarModuleGroups.find((group) => group.code === 'ADMINISTRACION')
    expect(administration?.items.find((item) => item.url === '/admin/mail-history')).toMatchObject({
      title: 'Historial de correos',
      permission: 'notifications.history.read',
      audience: 'staff',
    })
  })

  // Spec 025 (T012, FR-017, FR-018): menú "Tratamientos" con Pendientes y la
  // lista, para organizaciones gestoras con `treatments.executions.read`. Se
  // habilita con el módulo OPERACIONES (no hay módulo propio en `sidebar_modules`).
  // Clarification 10: el staff de EcoLink también lo ve (solo lectura).
  test('spec 025 FR-018 grupo "Tratamientos" con "Pendientes de tratar" y "Tratamientos", para gestores y staff', () => {
    const treatments = sidebarModuleGroups.find((group) => group.code === 'TRATAMIENTOS')
    expect(treatments).toMatchObject({ label: 'Tratamientos', moduleCode: 'OPERACIONES' })
    expect(treatments?.items.map((item) => [item.title, item.url])).toEqual([
      ['Pendientes de tratar', '/admin/treatments/pending'],
      ['Tratamientos', '/admin/treatments/executions'],
    ])
    for (const item of treatments?.items ?? []) {
      expect(item).toMatchObject({ permission: 'treatments.executions.read', businessRoles: ['GESTOR'] })
      expect(item.audience).toBeUndefined()
    }
  })
})
