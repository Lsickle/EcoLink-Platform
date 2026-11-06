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

// Spec 006, FR-016: "Gestores Vinculados" pasa a "Gestores Externos Vinculados".
describe('página de Gestores Externos Vinculados', () => {
  test('usa el título nuevo en la metadata y en el encabezado', () => {
    render(<AdminSubgestorGestorRelationshipsPage />)

    expect(metadata.title).toBe('Gestores Externos Vinculados')
    expect(setPageTitleMock).toHaveBeenCalledWith('Gestores Externos Vinculados')
  })
})
