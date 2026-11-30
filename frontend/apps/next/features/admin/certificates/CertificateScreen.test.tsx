import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, ForbiddenError, NotFoundError } from 'app/lib/api-client'
import { CertificateScreen } from './CertificateScreen'
import {
  NO_PERMISSIONS,
  certificateDetail,
  certificateItem,
  issuedCertificate,
  issuedWithSignatures,
  lotNeed,
  signedSlot,
  slotSignature,
  thirdPartyCertificate,
  treatmentSummary,
} from './certificateTestFixtures'

const getMock = vi.fn()
const saveMock = vi.fn()
const issueMock = vi.fn()
const downloadMock = vi.fn()
const enableMock = vi.fn()
const revokeMock = vi.fn()
const thirdPartyListMock = vi.fn()

vi.mock('app/features/admin/certificateApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/certificateApi')>()
  return {
    ...actual,
    getCertificate: (...args: unknown[]) => getMock(...args),
    saveCertificateDraft: (...args: unknown[]) => saveMock(...args),
    issueCertificate: (...args: unknown[]) => issueMock(...args),
    downloadCertificatePdf: (...args: unknown[]) => downloadMock(...args),
    enableCertificate: (...args: unknown[]) => enableMock(...args),
    revokeCertificate: (...args: unknown[]) => revokeMock(...args),
    listThirdPartyCertificates: (...args: unknown[]) => thirdPartyListMock(...args),
  }
})

let authOrganizationId: number | null = null
vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({
    isAuthorized: true,
    user: {
      id: 1,
      is_platform_staff: false,
      tenant_organization_id: authOrganizationId,
      permissions: ['certificates.read'],
      // Spec 029 (Clarification 15): nombre y documento de la persona del usuario.
      person: { full_name: 'Ana Ruiz', document_type: 'CC', document_number: '52123456' },
    },
    isLoading: false,
  }),
}))

vi.mock('signature_pad', () => ({ default: class {} }))
vi.mock('../manifest-loads/SignaturePad', () => ({
  SignaturePad: (props: { onSave: (dataUrl: string) => void; error?: string | null; saveLabel?: string }) => (
    <div data-testid="signature-pad">
      {props.error && <p role="alert">{props.error}</p>}
      <button type="button" onClick={() => props.onSave('data:image/png;base64,TRAZO')}>
        {props.saveLabel}
      </button>
    </div>
  ),
}))

// Hoy fijo para la validación local de fechas (no futuras).
vi.mock('./certificateFormat', async (importOriginal) => {
  const actual = await importOriginal<typeof import('./certificateFormat')>()
  return { ...actual, todayInBogota: () => '2026-11-25' }
})

const complete = certificateDetail({
  items: [
    certificateItem({ treated_from: '2026-11-21', treated_until: '2026-11-22' }),
    certificateItem({ id: 2, waste: { id: 6, name: 'Trapos contaminados', streams: 'Y9', hazard: 'Inflamable' }, treated_from: '2026-11-21', treated_until: '2026-11-21' }),
  ],
})

/** Spec 029: firma una casilla (por defecto, Operaciones) desde su botón. */
async function openSignDialogAndSign(slotLabel = 'Operaciones') {
  fireEvent.click(await screen.findByRole('button', { name: `Firmar como ${slotLabel}` }))
  const dialog = await screen.findByRole('dialog', { name: `Firmar como ${slotLabel}` })
  fireEvent.click(within(dialog).getByRole('button', { name: /^Firmar/ }))
  return dialog
}

