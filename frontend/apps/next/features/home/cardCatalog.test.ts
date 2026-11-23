import { describe, expect, test } from 'vitest'
import { HOME_CARD_CATALOG, type HomeCardCatalogEntry } from 'app/features/home/cardCatalog'
import { findPageModule } from '@/components/page-module'

// Spec 017 (T008, FR-003): una tarjeta solo la ve quien puede abrir la vista a
// la que lleva. El catálogo del backend (copiado en `cardCatalog.ts`) declara
// el permiso de cada tarjeta; aquí se compara con el del ítem del menú que
// abre su `href` (mismo criterio de ítem activo que el sidebar).
const asSet = (permission: string | string[] | undefined) =>
  Array.from(new Set(permission === undefined ? [] : Array.isArray(permission) ? permission : [permission])).sort()


function menuItemOf(entry: HomeCardCatalogEntry) {
  const pageModule = findPageModule(entry.exampleHref)
  if (!pageModule) throw new Error(`Ningún ítem del menú abre ${entry.exampleHref}`)
  return pageModule
}

describe('catálogo de tarjetas de Inicio alineado con el menú (spec 017 T008)', () => {
  test('cada clave del catálogo (data-model) aparece una sola vez', () => {
    const keys = HOME_CARD_CATALOG.map((entry) => entry.key)
    expect(new Set(keys).size).toBe(keys.length)
    expect(keys).toEqual([
      'routes_today',
      'to_schedule',
      'unloads_to_resolve',
      'my_routes_today',
      'own_branches_to_confirm',
      'client_branches_to_confirm',
      'load_requests_awaiting',
      'unload_requests_awaiting',
      'load_requests_in_progress',
      'unload_requests_in_progress',
      'receptions_today',
      'evaluations_awaiting',
      'evaluations_waiting',
      'receptions_to_register',
      'conciliations_pending',
      'invitation_requests',
      'organizations_to_review',
      'retention_expired',
    ])
  })

  test.each(HOME_CARD_CATALOG.map((entry) => [entry.key, entry] as const))(
    '%s: el ítem del menú de su href pide el mismo permiso',
    (_key, entry) => {
      // Quien ve la tarjeta puede abrir la vista: sus permisos (OR) están entre
      // los del ítem del menú. Aclaración 25: las dos tarjetas de sedes piden
      // cada una el permiso de su pestaña.
      const menuPermissions = asSet(menuItemOf(entry).item.permission)
      expect(menuPermissions).toEqual(expect.arrayContaining(asSet(entry.permission)))
      expect(asSet(entry.permission).length > 0).toBe(menuPermissions.length > 0)
    }
  )

  test.each(HOME_CARD_CATALOG.map((entry) => [entry.key, entry] as const))(
    '%s: su audiencia no es más amplia que la del ítem del menú',
    (_key, entry) => {
      const { item, sectionKey } = menuItemOf(entry)
      const itemAudience = sectionKey === 'PLATAFORMA' ? 'staff' : item.audience
      if (itemAudience) expect(entry.audience).toBe(itemAudience)
    }
  )

  test.each(HOME_CARD_CATALOG.filter((entry) => entry.module !== 'PLATAFORMA').map((entry) => [entry.key, entry] as const))(
    '%s: su módulo es el grupo del menú de su href',
    (_key, entry) => {
      expect(menuItemOf(entry).sectionKey).toBe(entry.module)
    }
  )

  // Spec 017 (aclaraciones 15–16, `evaluations_waiting`): los href definitivos.
  test.each([
    ['load_requests_in_progress', '/admin/service-requests?status=in_progress&own=1'],
    ['unload_requests_in_progress', '/admin/unload-requests?status=in_progress&own=1'],
    ['evaluations_waiting', '/admin/treatment-approvals?technical_status=PENDING&perspective=owner'],
    ['receptions_today', '/admin/unload-requests/agenda?date=2026-11-17&branch=27'],
    ['own_branches_to_confirm', '/admin/branches/location-review?scope=own'],
    ['client_branches_to_confirm', '/admin/branches/location-review?scope=schedulable'],
  ])('%s enlaza con %s', (key, href) => {
    expect(HOME_CARD_CATALOG.find((entry) => entry.key === key)?.exampleHref).toBe(href)
  })

  // Aclaración 25: cada tarjeta de sedes pide el permiso de su pestaña.
  test('las dos tarjetas de sedes piden el permiso de su pestaña', () => {
    expect(HOME_CARD_CATALOG.find((entry) => entry.key === 'own_branches_to_confirm')?.permission).toEqual(['branches.read'])
    expect(HOME_CARD_CATALOG.find((entry) => entry.key === 'client_branches_to_confirm')?.permission).toEqual(['transport_schedules.update'])
  })

  // Spec 019 (T024, research R9, FR-023): tarjeta nueva de conciliaciones y
  // "Descargues por resolver" sin el desglose de 30 días.
  test('conciliations_pending: módulo Certificados, sus dos desgloses y enlace a la bandeja', () => {
    const entry = HOME_CARD_CATALOG.find((candidate) => candidate.key === 'conciliations_pending')
    expect(entry).toMatchObject({
      module: 'CERTIFICADOS',
      label: 'Conciliaciones de peso',
      permission: ['conciliations.read'],
      audience: 'tenant',
      exampleHref: '/admin/conciliations?tab=awaiting_me',
    })
    // FR-023: cada contador enlaza a su pestaña.
    expect(entry?.breakdown).toEqual([
      { key: 'awaiting_me', label: 'Esperan tu respuesta', href: '/admin/conciliations?tab=awaiting_me' },
      { key: 'to_conciliate', label: 'Por conciliar', href: '/admin/conciliations?tab=to_conciliate' },
    ])
  })

  test('unloads_to_resolve ya no tiene el desglose de conciliación de 30 días', () => {
    const entry = HOME_CARD_CATALOG.find((candidate) => candidate.key === 'unloads_to_resolve')
    expect(entry?.breakdown).toEqual([{ key: 'pending_unload', label: 'Remanentes por descargar' }])
    expect(entry?.exampleHref).not.toContain('since=30d')
  })
})
