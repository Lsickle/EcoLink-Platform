import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, GeoServiceError, RateLimitError } from 'app/features/admin/api'
import { geoMapState, lastGeoMapProps, resetGeoMapMock } from '../../../test/mocks/GeoMapMock'
import { BranchGeolocationPanel } from './BranchGeolocationPanel'

const fetchMock = vi.fn()
const suggestMock = vi.fn()
const confirmMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchBranchGeolocation: (...args: unknown[]) => fetchMock(...args),
    suggestBranchGeolocation: (...args: unknown[]) => suggestMock(...args),
    confirmBranchGeolocation: (...args: unknown[]) => confirmMock(...args),
  }
})

vi.mock('@/features/admin/maps/GeoMap', async () => {
  const { GeoMapMock } = await import('../../../test/mocks/GeoMapMock')
  return { GeoMap: GeoMapMock }
})

function geolocation(overrides: Record<string, unknown> = {}) {
  return {
    branch_id: 140,
    address: 'Cl 80 # 70-15',
    municipality: { id: 1, name: 'Bogotá D.C.' },
    department: { id: 11, name: 'Bogotá D.C.' },
    location: { status: 'NONE', latitude: null, longitude: null },
    is_previous_location: false,
    suggested: null,
    source: null,
    confirmed: null,
    municipality_center: { latitude: 4.711, longitude: -74.0721 },
    location_version: 3,
    can_confirm: true,
    can_suggest: true,
    blocked_reason: null,
    attribution: 'Búsqueda: © colaboradores de OpenStreetMap (Nominatim)',
    ...overrides,
  }
}

function suggestion(candidates: Array<Record<string, unknown>>, precision?: string) {
  const first = candidates[0] as { latitude: number; longitude: number } | undefined
  return {
    candidates,
    location: { status: first ? 'PENDING' : 'NONE', latitude: null, longitude: null },
    suggested: first
      ? { latitude: first.latitude, longitude: first.longitude, suggested_at: '2026-11-11T14:00:00Z', status: 'FOUND', ...(precision ? { precision } : {}) }
      : { latitude: null, longitude: null, suggested_at: '2026-11-11T14:00:00Z', status: 'NOT_FOUND' },
    warnings: [],
    location_version: 4,
  }
}

const confirmedByOwner = geolocation({
  location: { status: 'CONFIRMED', latitude: 4.6915, longitude: -74.0819 },
  source: 'MANUAL',
  confirmed: { at: '2026-11-01T10:00:00Z', by: { id: 33, name: 'Ana Ruiz' }, organization: { id: 77, legal_name: 'Clínica Norte' }, by_owner: true },
  location_version: 5,
})

