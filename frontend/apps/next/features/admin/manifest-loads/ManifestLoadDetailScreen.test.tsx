import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ManifestLoadDetailScreen } from './ManifestLoadDetailScreen'
import { manifestDetail, signature, signedManifest } from './manifestTestFixtures'

const fetchManifestLoadMock = vi.fn()
const generateManifestLoadMock = vi.fn()
const startManifestLoadTransitMock = vi.fn()
const cancelManifestLoadMock = vi.fn()
const downloadPdfMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    fetchManifestLoad: (...args: unknown[]) => fetchManifestLoadMock(...args),
    generateManifestLoad: (...args: unknown[]) => generateManifestLoadMock(...args),
    startManifestLoadTransit: (...args: unknown[]) => startManifestLoadTransitMock(...args),
    cancelManifestLoad: (...args: unknown[]) => cancelManifestLoadMock(...args),
    downloadManifestLoadPdf: (...args: unknown[]) => downloadPdfMock(...args),
  }
})

// jsdom no tiene canvas (research R10).
vi.mock('signature_pad', () => ({
  default: class {
    clear() {}
    isEmpty() {
      return true
    }
    toDataURL() {
      return ''
    }
    off() {}
    addEventListener() {}
    removeEventListener() {}
  },
}))

let currentUser: { id: number; is_platform_staff: boolean; permissions: string[]; tenant_organization_id: number } | null = null

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ user: currentUser, isLoading: false, refresh: vi.fn(), logout: vi.fn() }),
  useRequireAuth: () => ({ isAuthorized: true, user: currentUser, isLoading: false }),
}))

// carrier.id = 31 (transportador), generator.id = 77 (Generador).
const carrierUser = (permissions: string[] = []) => ({
  id: 1,
  is_platform_staff: false,
  permissions: ['manifest_loads.read', ...permissions],
  tenant_organization_id: 31,
})
const generatorUser = () => ({ id: 2, is_platform_staff: false, permissions: ['manifest_loads.read', 'manifest_loads.sign'], tenant_organization_id: 77 })

async function renderDetail(manifest = manifestDetail()) {
  fetchManifestLoadMock.mockResolvedValue({ manifest_load: manifest })
  render(<ManifestLoadDetailScreen manifestLoadId={77} />)
  await screen.findByText('MAN-2026-000123')
}