// Spec 021 (T021, US1 escenarios 3–5, FR-005–FR-011, FR-017–FR-019; T029 integrado).
describe('CertificateScreen (T021)', () => {
  beforeEach(() => {
    for (const mock of [getMock, saveMock, issueMock, downloadMock, enableMock, revokeMock, thirdPartyListMock]) mock.mockReset()
    thirdPartyListMock.mockResolvedValue([])
  })
  afterEach(() => vi.unstubAllGlobals())

  test('encabezado del borrador: "Borrador", estado, versión, generador/sede, solicitud, gestor y Subgestor', async () => {
    getMock.mockResolvedValue(certificateDetail({ subgestor: { id: 30, name: 'Subgestor Caribe' } }))
    render(<CertificateScreen uuid="cer-1" />)
    expect(await screen.findByRole('heading', { name: 'Borrador' })).toBeInTheDocument()
    expect(getMock).toHaveBeenCalledWith('cer-1')
    const header = screen.getByRole('region', { name: 'Borrador' })
    expect(within(header).getByText('Versión 1')).toBeInTheDocument()
    expect(within(header).getByText('Generador Andes')).toBeInTheDocument()
    expect(within(header).getByText('Sede Norte')).toBeInTheDocument()
    expect(within(header).getByText('SOL-2026-0042')).toBeInTheDocument()
    expect(within(header).getByText('Veolia')).toBeInTheDocument()
    expect(within(header).getByText('Subgestor Caribe')).toBeInTheDocument()
    // Spec 025 (T016, FR-012): el borrador ya no se guarda a mano; solo se firma.
    expect(screen.queryByRole('button', { name: 'Guardar' })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Firmar como Operaciones' })).toBeInTheDocument()
    expect(screen.getByRole('list', { name: 'Línea de tiempo' })).toHaveTextContent('Borrador generado')
  })

  test('sin permissions.edit/sign el borrador es de solo lectura (staff)', async () => {
    getMock.mockResolvedValue(certificateDetail({ permissions: NO_PERMISSIONS }))
    render(<CertificateScreen uuid="cer-1" />)
    await screen.findByRole('heading', { name: 'Borrador' })
    expect(screen.queryByRole('button', { name: 'Firmar como Operaciones' })).not.toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
  })

  // Spec 025 (T016, FR-012, US3 escenario 2): reemplaza "Guardar envía todos
  // los ítems" de la spec 021 — las fechas y el método salen de los
  // tratamientos y ya no se editan ni se guardan desde el borrador.
  test('spec 025 FR-012 borrador: fechas y método de los tratamientos en solo lectura, con enlace a cada uno', async () => {
    getMock.mockResolvedValue(certificateDetail({ items: [certificateItem({ treatment_summary: treatmentSummary() })] }))
    render(<CertificateScreen uuid="cer-1" />)
    const row = await screen.findByRole('row', { name: /Aceite usado/ })
    expect(within(row).getByText('21/11/2026 – 24/11/2026')).toBeInTheDocument()
    expect(within(row).getByText('Incineración controlada')).toBeInTheDocument()
    expect(within(row).getByRole('link', { name: 'TRT-2026-000001' })).toHaveAttribute('href', '/admin/treatments/executions/trt-1')
    expect(screen.queryByLabelText(/Tratado desde/)).not.toBeInTheDocument()
    expect(screen.getByText(/Las fechas de tratamiento y el método de disposición se toman de los tratamientos finalizados/)).toBeInTheDocument()
    expect(saveMock).not.toHaveBeenCalled()
  })

  // Antes: "Guardar está deshabilitado mientras no haya cambios".
  test('spec 025 FR-012 el borrador no tiene "Guardar" ni "Hay cambios sin guardar"', async () => {
    getMock.mockResolvedValue(certificateDetail())
    render(<CertificateScreen uuid="cer-1" />)
    await screen.findByRole('heading', { name: 'Borrador' })
    expect(screen.queryByRole('button', { name: 'Guardar' })).not.toBeInTheDocument()
    expect(screen.queryByText('Hay cambios sin guardar.')).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Firmar como Operaciones' })).toBeEnabled()
  })

  // Antes: "un error local de fecha impide guardar".
  test('spec 025 FR-011 un residuo sin tratamiento finalizado se marca "Sin tratamiento finalizado"', async () => {
    getMock.mockResolvedValue(certificateDetail())
    render(<CertificateScreen uuid="cer-1" />)
    const row = await screen.findByRole('row', { name: /Aceite usado/ })
    expect(within(row).getAllByText('Sin tratamiento finalizado')).toHaveLength(2)
  })

  // Antes: "422 por ítem al guardar". Spec 025 (FR-011, US3 escenario 1, contracts §10).
  test('spec 025 FR-011 422 TREATMENT_PENDING al emitir: cierra la firma y lista los pendientes con su saldo y enlace', async () => {
    getMock.mockResolvedValue(complete)
    issueMock.mockRejectedValue(
      new ApiValidationError(
        'Hay residuos sin tratar.',
        { items: ['Hay residuos sin tratar.'] },
        {
          code: 'TREATMENT_PENDING',
          pending: [
            { waste: { id: 5, name: 'Aceite usado' }, generator: { id: 10, name: 'Generador Andes' }, balance_kg: '200.000' },
            { waste: 'Trapos contaminados', generator: 'Generador Andes', balance_kg: '30.000' },
          ],
        }
      )
    )
    render(<CertificateScreen uuid="cer-1" />)
    await openSignDialogAndSign()
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('No se puede emitir: hay residuos sin tratar.')
    const list = within(alert).getByRole('list', { name: 'Residuos pendientes de tratar' })
    expect(within(list).getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      'Aceite usado · Generador Andes · saldo 200 kg',
      'Trapos contaminados · Generador Andes · saldo 30 kg',
    ])
    expect(within(alert).getByRole('link', { name: 'Ir a Pendientes de tratar' })).toHaveAttribute('href', '/admin/treatments/pending')
    expect(screen.getByRole('row', { name: /Aceite usado/ })).toHaveAttribute('data-highlighted', 'true')
  })

  // Spec 028 (T020, FR-008, contracts §3): el mensaje usa `missing[]` por lote.
  test('spec 028 FR-008 422 TREATMENT_PENDING con missing: lista cada lote con necesario, disponible y faltante', async () => {
    getMock.mockResolvedValue(complete)
    issueMock.mockRejectedValue(
      new ApiValidationError(
        'x',
        { items: ['Para emitir, lo tratado y aún no certificado debe alcanzar la cantidad de cada residuo del certificado.'] },
        {
          code: 'TREATMENT_PENDING',
          missing: [{ lot_uuid: 'lot-g1', kind: 'GROUPED', name: 'Agrupado Incineración · MDE-2026-000001', needed_kg: '700.000', available_kg: '500.000', missing_kg: '200.000' }],
          pending: [{ item_id: 1, waste: { id: 5, name: 'Aceite usado' }, generator: { id: 10, name: 'Generador Andes' }, balance_kg: '200.000' }],
        }
      )
    )
    render(<CertificateScreen uuid="cer-1" />)
    await openSignDialogAndSign()
    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('No se puede emitir: lo tratado y aún no certificado no alcanza.')
    const list = within(alert).getByRole('list', { name: 'Lo que falta para emitir' })
    expect(within(list).getAllByRole('listitem').map((item) => item.textContent)).toEqual([
      'Agrupado Incineración · MDE-2026-000001: necesita 700 kg, disponible 500 kg, faltan 200 kg',
    ])
    expect(screen.getByRole('row', { name: /Aceite usado/ })).toHaveAttribute('data-highlighted', 'true')
  })

  test('spec 028 TREATMENT_PENDING por método faltante (missing vacío, saldo 0): mensaje del servidor, sin "sin tratar" ni "saldo 0 kg"', async () => {
    getMock.mockResolvedValue(complete)
    issueMock.mockRejectedValue(
      new ApiValidationError(
        'x',
        { items: ['Para emitir, los tratamientos del residuo deben registrar el método aplicado.'] },
        {
          code: 'TREATMENT_PENDING',
          missing: [],
          pending: [{ item_id: 1, waste: { id: 5, name: 'Aceite usado' }, generator: { id: 10, name: 'Generador Andes' }, balance_kg: '0.000' }],
        }
      )
    )
    render(<CertificateScreen uuid="cer-1" />)
    await openSignDialogAndSign()
    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('No se puede emitir: Para emitir, los tratamientos del residuo deben registrar el método aplicado.')
    expect(alert).not.toHaveTextContent('hay residuos sin tratar')
    const list = within(alert).getByRole('list', { name: 'Residuos sin método aplicado' })
    expect(within(list).getAllByRole('listitem').map((item) => item.textContent)).toEqual(['Aceite usado · Generador Andes'])
    expect(within(alert).queryByRole('link', { name: 'Ir a Pendientes de tratar' })).not.toBeInTheDocument()
    expect(screen.getByRole('row', { name: /Aceite usado/ })).toHaveAttribute('data-highlighted', 'true')
  })

  test('spec 028 US3 con lotes sin disponible, junto al botón se explica qué falta (el servidor decide al emitir)', async () => {
    getMock.mockResolvedValue(
      certificateDetail({
        items: [certificateItem({ treatment_summary: treatmentSummary({ ready: false, is_treated: false, balance_kg: '200.000', lots: [lotNeed()] }) })],
      })
    )
    render(<CertificateScreen uuid="cer-1" />)
    const button = await screen.findByRole('button', { name: 'Firmar como Operaciones' })
    expect(button).toBeEnabled()
    expect(button).toHaveAccessibleDescription('Aún no alcanza lo tratado: Agrupado Incineración · MDE-2026-000001 necesita 700 kg y tiene 500 kg disponibles (faltan 200 kg).')
  })

  // Hallazgo del code review: cada pendiente trae `item_id`; se empareja por él antes que por el residuo.
  test('spec 025 FR-011 TREATMENT_PENDING con item_id resalta exactamente ese ítem', async () => {
    getMock.mockResolvedValue(complete)
    issueMock.mockRejectedValue(
      new ApiValidationError(
        'Hay residuos sin tratar.',
        { items: ['Hay residuos sin tratar.'] },
        { code: 'TREATMENT_PENDING', pending: [{ item_id: 2, waste: { id: 5, name: 'Aceite usado' }, generator: { id: 10, name: 'Generador Andes' }, balance_kg: '5.000' }] }
      )
    )
    render(<CertificateScreen uuid="cer-1" />)
    await openSignDialogAndSign()
    await screen.findByRole('list', { name: 'Residuos pendientes de tratar' })
    expect(screen.getByRole('row', { name: /Trapos contaminados/ })).toHaveAttribute('data-highlighted', 'true')
    expect(screen.getByRole('row', { name: /Aceite usado/ })).not.toHaveAttribute('data-highlighted')
  })

  // Antes: "Firmar sin fechas completas resalta los ítems sin abrir el diálogo".
  test('spec 025 FR-011 Firmar abre el diálogo aunque falten tratamientos: lo decide el servidor al emitir', async () => {
    getMock.mockResolvedValue(certificateDetail())
    render(<CertificateScreen uuid="cer-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Firmar como Operaciones' }))
    expect(await screen.findByRole('dialog', { name: 'Firmar como Operaciones' })).toBeInTheDocument()
  })

  test('firmar y emitir: payload completo, nombre precargado y pantalla en solo lectura con número', async () => {
    getMock.mockResolvedValue(complete)
    issueMock.mockResolvedValue(issuedCertificate())
    render(<CertificateScreen uuid="cer-1" />)
    await openSignDialogAndSign()
    await waitFor(() =>
      expect(issueMock).toHaveBeenCalledWith('cer-1', { expected_version: 2, slot: 'OPERATIONS', signature: 'data:image/png;base64,TRAZO' })
    )
    expect(await screen.findByRole('heading', { name: 'CER-2026-000001' })).toBeInTheDocument()
    expect(screen.getByText('Certificado emitido con el número CER-2026-000001.')).toBeInTheDocument()
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Guardar' })).not.toBeInTheDocument()
  })

  test('422 INCOMPLETE_DATES cierra el diálogo y resalta los ítems de la lista', async () => {
    getMock.mockResolvedValue(complete)
    issueMock.mockRejectedValue(
      new ApiValidationError('Faltan fechas.', { items: ['Faltan fechas.'] }, { code: 'INCOMPLETE_DATES', message: 'Faltan fechas.', items: [2] })
    )
    render(<CertificateScreen uuid="cer-1" />)
    await openSignDialogAndSign()
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(screen.getByRole('row', { name: /Trapos contaminados/ })).toHaveAttribute('data-highlighted', 'true')
    expect(screen.getByRole('row', { name: /Aceite usado/ })).not.toHaveAttribute('data-highlighted')
    expect(screen.getByRole('alert')).toHaveTextContent('Falta la fecha de tratamiento o el método de disposición de: Trapos contaminados.')
  })

  test('422 INVALID_SIGNATURE queda junto al lienzo, con el diálogo abierto', async () => {
    getMock.mockResolvedValue(complete)
    issueMock.mockRejectedValue(
      new ApiValidationError('La firma no es válida.', { signature: ['La firma no es válida.'] }, { code: 'INVALID_SIGNATURE', message: 'La firma no es válida.' })
    )
    render(<CertificateScreen uuid="cer-1" />)
    const dialog = await openSignDialogAndSign()
    expect(await within(within(dialog).getByTestId('signature-pad')).findByRole('alert')).toHaveTextContent('La firma no es válida.')
  })

  // Spec 025 (T016): antes se probaba al guardar; el borrador ya no se guarda, se prueba al emitir.
  test('409 CERTIFICATE_CHANGED avisa y recarga', async () => {
    getMock.mockResolvedValueOnce(complete).mockResolvedValueOnce(certificateDetail({ version: 5 }))
    issueMock.mockRejectedValue(new ConflictError('Cambió', { code: 'CERTIFICATE_CHANGED', message: 'Cambió' }))
    render(<CertificateScreen uuid="cer-1" />)
    await openSignDialogAndSign()
    expect(await screen.findByText(/Otra persona cambió el certificado/)).toBeInTheDocument()
    await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
  })

  test('404: no encontrado', async () => {
    getMock.mockRejectedValue(new NotFoundError('No encontrado'))
    render(<CertificateScreen uuid="cer-x" />)
    expect(await screen.findByRole('alert')).toHaveTextContent('No se encontró el certificado o no tiene acceso a él.')
  })

  test('emitido antes de la 029: solo lectura, firmante único, sin vencimiento y Descargar PDF', async () => {
    getMock.mockResolvedValue(issuedCertificate())
    downloadMock.mockResolvedValue({ blob: new Blob(['%PDF']), filename: 'CER-2026-000001.pdf' })
    const createObjectURL = vi.fn(() => 'blob:cer')
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() }))
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    render(<CertificateScreen uuid="cer-1" />)
    const header = await screen.findByRole('region', { name: 'CER-2026-000001' })
    expect(within(header).getByText('Emitido')).toBeInTheDocument()
    // Spec 029 (US3): sin vigencia.
    expect(within(header).queryByText('Vencido')).not.toBeInTheDocument()
    expect(within(header).queryByText('Vence el')).not.toBeInTheDocument()
    const signer = screen.getByRole('region', { name: 'Firma del responsable técnico' })
    expect(within(signer).getByText('Ana Ruiz')).toBeInTheDocument()
    expect(within(signer).getByText('CC 52123456')).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.getByText('21/11/2026 – 22/11/2026')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Descargar PDF' }))
    await waitFor(() => expect(downloadMock).toHaveBeenCalledWith('cer-1'))
    await waitFor(() => expect(click).toHaveBeenCalled())
    click.mockRestore()
  })

  test('emitido con Subgestor: acciones de entrega integradas (T029)', async () => {
    getMock.mockResolvedValue(
      issuedCertificate({
        delivery_status: 'PENDING_ENABLEMENT',
        subgestor: { id: 30, name: 'Subgestor Caribe' },
        permissions: { ...NO_PERMISSIONS, download: true, enable: true },
      })
    )
    enableMock.mockResolvedValue(issuedCertificate({ delivery_status: 'AVAILABLE', version: 5 }))
    render(<CertificateScreen uuid="cer-1" />)
    const delivery = await screen.findByRole('region', { name: 'Entrega al generador' })
    expect(within(delivery).getByText('Por habilitar')).toBeInTheDocument()
    fireEvent.click(within(delivery).getByRole('button', { name: 'Habilitar para el generador' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Habilitar' }))
    expect(await screen.findByText('Certificado habilitado para el generador.')).toBeInTheDocument()
    expect(within(screen.getByRole('region', { name: 'Entrega al generador' })).getByText('Disponible para el generador')).toBeInTheDocument()
  })

  test('revocado: enlace a la nueva versión', async () => {
    getMock.mockResolvedValue(issuedCertificate({ status: { code: 'REVOKED', name: 'Revocado' }, replaced_by: { uuid: 'cer-2' } }))
    render(<CertificateScreen uuid="cer-1" />)
    const link = await screen.findByRole('link', { name: 'Ver la nueva versión' })
    expect(link).toHaveAttribute('href', '/admin/certificates/cer-2')
  })
})

const REVOKE_REASON = 'Fecha de tratamiento errada'

function revokedCertificate() {
  return issuedCertificate({
    status: { code: 'REVOKED', name: 'Revocado' },
    version: 5,
    replaced_by: { uuid: 'cer-2' },
    permissions: { ...NO_PERMISSIONS, download: true },
    timeline: [
      { type: 'ISSUED', at: '2026-11-23T15:30:00Z', user: { name: 'Ana Ruiz' }, organization: { name: 'Veolia' }, detail: {} },
      { type: 'REVOKED', at: '2026-11-24T10:00:00Z', user: { name: 'Luis Admin' }, organization: { name: 'Veolia' }, detail: { reason: REVOKE_REASON } },
    ],
  })
}

async function revokeWith(reason = REVOKE_REASON) {
  fireEvent.click(await screen.findByRole('button', { name: 'Revocar certificado…' }))
  const dialog = await screen.findByRole('alertdialog', { name: 'Revocar el certificado CER-2026-000001' })
  fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: reason } })
  fireEvent.click(within(dialog).getByRole('button', { name: 'Revocar' }))
  return dialog
}

