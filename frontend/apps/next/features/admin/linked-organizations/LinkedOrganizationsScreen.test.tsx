import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { LINK_TYPE_LABELS, LinkedOrganizationsScreen } from './LinkedOrganizationsScreen'

const listLinkedOrganizationsMock = vi.fn()
const revokeGeneratorGestorRelationshipMock = vi.fn()
const revokeGeneratorSubgestorRelationshipMock = vi.fn()
const revokeSubgestorGestorRelationshipMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    listLinkedOrganizations: (...args: unknown[]) => listLinkedOrganizationsMock(...args),
    revokeGeneratorGestorRelationship: (...args: unknown[]) => revokeGeneratorGestorRelationshipMock(...args),
    revokeGeneratorSubgestorRelationship: (...args: unknown[]) => revokeGeneratorSubgestorRelationshipMock(...args),
    revokeSubgestorGestorRelationship: (...args: unknown[]) => revokeSubgestorGestorRelationshipMock(...args),
  }
})

// Los diálogos de registro se reusan tal cual de las tres pantallas actuales
// (research R6); aquí basta con saber cuál se ofrece y que al crear recarga.
function fakeDialog(name: string) {
  return ({ onCreated }: { onCreated: () => void }) => (
    <button type="button" onClick={onCreated}>
      {`dialogo:${name}`}
    </button>
  )
}
vi.mock('../GeneratorGestorRelationshipsListScreen', () => ({
  CreateGeneratorGestorRelationshipDialog: fakeDialog('generator_gestor'),
}))
vi.mock('../GeneratorSubgestorRelationshipsListScreen', () => ({
  CreateGeneratorSubgestorRelationshipDialog: fakeDialog('generator_subgestor'),
}))
vi.mock('../SubgestorGestorRelationshipsListScreen', () => ({
  CreateSubgestorGestorRelationshipDialog: fakeDialog('subgestor_gestor'),
}))

const routerPushMock = vi.fn()
vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: routerPushMock }),
}))

type TestUser = {
  id: number
  is_platform_staff: boolean
  permissions: string[]
  organization_business_roles: string[]
  organization_primary_business_role_code: string | null
}
let currentUser: TestUser | null = null

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser }),
  useRequireAuth: () => ({ isAuthorized: true }),
}))

const ALL_PERMISSIONS = [
  'generator_gestor_relationships.read',
  'generator_gestor_relationships.create',
  'generator_gestor_relationships.revoke',
  'generator_subgestor_relationships.read',
  'generator_subgestor_relationships.create',
  'generator_subgestor_relationships.revoke',
  'subgestor_gestor_relationships.read',
  'subgestor_gestor_relationships.create',
  'subgestor_gestor_relationships.revoke',
]

function userWith(roles: string[], permissions: string[] = ALL_PERMISSIONS): TestUser {
  return {
    id: 1,
    is_platform_staff: false,
    permissions,
    organization_business_roles: roles,
    organization_primary_business_role_code: roles[0] ?? null,
  }
}

function row(overrides: Record<string, unknown> = {}) {
  return {
    source: 'generator_gestor',
    relationship_id: 42,
    link_type: 'CLIENT_AS_GESTOR',
    counterparty: { id: 11, legal_name: 'Distribuidora Ejemplo Uno S.A.S.' },
    is_active: true,
    created_at: '2026-10-01T15:00:00Z',
    can_revoke: false,
    ...overrides,
  }
}

function page(data: unknown[], overrides: Record<string, unknown> = {}) {
  return { data, current_page: 1, last_page: 1, total: data.length, per_page: 15, ...overrides }
}

afterEach(() => {
  vi.clearAllMocks()
  currentUser = null
})

