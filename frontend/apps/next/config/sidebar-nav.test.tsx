import { describe, expect, test } from 'vitest'
import { sidebarModuleGroups } from './sidebar-nav'

// Spec 006, FR-016: "Gestores Vinculados" pasa a "Gestores Externos Vinculados".
describe('sidebar-nav', () => {
  test('el vínculo Subgestor -> Gestor se llama "Gestores Externos Vinculados"', () => {
    const items = sidebarModuleGroups.flatMap((group) => group.items)
    const item = items.find((candidate) => candidate.url === '/admin/subgestor-gestor-relationships')

    expect(item?.title).toBe('Gestores Externos Vinculados')
    expect(items.some((candidate) => candidate.title === 'Gestores Vinculados')).toBe(false)
  })
})