describe('ManifestLoadDetailScreen (T080)', () => {
  beforeEach(() => {
    currentUser = carrierUser()
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  test('datos del presenter: Generador, sede, transportador, placa, conductor y residuos', async () => {
    await renderDetail(signedManifest())
    const header = screen.getByText('MAN-2026-000123').parentElement as HTMLElement
    expect(within(header).getByText('Firmado')).toBeInTheDocument()
    expect(screen.getByText('Clínica Norte')).toBeInTheDocument()
    expect(screen.getByText(/Sede Calle 80/)).toBeInTheDocument()
    expect(screen.getByText('TSX123')).toBeInTheDocument()
    expect(screen.getByText(/Pedro Gómez · CC 1012345/)).toBeInTheDocument()
    const row = screen.getByText('Biosanitarios').closest('tr') as HTMLElement
    expect(within(row).getByText('120 KG')).toBeInTheDocument()
    expect(screen.getByText('Planta Mosquera · Km 3 vía Mosquera')).toBeInTheDocument()
  })

  test('fuera del flujo directo muestra lo que entrega el presenter, sin reconstruir la planta (D9/D10)', async () => {
    currentUser = generatorUser()
    await renderDetail(signedManifest({ destination_plant: null, flow: { plant_masked: true } }))
    expect(screen.getByText('Asignada por el transportador')).toBeInTheDocument()
    expect(screen.queryByText(/Planta Mosquera/)).not.toBeInTheDocument()
  })

  test('tarjeta de firmas: nombre, documento, "no registrado como contacto", hora del servidor y quién la registró', async () => {
    await renderDetail(signedManifest())
    const card = screen.getByRole('region', { name: 'Firmas' })
    const representative = within(card).getByText('Ana Ruiz').closest('li') as HTMLElement
    expect(within(representative).getByText('Encargado del Generador')).toBeInTheDocument()
    expect(within(representative).getByText('CC 52123456')).toBeInTheDocument()
    expect(within(representative).getByText('No registrado como contacto')).toBeInTheDocument()
    expect(within(representative).getByText(/12\/11\/2026, 10:24/)).toBeInTheDocument()
    expect(within(representative).getByText('Registrada en sitio por Logística S')).toBeInTheDocument()
    expect(within(representative).queryByText(/Firma remota/)).not.toBeInTheDocument()
    expect(within(within(card).getByText('Pedro Gómez').closest('li') as HTMLElement).queryByText('No registrado como contacto')).not.toBeInTheDocument()
  })

  test('firma remota: "Firmado de forma remota por {usuario}", con fecha y hora (P9)', async () => {
    await renderDetail(
      signedManifest({
        signatures: [signature({ capture_mode: 'REMOTE', recorded_by: { id: 40, name: 'María López' }, is_registered_contact: true })],
      })
    )
    const card = screen.getByRole('region', { name: 'Firmas' })
    expect(within(card).getByText('Firma remota')).toBeInTheDocument()
    expect(within(card).getByText(/Firmado de forma remota por María López/)).toBeInTheDocument()
  })

  test('IP y user agent solo cuando la API los entrega (personal de EcoLink, P10)', async () => {
    await renderDetail(signedManifest())
    expect(screen.queryByText(/Dirección IP/)).not.toBeInTheDocument()
    vi.clearAllMocks()
    currentUser = { ...carrierUser(), is_platform_staff: true }
    fetchManifestLoadMock.mockResolvedValue({
      manifest_load: signedManifest({ signatures: [signature({ ip_address: '181.50.1.2', user_agent: 'Mozilla/5.0 (Android)' })] }),
    })
    render(<ManifestLoadDetailScreen manifestLoadId={77} />)
    expect(await screen.findByText('Dirección IP: 181.50.1.2')).toBeInTheDocument()
    expect(screen.getByText('Dispositivo: Mozilla/5.0 (Android)')).toBeInTheDocument()
  })

  test('usuario del Generador con can_sign: "Firmar como encargado" abre el panel en modo remoto', async () => {
    currentUser = generatorUser()
    await renderDetail(
      manifestDetail({
        signing_mode: 'REMOTE',
        signer_defaults: { person_id: 3301, signer_name: 'María López', signer_document_type: 'CC', signer_document_number: '52111222' },
        permissions: { can_sign: true, signable_roles: ['GENERATOR_REPRESENTATIVE'], can_resend: false, can_download: false },
      })
    )
    fireEvent.click(screen.getByRole('button', { name: 'Firmar como encargado' }))
    expect(await screen.findByText('Está firmando de forma remota como encargado del Generador')).toBeInTheDocument()
  })

  test('sin can_sign (falta el conductor) no aparece "Firmar como encargado"', async () => {
    currentUser = generatorUser()
    await renderDetail(
      manifestDetail({
        status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
        signatures: [signature()],
        next_signer: 'DRIVER',
        signing_mode: 'REMOTE',
        permissions: { can_sign: false, signable_roles: ['GENERATOR_REPRESENTATIVE'], can_resend: false, can_download: false },
      })
    )
    expect(screen.queryByRole('button', { name: 'Firmar como encargado' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
    expect(screen.getByText('Pendiente de la firma del conductor')).toBeInTheDocument()
  })

  test('transportador con can_sign: "Firmar manifiesto" abre el panel en sitio; sin can_sign, no', async () => {
    await renderDetail()
    fireEvent.click(screen.getByRole('button', { name: 'Firmar manifiesto' }))
    expect(await screen.findByRole('checkbox', { name: 'No está registrado como contacto' })).toBeInTheDocument()
  })

  // Decisión del usuario 2026-11-10, cuarta ronda (M1): EcoLink no firma en
  // ningún rol (la API responde 403); ve, descarga y reenvía.
  test('el personal de EcoLink no ve controles de firma, pero sí descarga y reenvío', async () => {
    currentUser = { ...carrierUser(['manifest_loads.sign']), is_platform_staff: true, tenant_organization_id: 1 }
    await renderDetail(
      signedManifest({
        status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
        next_signer: 'DRIVER',
        permissions: { can_sign: true, signable_roles: ['GENERATOR_REPRESENTATIVE', 'DRIVER'], can_resend: true, can_download: true },
      })
    )
    expect(screen.queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Firmar como encargado' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Descargar PDF' })).toBeInTheDocument()
    expect(screen.getByRole('region', { name: 'Envíos del PDF' })).toBeInTheDocument()
  })

  // Quinta ronda: signing_mode null -> sin controles de firma.
  test('signing_mode null: sin botón de firma aunque can_sign venga true', async () => {
    await renderDetail(manifestDetail({ signing_mode: null }))
    expect(screen.queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Firmar como encargado' })).not.toBeInTheDocument()
  })

  test('desaparecen los botones viejos "Firmar como…"', async () => {
    currentUser = carrierUser(['manifest_loads.sign'])
    await renderDetail(manifestDetail({ permissions: { can_sign: false, signable_roles: [], can_resend: false, can_download: false } }))
    expect(screen.queryByRole('button', { name: 'Firmar como Generador' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Firmar como Conductor' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Firmar manifiesto' })).not.toBeInTheDocument()
  })

  test('"Descargar PDF" solo si pdf_available (CU-034.12)', async () => {
    await renderDetail(manifestDetail())
    expect(screen.queryByRole('button', { name: 'Descargar PDF' })).not.toBeInTheDocument()
    vi.clearAllMocks()
    fetchManifestLoadMock.mockResolvedValue({ manifest_load: signedManifest() })
    render(<ManifestLoadDetailScreen manifestLoadId={77} />)
    fireEvent.click(await screen.findByRole('button', { name: 'Descargar PDF' }))
    await waitFor(() => expect(downloadPdfMock).toHaveBeenCalledWith(77, 'MAN-2026-000123'))
  })

  // Cuarta ronda (M2): huella de los bytes del PDF (`document.pdf_sha256`), opcional.
  test('"Huella del archivo" junto a la huella del documento, y nada si no llega', async () => {
    await renderDetail(
      signedManifest({
        document: { ...signedManifest().document, pdf_sha256: 'ab12cd34'.repeat(8) },
      })
    )
    expect(screen.getByText('Huella del documento:')).toBeInTheDocument()
    expect(screen.getByText('Huella del archivo:')).toBeInTheDocument()
    expect(screen.getByText(/^ab12cd34 ab12cd34/)).toBeInTheDocument()

    vi.clearAllMocks()
    fetchManifestLoadMock.mockResolvedValue({ manifest_load: signedManifest() })
    const { unmount } = render(<ManifestLoadDetailScreen manifestLoadId={77} />)
    await screen.findAllByText('MAN-2026-000123')
    expect(screen.getAllByText('Huella del archivo:')).toHaveLength(1)
    unmount()
  })

  test('distintivo de conservación (5 años) y vencida sin borrar nada', async () => {
    await renderDetail(signedManifest())
    expect(screen.getByText('Se conserva 5 años · hasta 12/11/2031')).toBeInTheDocument()
    vi.clearAllMocks()
    fetchManifestLoadMock.mockResolvedValue({ manifest_load: signedManifest({ retention: { until: '2031-11-12', expired: true } }) })
    render(<ManifestLoadDetailScreen manifestLoadId={77} />)
    expect(await screen.findByText('Conservación vencida · 12/11/2031')).toBeInTheDocument()
    // Al vencer no se borra nada: el PDF sigue disponible.
    expect(screen.getAllByRole('button', { name: 'Descargar PDF' }).length).toBeGreaterThan(0)
  })

  test('anulado: aviso con motivo y enlaces al reemplazo y al reemplazado', async () => {
    await renderDetail(
      signedManifest({
        status: { code: 'VOIDED', name: 'Anulado' },
        void: { reason: 'Pesaje en báscula corrigió el valor', voided_at: '2026-11-12T16:00:00Z', voided_by: { id: 12, name: 'Logística S' } },
        replaced_by: { id: 78, manifest_number: 'MAN-2026-000124', status: { code: 'GENERATED', name: 'Generado' } },
        replaces: { id: 70, manifest_number: 'MAN-2026-000100', status: { code: 'VOIDED', name: 'Anulado' } },
      })
    )
    const notice = screen.getByRole('alert', { name: 'Manifiesto anulado' })
    expect(within(notice).getByText(/Pesaje en báscula corrigió el valor/)).toBeInTheDocument()
    expect(within(notice).getByText(/Logística S/)).toBeInTheDocument()
    expect(within(notice).getByRole('link', { name: /MAN-2026-000124/ })).toHaveAttribute('href', '/admin/manifest-loads/78')
    expect(screen.getByRole('link', { name: /MAN-2026-000100/ })).toHaveAttribute('href', '/admin/manifest-loads/70')
  })

  test('tarjeta de envíos con reenvío según permissions.can_resend', async () => {
    await renderDetail(
      signedManifest({
        deliveries: [
          {
            id: 5,
            kind: 'INITIAL',
            requested_at: '2026-11-12T15:25:03Z',
            requested_by: null,
            recipients: [{ id: 42, display_name: 'María López', email: 'm***@clinica.co', source: 'GENERATOR_LOGISTICA', status: 'SENT', sent_at: '2026-11-12T15:25:40Z' }],
          },
        ],
      })
    )
    const card = screen.getByRole('region', { name: 'Envíos del PDF' })
    expect(within(card).getByText('m***@clinica.co')).toBeInTheDocument()
    expect(within(card).getByRole('button', { name: 'Reenviar a todos' })).toBeInTheDocument()
  })

  test('flujo viejo: "Generar" en Borrador para el transportador con manifest_loads.update', async () => {
    currentUser = carrierUser(['manifest_loads.update'])
    generateManifestLoadMock.mockResolvedValue({ manifest_load: { id: 77 } })
    await renderDetail(manifestDetail({ status: { code: 'DRAFT', name: 'Borrador' }, next_signer: null, transport_route_stop_id: null }))
    fetchManifestLoadMock.mockResolvedValue({ manifest_load: manifestDetail({ transport_route_stop_id: null }) })
    fireEvent.click(screen.getByRole('button', { name: 'Generar' }))
    await waitFor(() => expect(generateManifestLoadMock).toHaveBeenCalledWith(77))
    expect(await screen.findByText('Generado', { selector: '[data-slot="badge"]' })).toBeInTheDocument()
  })

  test('flujo viejo: "Iniciar tránsito" solo Firmado y sin recorrido (P11)', async () => {
    currentUser = carrierUser(['manifest_loads.update'])
    await renderDetail(signedManifest({ transport_route_stop_id: null }))
    expect(screen.getByRole('button', { name: 'Iniciar tránsito' })).toBeInTheDocument()
    vi.clearAllMocks()
    fetchManifestLoadMock.mockResolvedValue({ manifest_load: signedManifest() })
    render(<ManifestLoadDetailScreen manifestLoadId={77} />)
    await screen.findAllByText('MAN-2026-000123')
    expect(screen.getAllByRole('button', { name: 'Iniciar tránsito' })).toHaveLength(1)
  })

  test('el Generador no ve las transiciones del transportador', async () => {
    currentUser = { ...generatorUser(), permissions: ['manifest_loads.read', 'manifest_loads.update', 'manifest_loads.cancel'] }
    await renderDetail(manifestDetail({ transport_route_stop_id: null }))
    expect(screen.queryByRole('button', { name: 'Cancelar' })).not.toBeInTheDocument()
  })

  test('muestra el error de carga', async () => {
    fetchManifestLoadMock.mockRejectedValue(new Error('boom'))
    render(<ManifestLoadDetailScreen manifestLoadId={77} />)
    expect(await screen.findByRole('alert')).toHaveTextContent('boom')
  })
})