describe('BranchGeolocationPanel (spec 012b, US1, T056)', () => {
  beforeEach(() => {
    fetchMock.mockReset()
    suggestMock.mockReset()
    confirmMock.mockReset()
    resetGeoMapMock()
  })

  // Hallazgo navegador 012b (E), spec US1-1 "al abrir, ve un punto sugerido":
  // sin sugerencia guardada ni ubicación se pide UNA sola vez al abrir (nunca al escribir).
  test('"Sin ubicación" y sin sugerencia: al abrir pide la sugerencia una sola vez', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    suggestMock.mockResolvedValue({ data: suggestion([{ latitude: 4.6912345, longitude: -74.0823456, label: 'Calle 80, Bogotá' }]) })
    const { rerender } = render(<BranchGeolocationPanel branchId={140} />)
    await waitFor(() => expect(suggestMock).toHaveBeenCalledTimes(1))
    expect(suggestMock).toHaveBeenCalledWith(140, { expectedLocationVersion: 3 })
    await waitFor(() => expect(lastGeoMapProps().editablePoint).toEqual({ latitude: 4.6912345, longitude: -74.0823456 }))
    rerender(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(screen.getByRole('button', { name: 'simular clic en el mapa' }))
    expect(suggestMock).toHaveBeenCalledTimes(1)
    expect(screen.getByRole('button', { name: 'Sugerir punto' })).toBeEnabled()
    expect(screen.getByText('Búsqueda: © colaboradores de OpenStreetMap (Nominatim)')).toBeInTheDocument()
  })

  test('con sugerencia guardada, confirmada o sin permiso de sugerir no pide nada al abrir', async () => {
    for (const data of [
      geolocation({ location: { status: 'PENDING', latitude: null, longitude: null }, suggested: { latitude: 4.69, longitude: -74.08, suggested_at: '2026-11-11T14:00:00Z', status: 'FOUND' } }),
      geolocation({ suggested: { latitude: null, longitude: null, suggested_at: '2026-11-11T14:00:00Z', status: 'NOT_FOUND' } }),
      confirmedByOwner,
      geolocation({ can_suggest: false }),
      geolocation({ can_confirm: false }),
    ]) {
      fetchMock.mockResolvedValue({ data })
      const { unmount } = render(<BranchGeolocationPanel branchId={140} />)
      await screen.findByLabelText('Latitud')
      await act(async () => {})
      unmount()
    }
    expect(suggestMock).not.toHaveBeenCalled()
  })

  // Hallazgo navegador 012b (F): precisión aproximada del buscador.
  test('precisión MUNICIPALITY: avisa que la ubicación es aproximada; al mover el marcador desaparece', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    suggestMock.mockResolvedValue({ data: suggestion([{ latitude: 4.711, longitude: -74.0721, label: 'Bogotá', precision: 'MUNICIPALITY' }], 'MUNICIPALITY') })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(
      await screen.findByText('Ubicación aproximada: solo se encontró el municipio. Mueva el marcador al lugar exacto antes de confirmar.')
    ).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'simular arrastre' }))
    expect(screen.queryByText(/Ubicación aproximada/)).not.toBeInTheDocument()
  })

  test('precisión guardada NEIGHBOURHOOD en la sugerencia: aviso aproximado', async () => {
    fetchMock.mockResolvedValue({
      data: geolocation({
        location: { status: 'PENDING', latitude: null, longitude: null },
        suggested: { latitude: 4.69, longitude: -74.08, suggested_at: '2026-11-11T14:00:00Z', status: 'FOUND', precision: 'NEIGHBOURHOOD' },
      }),
    })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText(/Ubicación aproximada: solo se encontró el barrio\. Mueva el marcador/)).toBeInTheDocument()
  })

  test('precisión ADDRESS o sin el campo: no hay aviso', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    suggestMock.mockResolvedValue({
      data: suggestion([
        { latitude: 4.69, longitude: -74.08, label: 'Cl 80 # 70-15', precision: 'ADDRESS' },
        { latitude: 4.68, longitude: -74.07, label: 'Sin precisión' },
      ]),
    })
    render(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(await screen.findByRole('radio', { name: 'Sin precisión' }))
    expect(screen.queryByText(/Ubicación aproximada/)).not.toBeInTheDocument()
  })

  test('"Por confirmar" con el punto sugerido en el mapa', async () => {
    fetchMock.mockResolvedValue({
      data: geolocation({
        location: { status: 'PENDING', latitude: null, longitude: null },
        suggested: { latitude: 4.6912345, longitude: -74.0823456, suggested_at: '2026-11-11T14:00:00Z', status: 'FOUND' },
        location_version: 4,
      }),
    })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText('Por confirmar')).toBeInTheDocument()
    expect(lastGeoMapProps().editablePoint).toEqual({ latitude: 4.6912345, longitude: -74.0823456 })
  })

  test('"Confirmada · marcada a mano" con quién (solo dueña) y cuándo', async () => {
    fetchMock.mockResolvedValue({ data: confirmedByOwner })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText('Confirmada · marcada a mano')).toBeInTheDocument()
    expect(screen.getByText(/Ana Ruiz/)).toBeInTheDocument()
    expect(screen.getByText(/01\/11\/2026/)).toBeInTheDocument()
  })

  test('a la programadora le llega la organización, no la persona', async () => {
    fetchMock.mockResolvedValue({
      data: geolocation({
        location: { status: 'CONFIRMED', latitude: 4.6915, longitude: -74.0819 },
        source: 'SUGGESTED',
        confirmed: { at: '2026-11-01T10:00:00Z', organization: { id: 31, legal_name: 'Gestor Uno' }, by_owner: false },
      }),
    })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText('Confirmada · sugerida')).toBeInTheDocument()
    expect(screen.getByText(/Gestor Uno/)).toBeInTheDocument()
  })

  // M1 (revisión de seguridad 2026-11-10): a otra programadora no le llega
  // `confirmed.organization`, solo `by_owner`.
  test('sin organization: "Confirmada por el dueño de la sede" o "por otra organización", sin nombres', async () => {
    fetchMock.mockResolvedValue({
      data: geolocation({
        location: { status: 'CONFIRMED', latitude: 4.6915, longitude: -74.0819 },
        source: 'SUGGESTED',
        can_confirm: false,
        blocked_reason: 'LOCATION_CONFIRMED_BY_OWNER',
        confirmed: { at: '2026-11-01T10:00:00Z', by_owner: true },
      }),
    })
    const { unmount } = render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText(/Confirmada por el dueño de la sede el 01\/11\/2026/)).toBeInTheDocument()
    unmount()

    fetchMock.mockResolvedValue({
      data: geolocation({
        location: { status: 'CONFIRMED', latitude: 4.6915, longitude: -74.0819 },
        source: 'SUGGESTED',
        confirmed: { at: '2026-11-01T10:00:00Z', by_owner: false },
      }),
    })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText(/Confirmada por otra organización el 01\/11\/2026/)).toBeInTheDocument()
  })

  test('la dueña ve "dueño de la sede" con la persona y la organización', async () => {
    fetchMock.mockResolvedValue({ data: confirmedByOwner })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText(/Confirmada por el dueño de la sede \(Ana Ruiz, Clínica Norte\)/)).toBeInTheDocument()
  })

  // M3: throttle `branch-location-confirm` (429). Nada queda bloqueado.
  test('429 al confirmar: mensaje claro y se puede reintentar', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    confirmMock.mockRejectedValueOnce(new RateLimitError(40)).mockResolvedValueOnce({ data: confirmedByOwner })
    render(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(await screen.findByRole('button', { name: 'simular clic en el mapa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar ubicación' }))
    expect(await screen.findByText(/Demasiadas confirmaciones seguidas\. Espere 40 segundos/)).toBeInTheDocument()
    const button = screen.getByRole('button', { name: 'Confirmar ubicación' })
    expect(button).toBeEnabled()
    fireEvent.click(button)
    expect(await screen.findByText('Ubicación confirmada.')).toBeInTheDocument()
  })

  // M2: tope diario por organización del buscador (503 GEOCODER_QUOTA_EXCEEDED, "intente mañana").
  test('503 GEOCODER_QUOTA_EXCEEDED: intente mañana y se puede marcar a mano', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    suggestMock.mockRejectedValue(
      new GeoServiceError('Se alcanzó el tope diario de consultas de su organización a este servicio: no está disponible, intente mañana.', 'GEOCODER_QUOTA_EXCEEDED', 3600)
    )
    render(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(await screen.findByRole('button', { name: 'Sugerir punto' }))
    expect(await screen.findByText(/límite diario de consultas al buscador de direcciones\. Intente mañana/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'simular clic en el mapa' }))
    expect(screen.getByRole('button', { name: 'Confirmar ubicación' })).toBeEnabled()
  })

  test('sugerir con varios candidatos permite elegir uno', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    suggestMock.mockResolvedValue({
      data: {
        candidates: [
          { latitude: 4.6912345, longitude: -74.0823456, label: 'Calle 80, Engativá, Bogotá' },
          { latitude: 4.689, longitude: -74.079, label: 'Calle 80, Barrios Unidos, Bogotá' },
        ],
        location: { status: 'PENDING', latitude: null, longitude: null },
        suggested: { latitude: 4.6912345, longitude: -74.0823456, suggested_at: '2026-11-11T14:00:00Z', status: 'FOUND' },
        warnings: [],
        location_version: 4,
      },
    })
    render(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(await screen.findByRole('button', { name: 'Sugerir punto' }))
    expect(suggestMock).toHaveBeenCalledWith(140, { expectedLocationVersion: 3 })
    const option = await screen.findByRole('radio', { name: /Barrios Unidos/ })
    fireEvent.click(option)
    expect(lastGeoMapProps().editablePoint).toEqual({ latitude: 4.689, longitude: -74.079 })
  })

  test('arrastrar el marcador cambia el punto y se confirma ese punto', async () => {
    fetchMock.mockResolvedValue({
      data: geolocation({
        location: { status: 'PENDING', latitude: null, longitude: null },
        suggested: { latitude: 4.6912345, longitude: -74.0823456, suggested_at: '2026-11-11T14:00:00Z', status: 'FOUND' },
        location_version: 4,
      }),
    })
    confirmMock.mockResolvedValue({ data: { ...confirmedByOwner, location: { status: 'CONFIRMED', latitude: 4.7, longitude: -74.1 } } })
    const onConfirmed = vi.fn()
    render(<BranchGeolocationPanel branchId={140} onConfirmed={onConfirmed} />)
    fireEvent.click(await screen.findByRole('button', { name: 'simular arrastre' }))
    expect(screen.getByLabelText('Latitud')).toHaveValue(4.7)
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar ubicación' }))
    await waitFor(() =>
      expect(confirmMock).toHaveBeenCalledWith(140, { expectedLocationVersion: 4, latitude: 4.7, longitude: -74.1, acknowledgeWarnings: false })
    )
    await waitFor(() => expect(onConfirmed).toHaveBeenCalled())
    expect(await screen.findByText('Ubicación confirmada.')).toBeInTheDocument()
  })

  test('advertencias FR-007 en un diálogo y reenvío con acknowledge_warnings', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    const warnings = [{ code: 'FAR_FROM_MUNICIPALITY', distance_km: 63.2, message: 'El punto está a 63 km de Bogotá D.C.' }]
    confirmMock
      .mockRejectedValueOnce(
        new ApiValidationError('Revise las advertencias de la ubicación antes de confirmarla.', { location: [warnings[0]!.message] }, { location: { warnings } })
      )
      .mockResolvedValueOnce({ data: confirmedByOwner })
    render(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(await screen.findByRole('button', { name: 'simular clic en el mapa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar ubicación' }))
    const dialog = await screen.findByRole('dialog')
    expect(within(dialog).getByText('El punto está a 63 km de Bogotá D.C.')).toBeInTheDocument()
    fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar de todos modos' }))
    await waitFor(() =>
      expect(confirmMock).toHaveBeenLastCalledWith(140, { expectedLocationVersion: 3, latitude: 4.65, longitude: -74.05, acknowledgeWarnings: true })
    )
  })

  test('NOT_FOUND centra en el municipio para marcar a mano (US1-3)', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    suggestMock.mockResolvedValue({
      data: {
        candidates: [],
        location: { status: 'NONE', latitude: null, longitude: null },
        suggested: { latitude: null, longitude: null, suggested_at: '2026-11-11T14:00:00Z', status: 'NOT_FOUND' },
        warnings: [],
        location_version: 4,
      },
    })
    render(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(await screen.findByRole('button', { name: 'Sugerir punto' }))
    expect(await screen.findByText(/No se encontró la dirección/)).toBeInTheDocument()
    expect(lastGeoMapProps().center).toEqual({ latitude: 4.711, longitude: -74.0721 })
  })

  test('sin centro del municipio, centra en el defecto', async () => {
    fetchMock.mockResolvedValue({ data: geolocation({ municipality_center: null }) })
    render(<BranchGeolocationPanel branchId={140} />)
    await screen.findByText('Sin ubicación')
    expect(lastGeoMapProps().center).toEqual({ latitude: 4.711, longitude: -74.0721 })
  })

  test('503 GEOCODER_BUSY con el mensaje y la opción de marcar a mano', async () => {
    fetchMock.mockResolvedValue({ data: geolocation() })
    suggestMock.mockRejectedValue(new GeoServiceError('El buscador está ocupado.', 'GEOCODER_BUSY', 2))
    render(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(await screen.findByRole('button', { name: 'Sugerir punto' }))
    expect(await screen.findByText(/intente en unos segundos o marque el punto a mano/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'simular clic en el mapa' }))
    expect(screen.getByRole('button', { name: 'Confirmar ubicación' })).toBeEnabled()
  })

  test('blocked_reason deshabilita para la programadora', async () => {
    fetchMock.mockResolvedValue({
      data: {
        ...confirmedByOwner,
        confirmed: { at: '2026-11-01T10:00:00Z', organization: { id: 77, legal_name: 'Clínica Norte' }, by_owner: true },
        can_confirm: false,
        can_suggest: false,
        blocked_reason: 'LOCATION_CONFIRMED_BY_OWNER',
      },
    })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText(/la confirmó la organización dueña de la sede/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Confirmar ubicación' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Sugerir punto' })).not.toBeInTheDocument()
    expect(lastGeoMapProps().onEditablePointChange).toBeUndefined()
  })

  test('el 409 del dueño al confirmar deja el panel bloqueado', async () => {
    fetchMock.mockResolvedValueOnce({ data: geolocation() }).mockResolvedValueOnce({
      data: { ...confirmedByOwner, can_confirm: false, can_suggest: false, blocked_reason: 'LOCATION_CONFIRMED_BY_OWNER' },
    })
    confirmMock.mockRejectedValue(
      new ConflictError('La ubicación la confirmó la organización dueña de la sede; solo ella puede cambiarla.', { code: 'LOCATION_CONFIRMED_BY_OWNER' })
    )
    render(<BranchGeolocationPanel branchId={140} />)
    fireEvent.click(await screen.findByRole('button', { name: 'simular clic en el mapa' }))
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar ubicación' }))
    expect(await screen.findAllByText(/solo ella puede cambiarla/)).not.toHaveLength(0)
  })

  test('ubicación anterior, no vigente (P1)', async () => {
    fetchMock.mockResolvedValue({
      data: geolocation({
        location: { status: 'PENDING', latitude: 4.6901, longitude: -74.0812 },
        is_previous_location: true,
        location_version: 6,
      }),
    })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText(/Ubicación anterior, no vigente/)).toBeInTheDocument()
    expect(screen.getByText('Por confirmar')).toBeInTheDocument()
  })

  test('con el mapa caído se muestra el aviso y se puede escribir el punto', async () => {
    geoMapState.down = true
    fetchMock.mockResolvedValue({ data: geolocation() })
    confirmMock.mockResolvedValue({ data: confirmedByOwner })
    render(<BranchGeolocationPanel branchId={140} />)
    expect(await screen.findByText(/El mapa no está disponible/)).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Latitud'), { target: { value: '4.6' } })
    fireEvent.change(screen.getByLabelText('Longitud'), { target: { value: '-74.1' } })
    fireEvent.click(screen.getByRole('button', { name: 'Confirmar ubicación' }))
    await waitFor(() => expect(confirmMock).toHaveBeenCalledWith(140, expect.objectContaining({ latitude: 4.6, longitude: -74.1 })))
  })

  test('solo lectura: sin permiso de confirmar no hay acciones', async () => {
    fetchMock.mockResolvedValue({ data: { ...confirmedByOwner, can_confirm: false, can_suggest: false } })
    render(<BranchGeolocationPanel branchId={140} />)
    await screen.findByText('Confirmada · marcada a mano')
    expect(screen.queryByRole('button', { name: 'Confirmar ubicación' })).not.toBeInTheDocument()
  })
})
