import { render } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'

const setPageTitleMock = vi.fn()

vi.mock('@/components/page-title', () => ({
  SetPageTitle: ({ title }: { title: string }) => {
    setPageTitleMock(title)
    return null
  },
}))

vi.mock('@/features/admin/SubgestorGestorRelationshipsListScreen', () => ({
  SubgestorGestorRelationshipsListScreen: () => null,
}))

import AdminSubgestorGestorRelationshipsPage, { metadata } from './page'

// Spec 007, FR-019: "Gestores Externos Vinculados" (spec 006) pasa a
// "Gestores/Subgestores Vinculados" -- lista completa del personal de EcoLink.
describe('página de Gestores/Subgestores Vinculados', () => {
  test('usa el título nuevo en la metadata y en el encabezado', () => {
    render(<AdminSubgestorGestorRelationshipsPage />)

    expect(metadata.title).toBe('Gestores/Subgestores Vinculados')
    expect(setPageTitleMock).toHaveBeenCalledWith('Gestores/Subgestores Vinculados')
  })
})
