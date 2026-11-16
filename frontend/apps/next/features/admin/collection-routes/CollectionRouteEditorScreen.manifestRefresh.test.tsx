import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { CollectionRouteEditorScreen } from './CollectionRouteEditorScreen'

// Spec 013 (prueba en navegador): tras firmar y cerrar el diálogo, la tarjeta
// de la parada seguía en "Generado" con "Firmar manifiesto" hasta recargar.

const fetchRouteMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchCollectionRoute: (...args: unknown[]) => fetchRouteMock(...args),
    fetchCollectionRouteResources: () => Promise.resolve({ data: { vehicles: [], drivers: [], assistants: [], start_branches: [] } }),
    fetchCollectionRouteUnloadBranches: () => Promise.resolve({ data: [] }),
  }
})

vi.mock('next/navigation', () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }) }))
vi.mock('./PendingCollectionsPanel', () => ({ PendingCollectionsPanel: () => null }))
vi.mock('./RouteMapPanel', () => ({ RouteMapPanel: () => null }))

// El diálogo real se prueba aparte: aquí solo "firma" y "cierra".
vi.mock('../manifest-loads/ManifestSigningDialog', () => ({
  ManifestSigningDialog: (props: { manifestLoadId: number; onSigned?: (manifest: unknown) => void; onClose: () => void }) => (
    <div data-testid="manifest-signing-dialog">
      <button
        type="button"
        onClick={() =>
          props.onSigned?.({
            id: props.manifestLoadId,
            manifest_number: 'MAN-2026-000123',
            status: { code: 'SIGNED', name: 'Firmado' },
            signatures: [{ role: 'GENERATOR_REPRESENTATIVE' }, { role: 'DRIVER' }],
            transport_route_stop_id: 901,
          })
        }
      >
        Simular firma
      </button>
      <button type="button" onClick={props.onClose}>
        Cerrar
      </button>
    </div>
  ),
}))

const currentUser = {
  id: 1,
  is_platform_staff: false,
  tenant_organization_id: 31,
  permissions: ['transport_schedules.read', 'transport_schedules.update', 'manifest_loads.read', 'manifest_loads.sign'],
}

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

function route(manifestStatus: { code: string; name: string }, version = 6) {
  return {
    id: 51,
    route_code: 'RUTA-31-AB12CD34',
    version,
    read_only: false,
    view: 'full',
    status: { code: 'EJEC', name: 'En ejecución' },
    route_date: '2026-11-12',
    departure_at: '2026-11-12T12:00:00Z',
    planned_end_at: null,
    vehicle: { id: 4, plate_number: 'TSX123', capacity_kg: 1000, capacity_m3: 10, is_assignable: true },
    driver: { id: 8, person: { full_name: 'Luis Pérez', document_type: 'CC', document_number: '1' } },
    assistant: null,
    start_branch: { id: 20, name: 'Base Fontibón' },
    observations: null,
    return_leg_km: null,
    total_km: 30,
    km_is_partial: true,
    is_exclusive: false,
    stops: [
      {
        id: 901,
        stop_sequence: 1,
        stop_type: 'PICKUP',
        execution_status: 'COLLECTED',
        leg_km: 12.5,
        transport_schedule_id: 3301,
        service_request: { id: 812, request_code: 'SOL-2026-0812', flow_type: 'DIRECT', is_exclusive_service: false },
        generator: { id: 77, legal_name: 'Clínica Norte' },
        branch: { id: 140, name: 'Sede Calle 80', address: null, locality: null },
        pickup_window_start: null,
        pickup_window_end: null,
        unload_stop_id: 905,
        items: [],
        missing_weight: false,
        missing_volume: false,
        not_collected_reason: null,
        manifest_load: { id: 77, manifest_number: 'MAN-2026-000123', status: manifestStatus, signatures_done: manifestStatus.code === 'SIGNED' ? 2 : 0 },
        can_generate_manifest: false,
      },
      {
        id: 905,
        stop_sequence: 2,
        stop_type: 'UNLOAD',
        execution_status: 'PENDING',
        leg_km: 17.5,
        unload_branch: { id: 55, name: 'Planta Mosquera', organization_id: 31 },
        planned_arrival_at: null,
        unload_request: null,
      },
    ],
    warnings: [],
  }
}

const GENERATED = { code: 'GENERATED', name: 'Generado' }
const SIGNED = { code: 'SIGNED', name: 'Firmado' }

function pickupRow() {
  return screen.getAllByRole('listitem').find((item) => item.getAttribute('data-stop-key')?.startsWith('pickup'))!
}

describe('CollectionRouteEditorScreen: tarjeta al cerrar la firma (spec 013)', () => {
  beforeEach(() => vi.clearAllMocks())

  test('la firma actualiza la tarjeta en el acto, sin esperar la recarga', async () => {
    fetchRouteMock.mockResolvedValueOnce({ collection_route: route(GENERATED) })
    render(<CollectionRouteEditorScreen routeId="51" />)
    await screen.findByText('RUTA-31-AB12CD34')

    fireEvent.click(within(pickupRow()).getByRole('button', { name: 'Firmar manifiesto' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Simular firma' }))

    expect(within(pickupRow()).getByText('Firmado')).toBeInTheDocument()
    expect(within(pickupRow()).queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
  })

  test('al cerrar recarga y una respuesta vieja que llega tarde no pisa la nueva', async () => {
    fetchRouteMock.mockResolvedValueOnce({ collection_route: route(GENERATED) })
    render(<CollectionRouteEditorScreen routeId="51" />)
    await screen.findByText('RUTA-31-AB12CD34')

    let resolveFirst: (value: unknown) => void = () => {}
    let resolveSecond: (value: unknown) => void = () => {}
    fetchRouteMock
      .mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)))
      .mockImplementationOnce(() => new Promise((resolve) => (resolveSecond = resolve)))

    // Dos cierres seguidos: dos recargas en vuelo.
    fireEvent.click(within(pickupRow()).getByRole('button', { name: 'Firmar manifiesto' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Cerrar' }))
    fireEvent.click(within(pickupRow()).getByRole('button', { name: 'Firmar manifiesto' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Cerrar' }))
    await waitFor(() => expect(fetchRouteMock).toHaveBeenCalledTimes(3))

    await act(async () => resolveSecond({ collection_route: route(SIGNED, 7) }))
    await act(async () => resolveFirst({ collection_route: route(GENERATED, 6) }))

    expect(within(pickupRow()).getByText('Firmado')).toBeInTheDocument()
    expect(within(pickupRow()).queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
  })
})