// Spec 021 (T034, US3, FR-020/FR-021, contracts §7).
describe('CertificateScreen: revocación (T034)', () => {
  beforeEach(() => {
    for (const mock of [getMock, revokeMock, thirdPartyListMock]) mock.mockReset()
    thirdPartyListMock.mockResolvedValue([])
  })

  test('sin permissions.revoke no hay botón de revocar', async () => {
    getMock.mockResolvedValue(issuedCertificate())
    render(<CertificateScreen uuid="cer-1" />)
    await screen.findByRole('heading', { name: 'CER-2026-000001' })
    expect(screen.queryByRole('button', { name: 'Revocar certificado…' })).not.toBeInTheDocument()
  })

  test('revoca con motivo y expected_version; muestra el revocado con motivo y enlace al nuevo borrador', async () => {
    getMock.mockResolvedValue(issuedCertificate({ permissions: { ...NO_PERMISSIONS, download: true, revoke: true } }))
    revokeMock.mockResolvedValue(revokedCertificate())
    render(<CertificateScreen uuid="cer-1" />)
    await revokeWith()
    await waitFor(() => expect(revokeMock).toHaveBeenCalledWith('cer-1', { expected_version: 4, reason: REVOKE_REASON }))
    expect(await screen.findByText('Certificado revocado. Se generó un borrador nuevo para la misma solicitud.')).toBeInTheDocument()
    const note = screen.getByRole('note')
    expect(note).toHaveTextContent('Certificado revocado')
    expect(note).toHaveTextContent(`Motivo: ${REVOKE_REASON}`)
    expect(within(note).getByRole('link', { name: 'Ver la nueva versión' })).toHaveAttribute('href', '/admin/certificates/cer-2')
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Revocar certificado…' })).not.toBeInTheDocument()
  })

  // §7: sin solicitud lista no hay borrador nuevo todavía (`replaced_by` null).
  // Hallazgo de la prueba en navegador: el generador no ve la v2 aunque exista;
  // el texto es neutro para todas las perspectivas.
  test('revocado sin replaced_by: texto neutro sobre la nueva versión', async () => {
    getMock.mockResolvedValue(issuedCertificate({ permissions: { ...NO_PERMISSIONS, download: true, revoke: true } }))
    revokeMock.mockResolvedValue({ ...revokedCertificate(), replaced_by: null })
    render(<CertificateScreen uuid="cer-1" />)
    await revokeWith()
    expect(await screen.findByText('Certificado revocado.')).toBeInTheDocument()
    expect(screen.queryByText(/Se generó un borrador nuevo/)).not.toBeInTheDocument()
    const note = screen.getByRole('note')
    expect(note).toHaveTextContent('La nueva versión aparecerá aquí cuando esté disponible.')
    expect(note).not.toHaveTextContent(/solicitud vuelva a estar lista/)
    expect(within(note).queryByRole('link', { name: 'Ver la nueva versión' })).not.toBeInTheDocument()
  })

  test('422 NOT_ISSUED: avisa que ya no está emitido y recarga', async () => {
    getMock
      .mockResolvedValueOnce(issuedCertificate({ permissions: { ...NO_PERMISSIONS, revoke: true } }))
      .mockResolvedValue(revokedCertificate())
    revokeMock.mockRejectedValue(new ApiValidationError('No emitido.', { certificate: ['No emitido.'] }, { code: 'NOT_ISSUED' }))
    render(<CertificateScreen uuid="cer-1" />)
    await revokeWith()
    expect(await screen.findByText('El certificado ya no está emitido (pudo haber sido revocado). Se cargó la versión vigente.')).toBeInTheDocument()
    expect(await screen.findByRole('note')).toHaveTextContent('Certificado revocado')
  })

  test('409 CERTIFICATE_CHANGED: avisa y recarga', async () => {
    getMock.mockResolvedValue(issuedCertificate({ permissions: { ...NO_PERMISSIONS, revoke: true } }))
    revokeMock.mockRejectedValue(new ConflictError('Cambió.', { code: 'CERTIFICATE_CHANGED', message: 'Cambió.' }))
    render(<CertificateScreen uuid="cer-1" />)
    await revokeWith()
    await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
  })

  test('422 de validación del motivo: queda dentro del diálogo', async () => {
    getMock.mockResolvedValue(issuedCertificate({ permissions: { ...NO_PERMISSIONS, revoke: true } }))
    revokeMock.mockRejectedValue(new ApiValidationError('Motivo inválido', { reason: ['El motivo es demasiado largo.'] }))
    render(<CertificateScreen uuid="cer-1" />)
    const dialog = await revokeWith()
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('El motivo es demasiado largo.')
  })

  test('nueva versión: aviso "Reemplaza al certificado revocado …"', async () => {
    getMock.mockResolvedValue(certificateDetail({ version_number: 2, replaces: { uuid: 'cer-0', certificate_code: 'CER-2026-000001' } }))
    render(<CertificateScreen uuid="cer-2" />)
    const link = await screen.findByRole('link', { name: 'CER-2026-000001' })
    expect(link).toHaveAttribute('href', '/admin/certificates/cer-0')
    expect(link.closest('p')).toHaveTextContent('Reemplaza al certificado revocado CER-2026-000001')
  })
})