describe('LinkedOrganizationsScreen (spec 007)', () => {
  beforeEach(() => {
    currentUser = userWith(['GESTOR'])
    listLinkedOrganizationsMock.mockResolvedValue(page([row()]))
  })

  test('mapa de textos del tipo de vínculo según FR-013', () => {
    expect(LINK_TYPE_LABELS).toEqual({
      GENERATOR_OF_GESTOR: 'Usted es su Generador cliente',
      SUBGESTOR_OF_GESTOR: 'Usted es su Subgestor',
      CLIENT_AS_GESTOR: 'Su Generador cliente (como Gestor)',
      CLIENT_AS_SUBGESTOR: 'Su Generador cliente (como Subgestor)',
      GENERATOR_OF_SUBGESTOR: 'Usted es su Generador cliente',
      SUBGESTOR_FOR_GESTOR: 'Trabaja con usted (usted es su Gestor)',
    })
  })

  test('pide la perspectiva y muestra columnas, contraparte, tipo de vínculo y estado (FR-013)', async () => {
    render(<LinkedOrganizationsScreen counterparty="generadores" />)

    expect(await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')).toBeInTheDocument()
    expect(listLinkedOrganizationsMock).toHaveBeenCalledWith({
      counterparty: 'generadores',
      active_only: false,
      page: 1,
      per_page: 15,
    })
    for (const header of ['Organización', 'Tipo de vínculo', 'Fecha de Registro', 'Estado', 'Acciones']) {
      expect(screen.getByRole('columnheader', { name: header })).toBeInTheDocument()
    }
    expect(screen.getByText('Su Generador cliente (como Gestor)')).toBeInTheDocument()
    expect(screen.getByText('Vigente')).toBeInTheDocument()
  })

  test('estado vacío', async () => {
    listLinkedOrganizationsMock.mockResolvedValue(page([]))
    render(<LinkedOrganizationsScreen counterparty="subgestores" />)

    expect(await screen.findByText('No hay organizaciones vinculadas todavía.')).toBeInTheDocument()
  })

  test('si la API falla (p. ej. 403) muestra el mensaje en vez de quedarse cargando', async () => {
    listLinkedOrganizationsMock.mockRejectedValue(new Error('This action is unauthorized.'))
    render(<LinkedOrganizationsScreen counterparty="gestores" />)

    expect(await screen.findByRole('alert')).toHaveTextContent('This action is unauthorized.')
    expect(screen.queryByText('No hay organizaciones vinculadas todavía.')).not.toBeInTheDocument()
  })

  test('paginación: "Siguiente" pide la página 2', async () => {
    listLinkedOrganizationsMock.mockResolvedValue(page([row()], { last_page: 2, total: 16 }))
    render(<LinkedOrganizationsScreen counterparty="generadores" />)
    await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

    fireEvent.click(screen.getByRole('button', { name: 'Siguiente' }))

    await waitFor(() =>
      expect(listLinkedOrganizationsMock).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 }))
    )
  })

  test('filtro "Solo vigentes" pide active_only y vuelve a la página 1', async () => {
    listLinkedOrganizationsMock.mockResolvedValue(page([row()], { last_page: 2, total: 16 }))
    render(<LinkedOrganizationsScreen counterparty="generadores" />)
    await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')
    fireEvent.click(screen.getByRole('button', { name: 'Siguiente' }))
    await waitFor(() => expect(listLinkedOrganizationsMock).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2 })))

    fireEvent.click(screen.getByRole('checkbox', { name: 'Solo vigentes' }))

    await waitFor(() =>
      expect(listLinkedOrganizationsMock).toHaveBeenLastCalledWith(
        expect.objectContaining({ active_only: true, page: 1 })
      )
    )
  })

  test('"Revocar" solo en las filas con can_revoke y vigentes (FR-017)', async () => {
    listLinkedOrganizationsMock.mockResolvedValue(
      page([
        row({ relationship_id: 1, counterparty: { id: 1, legal_name: 'Revocable S.A.S.' }, can_revoke: true }),
        row({ relationship_id: 2, counterparty: { id: 2, legal_name: 'Ajena S.A.S.' }, can_revoke: false }),
        row({
          relationship_id: 3,
          counterparty: { id: 3, legal_name: 'Ya Revocada S.A.S.' },
          can_revoke: true,
          is_active: false,
        }),
      ])
    )
    render(<LinkedOrganizationsScreen counterparty="generadores" />)

    const revocableRow = (await screen.findByText('Revocable S.A.S.')).closest('tr')!
    expect(within(revocableRow).getByRole('button', { name: 'Revocar' })).toBeInTheDocument()
    expect(within(screen.getByText('Ajena S.A.S.').closest('tr')!).queryByRole('button', { name: 'Revocar' })).toBeNull()
    const revokedRow = screen.getByText('Ya Revocada S.A.S.').closest('tr')!
    expect(within(revokedRow).queryByRole('button', { name: 'Revocar' })).toBeNull()
    expect(within(revokedRow).getByText('Revocado')).toBeInTheDocument()
  })

  test.each([
    ['generator_gestor', revokeGeneratorGestorRelationshipMock],
    ['generator_subgestor', revokeGeneratorSubgestorRelationshipMock],
    ['subgestor_gestor', revokeSubgestorGestorRelationshipMock],
  ])('revocar con confirmación llama al revoke de la fuente %s y recarga', async (source, revokeMock) => {
    revokeMock.mockResolvedValue({})
    listLinkedOrganizationsMock.mockResolvedValue(page([row({ source, relationship_id: 77, can_revoke: true })]))
    render(<LinkedOrganizationsScreen counterparty="generadores" />)
    await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

    fireEvent.click(screen.getByRole('button', { name: 'Revocar' }))
    expect(await screen.findByText(/¿Seguro que quieres revocar el vínculo con Distribuidora Ejemplo Uno S\.A\.S\.\?/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar revocación' }))

    await waitFor(() => expect(revokeMock).toHaveBeenCalledWith(77))
    await waitFor(() => expect(listLinkedOrganizationsMock).toHaveBeenCalledTimes(2))
  })

  test('si revocar falla, muestra el error', async () => {
    revokeGeneratorGestorRelationshipMock.mockRejectedValue(new Error('No autorizado.'))
    listLinkedOrganizationsMock.mockResolvedValue(page([row({ can_revoke: true })]))
    render(<LinkedOrganizationsScreen counterparty="generadores" />)
    await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

    fireEvent.click(screen.getByRole('button', { name: 'Revocar' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Confirmar revocación' }))

    expect(await screen.findByText('No autorizado.')).toBeInTheDocument()
  })

  // Igual que hoy en las listas Generador↔Gestor y Generador↔Subgestor (rama
  // no-staff): el proveedor llega al detalle acotado de su Generador cliente.
  test('"Ver detalles" en Generadores, solo en filas vigentes de clientes, lleva a /admin/generators/{id}', async () => {
    currentUser = userWith(['GESTOR', 'SUBGESTOR'])
    listLinkedOrganizationsMock.mockResolvedValue(
      page([
        row({ relationship_id: 1, counterparty: { id: 11, legal_name: 'Cliente Gestor S.A.S.' } }),
        row({
          source: 'generator_subgestor',
          relationship_id: 2,
          link_type: 'CLIENT_AS_SUBGESTOR',
          counterparty: { id: 12, legal_name: 'Cliente Subgestor S.A.S.' },
        }),
        row({ relationship_id: 3, counterparty: { id: 13, legal_name: 'Cliente Revocado S.A.S.' }, is_active: false }),
      ])
    )
    render(<LinkedOrganizationsScreen counterparty="generadores" />)

    const gestorRow = (await screen.findByText('Cliente Gestor S.A.S.')).closest('tr')!
    const subgestorRow = screen.getByText('Cliente Subgestor S.A.S.').closest('tr')!
    const revokedRow = screen.getByText('Cliente Revocado S.A.S.').closest('tr')!
    expect(within(revokedRow).queryByRole('button', { name: 'Ver detalles' })).toBeNull()

    fireEvent.click(within(gestorRow).getByRole('button', { name: 'Ver detalles' }))
    expect(routerPushMock).toHaveBeenLastCalledWith('/admin/generators/11')
    fireEvent.click(within(subgestorRow).getByRole('button', { name: 'Ver detalles' }))
    expect(routerPushMock).toHaveBeenLastCalledWith('/admin/generators/12')
  })

  test.each([
    ['gestores', 'GENERATOR_OF_GESTOR'],
    ['subgestores', 'SUBGESTOR_FOR_GESTOR'],
  ] as const)('sin "Ver detalles" en la perspectiva %s', async (counterparty, linkType) => {
    listLinkedOrganizationsMock.mockResolvedValue(page([row({ link_type: linkType })]))
    render(<LinkedOrganizationsScreen counterparty={counterparty} />)
    await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

    expect(screen.queryByRole('button', { name: 'Ver detalles' })).not.toBeInTheDocument()
  })

  // T017 (US1-5): el Generador es cliente; no registra ni revoca.
  describe('Generador puro', () => {
    beforeEach(() => {
      currentUser = userWith(['GENERATOR'])
    })

    test('en Gestores: sin botón de registrar y con "Usted es su Generador cliente"', async () => {
      listLinkedOrganizationsMock.mockResolvedValue(page([row({ link_type: 'GENERATOR_OF_GESTOR' })]))
      render(<LinkedOrganizationsScreen counterparty="gestores" />)

      expect(await screen.findByText('Usted es su Generador cliente')).toBeInTheDocument()
      expect(screen.queryByText(/^dialogo:/)).not.toBeInTheDocument()
      expect(screen.queryByLabelText('Registrar como')).not.toBeInTheDocument()
    })

    test('en Subgestores: sin botón de registrar', async () => {
      listLinkedOrganizationsMock.mockResolvedValue(
        page([row({ source: 'generator_subgestor', link_type: 'GENERATOR_OF_SUBGESTOR' })])
      )
      render(<LinkedOrganizationsScreen counterparty="subgestores" />)

      expect(await screen.findByText('Usted es su Generador cliente')).toBeInTheDocument()
      expect(screen.queryByText(/^dialogo:/)).not.toBeInTheDocument()
    })
  })

  // T019 (US2-4, US2-6).
  describe('Gestor puro', () => {
    test('en Generadores ofrece el diálogo Generador↔Gestor y recarga al crear', async () => {
      currentUser = userWith(['GESTOR'])
      render(<LinkedOrganizationsScreen counterparty="generadores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      expect(screen.queryByText('dialogo:generator_subgestor')).not.toBeInTheDocument()
      fireEvent.click(screen.getByText('dialogo:generator_gestor'))

      await waitFor(() => expect(listLinkedOrganizationsMock).toHaveBeenCalledTimes(2))
    })

    test('sin generator_gestor_relationships.create no hay botón de registrar', async () => {
      currentUser = userWith(
        ['GESTOR'],
        ALL_PERMISSIONS.filter((code) => code !== 'generator_gestor_relationships.create')
      )
      render(<LinkedOrganizationsScreen counterparty="generadores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      expect(screen.queryByText(/^dialogo:/)).not.toBeInTheDocument()
    })

    test('en Subgestores no hay botón de registrar', async () => {
      currentUser = userWith(['GESTOR'])
      render(<LinkedOrganizationsScreen counterparty="subgestores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      expect(screen.queryByText(/^dialogo:/)).not.toBeInTheDocument()
    })

    test('en Gestores no hay botón de registrar (solo un Subgestor vincula Gestores)', async () => {
      currentUser = userWith(['GESTOR'])
      render(<LinkedOrganizationsScreen counterparty="gestores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      expect(screen.queryByText(/^dialogo:/)).not.toBeInTheDocument()
    })
  })

  // T021 (US3-2, US3-3, FR-014).
  describe('Subgestor puro', () => {
    beforeEach(() => {
      currentUser = userWith(['SUBGESTOR'])
    })

    test('en Generadores ofrece el diálogo Generador↔Subgestor', async () => {
      render(<LinkedOrganizationsScreen counterparty="generadores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      expect(screen.getByText('dialogo:generator_subgestor')).toBeInTheDocument()
      expect(screen.queryByText('dialogo:generator_gestor')).not.toBeInTheDocument()
      expect(screen.queryByLabelText('Registrar como')).not.toBeInTheDocument()
    })

    test('en Gestores ofrece "Vincular Gestor" y marca los externos', async () => {
      listLinkedOrganizationsMock.mockResolvedValue(
        page([
          row({
            source: 'subgestor_gestor',
            link_type: 'SUBGESTOR_OF_GESTOR',
            counterparty: { id: 20, legal_name: 'Tratamientos del Caribe S.A.S.', is_reference_gestor: true },
          }),
          row({
            source: 'subgestor_gestor',
            relationship_id: 8,
            link_type: 'SUBGESTOR_OF_GESTOR',
            counterparty: { id: 21, legal_name: 'Gestor en Plataforma S.A.S.', is_reference_gestor: false },
          }),
        ])
      )
      render(<LinkedOrganizationsScreen counterparty="gestores" />)

      const externalRow = (await screen.findByText('Tratamientos del Caribe S.A.S.')).closest('tr')!
      expect(within(externalRow).getByText('Externo')).toBeInTheDocument()
      expect(within(screen.getByText('Gestor en Plataforma S.A.S.').closest('tr')!).queryByText('Externo')).toBeNull()
      expect(screen.getByText('dialogo:subgestor_gestor')).toBeInTheDocument()
    })

    test('sin subgestor_gestor_relationships.create no ofrece "Vincular Gestor"', async () => {
      currentUser = userWith(
        ['SUBGESTOR'],
        ALL_PERMISSIONS.filter((code) => code !== 'subgestor_gestor_relationships.create')
      )
      render(<LinkedOrganizationsScreen counterparty="gestores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      expect(screen.queryByText(/^dialogo:/)).not.toBeInTheDocument()
    })

    test('en Subgestores nunca hay botón de registrar', async () => {
      render(<LinkedOrganizationsScreen counterparty="subgestores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      expect(screen.queryByText(/^dialogo:/)).not.toBeInTheDocument()
    })
  })

  // T024 (FR-018, US4-5).
  describe('Gestor y Subgestor a la vez', () => {
    test('en Generadores pide elegir "Registrar como" antes de abrir el diálogo del rol elegido', async () => {
      currentUser = userWith(['GESTOR', 'SUBGESTOR'])
      render(<LinkedOrganizationsScreen counterparty="generadores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      const select = screen.getByLabelText('Registrar como')
      expect(screen.queryByText(/^dialogo:/)).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: '+ Registrar Generador Cliente' })).toBeDisabled()

      fireEvent.change(select, { target: { value: 'subgestor' } })
      expect(screen.getByText('dialogo:generator_subgestor')).toBeInTheDocument()
      expect(screen.queryByText('dialogo:generator_gestor')).not.toBeInTheDocument()

      fireEvent.change(select, { target: { value: 'gestor' } })
      expect(screen.getByText('dialogo:generator_gestor')).toBeInTheDocument()
      expect(screen.queryByText('dialogo:generator_subgestor')).not.toBeInTheDocument()
    })

    test('con un solo permiso .create no pide elegir: usa el rol que puede', async () => {
      currentUser = userWith(
        ['GESTOR', 'SUBGESTOR'],
        ALL_PERMISSIONS.filter((code) => code !== 'generator_gestor_relationships.create')
      )
      render(<LinkedOrganizationsScreen counterparty="generadores" />)
      await screen.findByText('Distribuidora Ejemplo Uno S.A.S.')

      expect(screen.queryByLabelText('Registrar como')).not.toBeInTheDocument()
      expect(screen.getByText('dialogo:generator_subgestor')).toBeInTheDocument()
    })
  })
})
