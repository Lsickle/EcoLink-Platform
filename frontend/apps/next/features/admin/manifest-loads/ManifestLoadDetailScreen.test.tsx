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

  // Spec 014 (T058, FR-012, FR-013, FR-027): las dos horas, en hora de Bogotá.
  test('"Hora de llegada al punto" y "Hora de generación del manifiesto"; "—" sin llegada (anteriores a la v3)', async () => {
    await renderDetail(signedManifest({ arrived_at: '2026-11-12T15:02:00Z' }))
    expect(screen.getByText('Hora de llegada al punto').nextElementSibling).toHaveTextContent('12/11/2026, 10:02')
    expect(screen.getByText('Hora de generación del manifiesto').nextElementSibling).toHaveTextContent('12/11/2026, 10:20')
    expect(screen.queryByText('Fecha de la recolección')).not.toBeInTheDocument()
  })

  // T061b (M5, aclaración 41): en un reemplazo la hora es la de la recolección original.
  test('reemplazo (is_replacement): rotula "Hora de recolección"', async () => {
    await renderDetail(signedManifest({ is_replacement: true } as never))
    expect(screen.getByText('Hora de recolección').nextElementSibling).toHaveTextContent('12/11/2026, 10:20')
    expect(screen.queryByText('Hora de generación del manifiesto')).not.toBeInTheDocument()
  })

  test('sin is_replacement (backend anterior): un manifiesto con `replaces` también se rotula "Hora de recolección"', async () => {
    await renderDetail(signedManifest({ replaces: { id: 70, manifest_number: 'MAN-2026-000120' } } as never))
    expect(screen.getByText('Hora de recolección')).toBeInTheDocument()
  })

  test('sin llegada en el contenido la fila muestra "—"', async () => {
    await renderDetail(signedManifest({ arrived_at: null }))
    expect(screen.getByText('Hora de llegada al punto').nextElementSibling).toHaveTextContent('—')
  })

  // Spec 014 (US5, FR-033).
  test('la línea agregada en el punto lleva "Incluido en sitio a solicitud del Generador"', async () => {
    const base = signedManifest()
    await renderDetail(signedManifest({ items: [...base.items, { ...base.items[0]!, line_number: 2, waste: { name: 'Aceites usados', code: null }, added_on_site: true }] }))
    const row = screen.getByText('Aceites usados').closest('tr') as HTMLElement
    expect(within(row).getByText('Incluido en sitio a solicitud del Generador')).toBeInTheDocument()
    const other = screen.getByText('Biosanitarios').closest('tr') as HTMLElement
    expect(within(other).queryByText('Incluido en sitio a solicitud del Generador')).not.toBeInTheDocument()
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
    expect(screen.getByText('Pendiente de la firma del transportador (conductor o auxiliar)')).toBeInTheDocument()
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

// Spec 014 (US6, T067, T068, T069): calidad del firmante y firma remota del transportador.
describe('ManifestLoadDetailScreen: firmas del transportador (spec 014, US6)', () => {
  afterEach(() => {
    vi.clearAllMocks()
  })

  test('las firmas se rotulan "Auxiliar" o "Conductor" según signer_capacity (sin calidad, "Conductor")', async () => {
    currentUser = carrierUser()
    await renderDetail(
      signedManifest({
        signatures: [signature(), signature({ role: 'DRIVER', signer_name: 'Luis Rojas', signer_capacity: 'AUXILIAR' })],
      })
    )
    const card = screen.getByRole('region', { name: 'Firmas' })
    expect(within(card).getByText('Auxiliar')).toBeInTheDocument()
    expect(within(card).queryByText('Conductor')).not.toBeInTheDocument()
  })

  test('firma anterior sin calidad: "Conductor"', async () => {
    currentUser = carrierUser()
    await renderDetail(signedManifest())
    const card = screen.getByRole('region', { name: 'Firmas' })
    expect(within(card).getByText('Conductor')).toBeInTheDocument()
  })

  test('firma remota del transportador: "Transportador" y "Firma remota del transportador por {nombre}"', async () => {
    currentUser = carrierUser()
    await renderDetail(
      signedManifest({
        signatures: [
          signature(),
          signature({ role: 'DRIVER', signer_name: 'Andrea Rojas', capture_mode: 'REMOTE', signer_capacity: null, recorded_by: { id: 5, name: 'Andrea Rojas' } }),
        ],
      })
    )
    const card = screen.getByRole('region', { name: 'Firmas' })
    expect(within(card).getByText('Transportador')).toBeInTheDocument()
    expect(within(card).getByText('Firma remota del transportador por Andrea Rojas')).toBeInTheDocument()
  })

  test('Logística en un reemplazo con el encargado firmado: "Firmar de forma remota como transportador"', async () => {
    currentUser = carrierUser(['manifest_loads.sign'])
    await renderDetail(
      manifestDetail({
        version: 2,
        status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
        signatures: [signature()],
        next_signer: 'DRIVER',
        signing_mode: 'REMOTE',
        carrier_signer: { capture_mode: 'REMOTE', signer_capacity: null, signer_name: 'Andrea Rojas', signer_document_type: 'CC', signer_document_number: '52999000' },
        permissions: { can_sign: true, signable_roles: ['DRIVER'], can_resend: false, can_download: false },
      })
    )
    expect(screen.queryByRole('button', { name: 'Firmar como encargado' })).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Firmar de forma remota como transportador' }))
    const dialog = await screen.findByTestId('manifest-signing-dialog')
    expect(within(dialog).getByRole('heading', { name: 'Firmar de forma remota como transportador' })).toBeInTheDocument()
    expect(within(dialog).getByText('Está firmando de forma remota como transportador')).toBeInTheDocument()
  })

  test('Logística en un reemplazo sin la firma del encargado: no hay botón y se explica cuándo podrá firmar', async () => {
    currentUser = carrierUser(['manifest_loads.sign'])
    await renderDetail(
      manifestDetail({
        signing_mode: 'REMOTE',
        carrier_signer: { capture_mode: 'REMOTE', signer_capacity: null, signer_name: 'Andrea Rojas', signer_document_type: 'CC', signer_document_number: '52999000' },
        permissions: { can_sign: false, signable_roles: ['DRIVER'], can_resend: false, can_download: false },
      })
    )
    expect(screen.queryByRole('button', { name: /Firmar/ })).not.toBeInTheDocument()
    expect(screen.getByText('Podrá firmar de forma remota como transportador cuando firme el encargado del Generador.')).toBeInTheDocument()
  })

  // T072 (T070, aclaración 34): en un manifiesto sin recorrido (programación
  // suelta) solo el conductor o el auxiliar de la programación firma en sitio.
  test('sin recorrido, Logística: sin acciones de firma y se explica quién firma en sitio', async () => {
    currentUser = carrierUser(['manifest_loads.sign', 'manifest_loads.update'])
    await renderDetail(
      manifestDetail({
        transport_route_stop_id: null,
        signing_mode: null,
        carrier_signer: null,
        permissions: { can_sign: false, signable_roles: [], can_resend: false, can_download: false },
      })
    )
    expect(screen.queryByRole('button', { name: /Firmar/ })).not.toBeInTheDocument()
    expect(
      screen.getByText('Las firmas en sitio las registra el conductor o el auxiliar de la programación desde su cuenta de EcoLink.')
    ).toBeInTheDocument()
  })

  test('sin recorrido, el conductor de la programación: "Firmar manifiesto" en sitio, a su nombre', async () => {
    currentUser = carrierUser(['manifest_loads.sign'])
    await renderDetail(
      manifestDetail({
        transport_route_stop_id: null,
        status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
        signatures: [signature()],
        next_signer: 'DRIVER',
        signing_mode: 'ON_SITE',
        carrier_signer: { capture_mode: 'ON_SITE', signer_capacity: 'CONDUCTOR', signer_name: 'Pedro Gómez', signer_document_type: 'CC', signer_document_number: '1012345' },
        permissions: { can_sign: true, signable_roles: ['GENERATOR_REPRESENTATIVE', 'DRIVER'], can_resend: false, can_download: false },
      })
    )
    expect(screen.queryByText(/Las firmas en sitio las registra/)).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Firmar manifiesto' }))
    const dialog = await screen.findByTestId('manifest-signing-dialog')
    expect(within(dialog).getByText('Pedro Gómez')).toBeInTheDocument()
  })

  test('sin recorrido, pendiente del transportador visto por quien no firma: "de la programación"', async () => {
    currentUser = generatorUser()
    await renderDetail(
      manifestDetail({
        transport_route_stop_id: null,
        status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
        signatures: [signature()],
        next_signer: 'DRIVER',
        signing_mode: 'REMOTE',
        permissions: { can_sign: false, signable_roles: ['GENERATOR_REPRESENTATIVE'], can_resend: false, can_download: false },
      })
    )
    expect(screen.getByText('Pendiente de la firma del transportador (conductor o auxiliar)')).toBeInTheDocument()
  })

  test('Logística en un original (sin carrier_signer ni rol que firmar): no ve acciones de firma', async () => {
    currentUser = carrierUser(['manifest_loads.sign'])
    await renderDetail(manifestDetail({ signing_mode: null, carrier_signer: null, permissions: { can_sign: false, signable_roles: [], can_resend: false, can_download: false } }))
    expect(screen.queryByRole('button', { name: /Firmar/ })).not.toBeInTheDocument()
    expect(screen.queryByText(/firmar de forma remota/i)).not.toBeInTheDocument()
  })

  // Spec 016 (T024, decisión 2, FR-007, aclaración 10): anexo "Transbordo"
  // fuera del contenido firmado, sin motivo para ningún actor.
  test('con `transfers` muestra el anexo "Transbordo": hora, placas y conductor nuevo', async () => {
    await renderDetail(
      signedManifest({
        transfers: [{ from_plate: 'TSX123', to_plate: 'WPN456', at: '2026-11-15T15:30:00Z', new_driver_name: 'Pedro Ruiz' }],
      })
    )
    const annex = screen.getByRole('region', { name: 'Transbordo' })
    expect(annex).toHaveTextContent('De TSX123 a WPN456')
    expect(annex).toHaveTextContent('15/11/2026, 10:30')
    expect(annex).toHaveTextContent('Conductor: Pedro Ruiz')
    expect(annex).toHaveTextContent('El manifiesto firmado no cambia')
    expect(annex).not.toHaveTextContent(/Motivo/)
  })

  test('con `transfers` y el manifiesto aún sin firmar (Generado): no dice "firmado"', async () => {
    await renderDetail(
      manifestDetail({
        transfers: [{ from_plate: 'TSX123', to_plate: 'WPN456', at: '2026-11-15T15:30:00Z', new_driver_name: null }],
      })
    )
    const annex = screen.getByRole('region', { name: 'Transbordo' })
    expect(annex).toHaveTextContent('Este manifiesto se generó antes del transbordo; conserva el vehículo con el que se recogió.')
    expect(annex).not.toHaveTextContent(/firmado/i)
  })

  test('sin `transfers` (o vacío) no hay anexo', async () => {
    await renderDetail(signedManifest({ transfers: [] }))
    expect(screen.queryByRole('region', { name: 'Transbordo' })).not.toBeInTheDocument()
  })
})