// Spec 021 (T040, US5, FR-027): el generador ve el certificado del tercero de la misma solicitud.
describe('CertificateScreen: certificado del tercero (T040)', () => {
  beforeEach(() => {
    for (const mock of [getMock, thirdPartyListMock]) mock.mockReset()
  })

  test('emitido: muestra los certificados del tercero de la solicitud, en solo lectura', async () => {
    getMock.mockResolvedValue(issuedCertificate())
    thirdPartyListMock.mockResolvedValue([thirdPartyCertificate()])
    render(<CertificateScreen uuid="cer-1" />)
    const section = await screen.findByRole('region', { name: 'Certificados del tercero' })
    expect(thirdPartyListMock).toHaveBeenCalledWith('sr-1')
    expect(within(section).getByText('Certificado del tercero')).toBeInTheDocument()
    expect(within(section).getByText('EXT-77')).toBeInTheDocument()
    expect(within(section).queryByRole('button', { name: /Subir|Reemplazar/ })).not.toBeInTheDocument()
  })

  test('sin certificados del tercero no muestra la sección', async () => {
    getMock.mockResolvedValue(issuedCertificate())
    thirdPartyListMock.mockResolvedValue([])
    render(<CertificateScreen uuid="cer-1" />)
    await waitFor(() => expect(thirdPartyListMock).toHaveBeenCalled())
    expect(screen.queryByRole('region', { name: 'Certificados del tercero' })).not.toBeInTheDocument()
  })

  // Hallazgo de la prueba en navegador: el gestor emisor no es parte de la
  // solicitud para el certificado del tercero (§8 responde 404).
  test('perspectiva del gestor emisor: no monta el panel ni consulta', async () => {
    authOrganizationId = 20
    try {
      getMock.mockResolvedValue(issuedCertificate())
      render(<CertificateScreen uuid="cer-1" />)
      await screen.findByRole('heading', { name: 'CER-2026-000001' })
      expect(thirdPartyListMock).not.toHaveBeenCalled()
    } finally {
      authOrganizationId = null
    }
  })

  test.each([
    ['generador', 10],
    ['Subgestor', 30],
    ['matriz', 99],
  ])('perspectiva %s: sí consulta los certificados del tercero', async (_label, organizationId) => {
    authOrganizationId = organizationId
    try {
      getMock.mockResolvedValue(issuedCertificate({ subgestor: { id: 30, name: 'Subgestor Caribe' } }))
      thirdPartyListMock.mockResolvedValue([])
      render(<CertificateScreen uuid="cer-1" />)
      await waitFor(() => expect(thirdPartyListMock).toHaveBeenCalledWith('sr-1'))
    } finally {
      authOrganizationId = null
    }
  })

  test('el gestor emisor que también es Subgestor de la solicitud sí consulta', async () => {
    authOrganizationId = 20
    try {
      getMock.mockResolvedValue(issuedCertificate({ subgestor: { id: 20, name: 'Veolia' } }))
      thirdPartyListMock.mockResolvedValue([])
      render(<CertificateScreen uuid="cer-1" />)
      await waitFor(() => expect(thirdPartyListMock).toHaveBeenCalledWith('sr-1'))
    } finally {
      authOrganizationId = null
    }
  })

  test('en borrador no se consulta', async () => {
    getMock.mockResolvedValue(certificateDetail())
    render(<CertificateScreen uuid="cer-1" />)
    await screen.findByRole('heading', { name: 'Borrador' })
    expect(thirdPartyListMock).not.toHaveBeenCalled()
  })

  describe('spec 029: tres firmas', () => {
    beforeEach(() => {
      for (const mock of [getMock, issueMock, downloadMock, thirdPartyListMock]) mock.mockReset()
      thirdPartyListMock.mockResolvedValue([])
    })

    test('spec 029 FR-001 US1-1 las tres casillas con su estado, el botón de la que puede firmar y lo que falta', async () => {
      getMock.mockResolvedValue(
        certificateDetail({
          signatures: [signedSlot('OPERATIONS'), slotSignature('PLANT_DIRECTION'), slotSignature('LOGISTICS', { can_sign: false })],
        })
      )
      render(<CertificateScreen uuid="cer-1" />)
      const signatures = await screen.findByRole('region', { name: 'Firmas' })
      const slots = within(signatures).getAllByRole('listitem')
      expect(slots.map((slot) => within(slot).getByRole('heading').textContent)).toEqual(['Operaciones', 'Dirección de planta', 'Logística'])
      expect(slots[0]).toHaveTextContent('Firmada por Ana Ruiz')
      expect(slots[0]).toHaveTextContent('CC 52123456')
      expect(within(slots[0]).queryByRole('button')).not.toBeInTheDocument()
      expect(slots[1]).toHaveTextContent('Pendiente')
      expect(within(slots[1]).getByRole('button', { name: 'Firmar como Dirección de planta' })).toBeInTheDocument()
      expect(slots[2]).toHaveTextContent('Pendiente')
      expect(within(slots[2]).queryByRole('button')).not.toBeInTheDocument()
      expect(signatures).toHaveTextContent('Faltan las firmas de Dirección de planta y Logística.')
      expect(signatures).toHaveTextContent('Si cambian los datos del borrador, se descartan las firmas ya hechas.')
    })

    test('spec 029 US1-1 una firma parcial deja el borrador y dice qué falta', async () => {
      getMock.mockResolvedValue(certificateDetail())
      issueMock.mockResolvedValue(certificateDetail({ signatures: [signedSlot('OPERATIONS'), slotSignature('PLANT_DIRECTION'), slotSignature('LOGISTICS')] }))
      render(<CertificateScreen uuid="cer-1" />)
      const dialog = await openSignDialogAndSign()
      // No es la última: el botón dice solo "Firmar".
      expect(within(dialog).getByRole('button', { name: 'Firmar' })).toBeInTheDocument()
      await waitFor(() => expect(issueMock).toHaveBeenCalledWith('cer-1', expect.objectContaining({ slot: 'OPERATIONS' })))
      expect(await screen.findByText('Firma registrada como Operaciones. Faltan las firmas de Dirección de planta y Logística.')).toBeInTheDocument()
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
      expect(screen.getByRole('heading', { name: 'Borrador' })).toBeInTheDocument()
    })

    test('spec 029 US1-2 la tercera firma emite: número, PDF y las tres firmas en solo lectura', async () => {
      getMock.mockResolvedValue(certificateDetail({ signatures: [signedSlot('OPERATIONS'), signedSlot('PLANT_DIRECTION', 'Luis Mora', 'CC 80111222'), slotSignature('LOGISTICS')] }))
      issueMock.mockResolvedValue(issuedWithSignatures())
      render(<CertificateScreen uuid="cer-1" />)
      fireEvent.click(await screen.findByRole('button', { name: 'Firmar como Logística' }))
      const dialog = await screen.findByRole('dialog', { name: 'Firmar como Logística' })
      expect(dialog).toHaveTextContent('Es la última firma: al firmar se emite el certificado')
      expect(within(dialog).getByRole('button', { name: 'Firmar y emitir' })).toBeInTheDocument()
      fireEvent.click(within(dialog).getByRole('button', { name: 'Firmar y emitir' }))

      expect(await screen.findByRole('heading', { name: 'CER-2026-000001' })).toBeInTheDocument()
      expect(screen.getByText('Certificado emitido con el número CER-2026-000001.')).toBeInTheDocument()
      const signatures = screen.getByRole('region', { name: 'Firmas' })
      expect(signatures).toHaveTextContent('Firmada por Eva Díaz')
      expect(within(signatures).queryByRole('button', { name: /^Firmar como/ })).not.toBeInTheDocument()
      expect(screen.queryByRole('region', { name: 'Firma del responsable técnico' })).not.toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Descargar PDF' })).toBeInTheDocument()
    })

    test('spec 029 US1-4 un 403 queda en el diálogo', async () => {
      getMock.mockResolvedValue(certificateDetail())
      issueMock.mockRejectedValue(new ForbiddenError('No tiene permiso.'))
      render(<CertificateScreen uuid="cer-1" />)
      const dialog = await openSignDialogAndSign()
      expect(await within(dialog).findByText('No tiene permiso para firmar como Operaciones.')).toBeInTheDocument()
    })

    test('spec 029 US1-5 422 SLOT_ALREADY_SIGNED avisa y recarga', async () => {
      getMock.mockResolvedValueOnce(certificateDetail()).mockResolvedValue(certificateDetail({ signatures: [signedSlot('OPERATIONS', 'Otra Persona'), slotSignature('PLANT_DIRECTION'), slotSignature('LOGISTICS')] }))
      issueMock.mockRejectedValue(new ApiValidationError('Ya firmada.', { slot: ['La casilla ya está firmada.'] }, { code: 'SLOT_ALREADY_SIGNED' }))
      render(<CertificateScreen uuid="cer-1" />)
      await openSignDialogAndSign()
      expect(await screen.findByText('Otra persona ya firmó como Operaciones. Se cargó el certificado vigente.')).toBeInTheDocument()
      await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
      expect(await screen.findByText('Firmada por Otra Persona')).toBeInTheDocument()
    })

    test('spec 029 SOURCES_NOT_CONFIRMED en una firma parcial se explica', async () => {
      getMock.mockResolvedValue(certificateDetail())
      issueMock.mockRejectedValue(new ApiValidationError('x', { certificate: ['Hay fuentes anuladas o sin confirmar.'] }, { code: 'SOURCES_NOT_CONFIRMED' }))
      render(<CertificateScreen uuid="cer-1" />)
      await openSignDialogAndSign()
      expect(await screen.findByText('Hay fuentes anuladas o sin confirmar.')).toBeInTheDocument()
    })
  })

  describe('spec 029: contrato de firma actualizado', () => {
    beforeEach(() => {
      for (const mock of [getMock, issueMock, downloadMock, thirdPartyListMock]) mock.mockReset()
      thirdPartyListMock.mockResolvedValue([])
    })

    test('Clarification 15 el diálogo muestra quién firma; se envía casilla, trazo y content_hash', async () => {
      getMock.mockResolvedValue(certificateDetail({ content_hash: 'h-123' }))
      issueMock.mockResolvedValue(certificateDetail({ version: 3, signatures: [signedSlot('OPERATIONS'), slotSignature('PLANT_DIRECTION'), slotSignature('LOGISTICS')] }))
      render(<CertificateScreen uuid="cer-1" />)
      fireEvent.click(await screen.findByRole('button', { name: 'Firmar como Operaciones' }))
      const dialog = await screen.findByRole('dialog', { name: 'Firmar como Operaciones' })
      expect(within(dialog).getByText('Firma como: Ana Ruiz · CC 52123456')).toBeInTheDocument()
      expect(within(dialog).queryByRole('textbox')).not.toBeInTheDocument()
      fireEvent.click(within(dialog).getByRole('button', { name: 'Firmar' }))
      await waitFor(() =>
        expect(issueMock).toHaveBeenCalledWith('cer-1', { expected_version: 2, slot: 'OPERATIONS', signature: 'data:image/png;base64,TRAZO', content_hash: 'h-123' })
      )
    })

    test('code-review 4 cada firma parcial devuelve una versión nueva y la siguiente firma la usa', async () => {
      getMock.mockResolvedValue(certificateDetail())
      issueMock
        .mockResolvedValueOnce(certificateDetail({ version: 3, signatures: [signedSlot('OPERATIONS'), slotSignature('PLANT_DIRECTION'), slotSignature('LOGISTICS')] }))
        .mockResolvedValueOnce(certificateDetail({ version: 4, signatures: [signedSlot('OPERATIONS'), signedSlot('PLANT_DIRECTION'), slotSignature('LOGISTICS')] }))
      render(<CertificateScreen uuid="cer-1" />)
      await openSignDialogAndSign('Operaciones')
      await screen.findByText(/Firma registrada como Operaciones/)
      await openSignDialogAndSign('Dirección de planta')
      await waitFor(() => expect(issueMock).toHaveBeenCalledTimes(2))
      expect(issueMock.mock.calls[1][1]).toMatchObject({ expected_version: 3, slot: 'PLANT_DIRECTION' })
    })

    test('409 SIGNED_CONTENT_CHANGED avisa, recarga y dice qué firmas se descartaron', async () => {
      getMock.mockResolvedValueOnce(certificateDetail()).mockResolvedValue(certificateDetail({ version: 5 }))
      issueMock.mockRejectedValue(new ConflictError('Cambió.', { code: 'SIGNED_CONTENT_CHANGED', slots: ['OPERATIONS', 'LOGISTICS'] }))
      render(<CertificateScreen uuid="cer-1" />)
      await openSignDialogAndSign()
      expect(
        await screen.findByText(
          'El contenido del certificado cambió (fechas o método de tratamiento); revise y vuelva a firmar. Se descartaron las firmas de Operaciones y Logística.'
        )
      ).toBeInTheDocument()
      await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
      expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    })

    test('422 SIGNER_IDENTITY_REQUIRED pide completar la ficha de persona', async () => {
      getMock.mockResolvedValue(certificateDetail())
      issueMock.mockRejectedValue(new ApiValidationError('x', { signature: ['Sin documento.'] }, { code: 'SIGNER_IDENTITY_REQUIRED' }))
      render(<CertificateScreen uuid="cer-1" />)
      const dialog = await openSignDialogAndSign()
      expect(await within(dialog).findByRole('alert')).toHaveTextContent('Complete su ficha de persona con su documento para poder firmar.')
    })

    test('422 SIGNATURE_TRACE_INVALID avisa qué casillas quedaron libres y recarga', async () => {
      getMock.mockResolvedValueOnce(certificateDetail()).mockResolvedValue(certificateDetail({ version: 6 }))
      issueMock.mockRejectedValue(new ApiValidationError('x', { signature: ['Trazo.'] }, { code: 'SIGNATURE_TRACE_INVALID', slots: ['LOGISTICS'] }))
      render(<CertificateScreen uuid="cer-1" />)
      await openSignDialogAndSign()
      expect(await screen.findByText('La firma de Logística quedó libre: hay que volver a firmarla.')).toBeInTheDocument()
      await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
    })
  })
})
