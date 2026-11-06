import { render, screen } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'

const setPageTitleMock = vi.fn()
const replaceMock = vi.fn()

vi.mock('@/components/page-title', () => ({
  SetPageTitle: ({ title }: { title: string }) => {
    setPageTitleMock(title)
    return null
  },
}))

// La tabla real tiene sus propios tests; aquí basta un marcador.
vi.mock('@/features/admin/SubgestorGestorRelationshipsListScreen', () => ({
  SubgestorGestorRelationshipsListScreen: () => <table aria-label="lista completa" />,
}))

vi.mock('next/navigation', () => ({
  useRouter: () => ({ replace: replaceMock, push: vi.fn() }),
}))

type TestUser = { is_platform_staff: boolean; organization_business_roles: string[] }
let currentUser: TestUser | null = null
let isLoading = false

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading }),
  useRequireAuth: () => ({ user: currentUser, isLoading, isAuthorized: !isLoading && currentUser !== null }),
}))

import AdminSubgestorGestorRelationshipsPage, { metadata } from './page'

afterEach(() => {
  vi.clearAllMocks()
  currentUser = null
  isLoading = false
})

describe('página "Gestores/Subgestores Vinculados"', () => {
  // Spec 007, FR-019: antes "Gestores Externos Vinculados" (spec 006).
  test('usa su título en la metadata y en el encabezado', () => {
    currentUser = { is_platform_staff: true, organization_business_roles: [] }
    render(<AdminSubgestorGestorRelationshipsPage />)

    expect(metadata.title).toBe('Gestores/Subgestores Vinculados')
    expect(setPageTitleMock).toHaveBeenCalledWith('Gestores/Subgestores Vinculados')
  })

  // Decisión del usuario (post spec 007): lista completa solo para staff.
  test('el personal de EcoLink ve la lista completa', () => {
    currentUser = { is_platform_staff: true, organization_business_roles: [] }
    render(<AdminSubgestorGestorRelationshipsPage />)

    expect(screen.getByRole('table', { name: 'lista completa' })).toBeInTheDocument()
    expect(replaceMock).not.toHaveBeenCalled()
  })

  test('un no-staff es redirigido a su perspectiva y no ve la tabla', () => {
    currentUser = { is_platform_staff: false, organization_business_roles: ['GESTOR'] }
    render(<AdminSubgestorGestorRelationshipsPage />)

    expect(screen.queryByRole('table', { name: 'lista completa' })).not.toBeInTheDocument()
    expect(replaceMock).toHaveBeenCalledWith('/admin/linked-organizations/subgestores')
  })

  test('un no-staff sin rol que aplique va al inicio', () => {
    currentUser = { is_platform_staff: false, organization_business_roles: ['TRANSPORTER'] }
    render(<AdminSubgestorGestorRelationshipsPage />)

    expect(screen.queryByRole('table', { name: 'lista completa' })).not.toBeInTheDocument()
    expect(replaceMock).toHaveBeenCalledWith('/')
  })

  test('mientras se resuelve la sesión no muestra la tabla ni redirige', () => {
    isLoading = true
    render(<AdminSubgestorGestorRelationshipsPage />)

    expect(screen.queryByRole('table', { name: 'lista completa' })).not.toBeInTheDocument()
    expect(replaceMock).not.toHaveBeenCalled()
  })
})
