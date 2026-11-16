import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, ForbiddenError } from 'app/features/admin/api'
import { ManifestSigningPanel } from './ManifestSigningPanel'
import { CONTENT_HASH, DOCUMENT_HASH, manifestDetail, signature, signedManifest } from './manifestTestFixtures'

const createSignatureMock = vi.fn()
const downloadPdfMock = vi.fn()
const searchContactsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    createManifestLoadSignature: (...args: unknown[]) => createSignatureMock(...args),
    downloadManifestLoadPdf: (...args: unknown[]) => downloadPdfMock(...args),
    searchContacts: (...args: unknown[]) => searchContactsMock(...args),
  }
})

// El lienzo real (signature_pad) se prueba en SignaturePad.test.tsx; aquí
// basta un doble que "firma" y muestra el error que recibe.
vi.mock('signature_pad', () => ({ default: class {} }))
vi.mock('./SignaturePad', () => ({
  SignaturePad: (props: { roleLabel: string; onSave: (dataUrl: string) => void; error?: string | null; isSaving?: boolean }) => (
    <div data-testid="signature-pad">
      <span>{`Lienzo de ${props.roleLabel}`}</span>
      {props.error && <p role="alert">{props.error}</p>}
      <button type="button" disabled={props.isSaving} onClick={() => props.onSave('data:image/png;base64,TRAZO')}>
        Guardar firma
      </button>
    </div>
  ),
}))

const representativeDone = manifestDetail({
  version: 2,
  status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
  signatures: [signature()],
  next_signer: 'DRIVER',
})

describe('ManifestSigningPanel en sitio (T071, FR-005 a FR-007)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    searchContactsMock.mockResolvedValue({
      data: [{ id: 40, first_name: 'María', last_name: 'Gómez', document_number: '52987654', email: null, position_title: 'Coordinadora HSE' }],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 10,
    })
  })

  test('paso del encargado: vista previa, contacto obligatorio y payload con person_id y expected_version', async () => {
    createSignatureMock.mockResolvedValue({ manifest_load: representativeDone })
    render(<ManifestSigningPanel manifest={manifestDetail()} onSigned={vi.fn()} />)

    expect(screen.getByRole('region', { name: 'Vista previa del manifiesto MAN-2026-000123' })).toBeInTheDocument()
    // Prueba en navegador (390 px): ni el panel ni el fieldset (min-width:
    // min-content por defecto) se ensanchan con la tabla o el lienzo.
    const panel = screen.getByRole('region', { name: 'Firma del manifiesto MAN-2026-000123' })
    expect(panel.className).toContain('min-w-0')
    expect(panel.className).toContain('max-w-full')
    expect(panel.querySelector('fieldset')!.className).toContain('min-w-0')
    expect(screen.getByText('Contacto del Generador', { selector: 'label' })).toHaveAttribute('data-required')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(await screen.findByText('Elija el contacto del Generador o marque «No está registrado como contacto».')).toBeInTheDocument()
    expect(createSignatureMock).not.toHaveBeenCalled()

    fireEvent.change(screen.getByLabelText('Contacto del Generador'), { target: { value: 'María' } })
    await waitFor(() => expect(searchContactsMock).toHaveBeenCalledWith(expect.objectContaining({ transportScheduleId: 3301 })))
    fireEvent.click(await screen.findByText(/María Gómez/))
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))

    await waitFor(() =>
      expect(createSignatureMock).toHaveBeenCalledWith(77, {
        role: 'GENERATOR_REPRESENTATIVE',
        expected_version: 1,
        content_hash: CONTENT_HASH,
        person_id: 40,
        signature_png: 'data:image/png;base64,TRAZO',
      })
    )
    // Sigue con el conductor (FR-005).
    expect(await screen.findByText('Lienzo de conductor')).toBeInTheDocument()
  })

  test('"No está registrado como contacto": nombre, tipo (Select con la lista cerrada) y documento obligatorios', async () => {
    createSignatureMock.mockResolvedValue({ manifest_load: representativeDone })
    render(<ManifestSigningPanel manifest={manifestDetail()} onSigned={vi.fn()} />)

    fireEvent.click(screen.getByRole('checkbox', { name: 'No está registrado como contacto' }))
    expect(screen.queryByLabelText('Contacto del Generador')).not.toBeInTheDocument()
    expect(screen.getByText('Nombre de quien firma', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Tipo de documento', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Número de documento', { selector: 'label' })).toHaveAttribute('data-required')

    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(await screen.findByText('Escriba el nombre de quien firma.')).toBeInTheDocument()
    expect(screen.getByText('Indique el tipo de documento.')).toBeInTheDocument()
    expect(screen.getByText('Escriba el número de documento.')).toBeInTheDocument()
    expect(createSignatureMock).not.toHaveBeenCalled()

    // El Select muestra sus opciones (bug recurrente de Selects vacíos).
    fireEvent.click(screen.getByRole('combobox', { name: 'Tipo de documento' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual(['CC', 'CE', 'TI', 'PA', 'PEP', 'PPT', 'NIT'])
    const ce = within(listbox).getByRole('option', { name: 'CE' })
    await act(async () => {
      fireEvent.pointerDown(ce)
      fireEvent.click(ce)
    })
    expect(screen.getByRole('combobox', { name: 'Tipo de documento' })).toHaveTextContent('CE')

    fireEvent.change(screen.getByLabelText('Nombre de quien firma'), { target: { value: 'Ana Ruiz' } })
    fireEvent.change(screen.getByLabelText('Número de documento'), { target: { value: '52123456' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))

    await waitFor(() => expect(createSignatureMock).toHaveBeenCalled())
    const payload = createSignatureMock.mock.calls[0]![1]
    expect(payload).toEqual({
      role: 'GENERATOR_REPRESENTATIVE',
      expected_version: 1,
      content_hash: CONTENT_HASH,
      signer_name: 'Ana Ruiz',
      signer_document_type: 'CE',
      signer_document_number: '52123456',
      signature_png: 'data:image/png;base64,TRAZO',
    })
    expect(payload).not.toHaveProperty('person_id')
    // P8: al no registrado no se le pide correo.
    expect(screen.queryByLabelText(/correo/i)).not.toBeInTheDocument()
  })

  test('paso del conductor: nombre y documento de solo lectura; se retoma ahí si next_signer = DRIVER', async () => {
    const onSigned = vi.fn()
    createSignatureMock.mockResolvedValue({ manifest_load: signedManifest() })
    render(<ManifestSigningPanel manifest={representativeDone} onSigned={onSigned} />)

    expect(screen.queryByLabelText('Contacto del Generador')).not.toBeInTheDocument()
    const driver = screen.getByRole('group', { name: 'Conductor' })
    expect(within(driver).getByText('Pedro Gómez')).toBeInTheDocument()
    expect(within(driver).getByText('CC 1012345')).toBeInTheDocument()
    expect(within(driver).queryByRole('textbox')).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    await waitFor(() =>
      expect(createSignatureMock).toHaveBeenCalledWith(77, {
        role: 'DRIVER',
        expected_version: 2,
        content_hash: CONTENT_HASH,
        signature_png: 'data:image/png;base64,TRAZO',
      })
    )

    // Al final: "Firmado", la huella y "Descargar PDF".
    expect(await screen.findByText('Firmado')).toBeInTheDocument()
    expect(screen.getByText(DOCUMENT_HASH.slice(0, 8), { exact: false })).toBeInTheDocument()
    expect(onSigned).toHaveBeenCalledWith(expect.objectContaining({ status: { code: 'SIGNED', name: 'Firmado' } }))
    fireEvent.click(screen.getByRole('button', { name: 'Descargar PDF' }))
    expect(downloadPdfMock).toHaveBeenCalledWith(77, 'MAN-2026-000123')
  })

  test('un 422 de signature_png se muestra junto al lienzo', async () => {
    createSignatureMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { signature_png: ['Dibuje la firma dentro del recuadro.'] }))
    render(<ManifestSigningPanel manifest={representativeDone} onSigned={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    const pad = screen.getByTestId('signature-pad')
    expect(await within(pad).findByText('Dibuje la firma dentro del recuadro.')).toBeInTheDocument()
  })

  test('un 422 de rol se muestra como aviso general', async () => {
    createSignatureMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { role: ['Primero firma el encargado del Generador.'] }))
    render(<ManifestSigningPanel manifest={representativeDone} onSigned={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(await screen.findByText('Primero firma el encargado del Generador.')).toBeInTheDocument()
  })

  test('409 → "El manifiesto cambió, recargue" con botón para recargar', async () => {
    const onReload = vi.fn()
    createSignatureMock.mockRejectedValue(new ConflictError('El manifiesto cambió.', { manifest_load: { id: 77 } }))
    render(<ManifestSigningPanel manifest={representativeDone} onSigned={vi.fn()} onReload={onReload} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(await screen.findByText(/El manifiesto cambió, recargue/)).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Recargar' }))
    expect(onReload).toHaveBeenCalled()
  })
})

// Decisión del usuario 2026-11-10, cuarta ronda (plan.md): la firma remota va
// solo a nombre propio (el firmante es el usuario autenticado) y lleva
// siempre la huella del contenido que se está viendo (B2).
describe('ManifestSigningPanel remoto (T073, FR-020, P9, cuarta y quinta ronda)', () => {
  const remote = manifestDetail({
    signing_mode: 'REMOTE',
    signer_defaults: { person_id: 3301, signer_name: 'María López', signer_document_type: 'CC', signer_document_number: '52111222' },
    permissions: { can_sign: true, signable_roles: ['GENERATOR_REPRESENTATIVE'], can_resend: false, can_download: false },
  })

  beforeEach(() => vi.clearAllMocks())

  // T072 (aclaración 34): sin recorrido firma el conductor o el auxiliar de la programación.
  test('sin recorrido: pendiente del transportador "de la programación"', () => {
    render(
      <ManifestSigningPanel
        manifest={{
          ...remote,
          transport_route_stop_id: null,
          status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
          next_signer: 'DRIVER',
          permissions: { ...remote.permissions, can_sign: false },
        }}
        onSigned={vi.fn()}
      />
    )
    expect(screen.getByText('Pendiente de la firma del transportador (conductor o auxiliar)')).toBeInTheDocument()
    expect(screen.getByText('El conductor o el auxiliar de la programación firma en sitio, desde su cuenta.')).toBeInTheDocument()
  })

  test('solo el paso del encargado, a nombre propio: nombre y documento de solo lectura, sin contacto ni persona nueva', () => {
    render(<ManifestSigningPanel manifest={remote} onSigned={vi.fn()} />)
    expect(screen.getByText('Está firmando de forma remota como encargado del Generador')).toBeInTheDocument()
    expect(screen.queryByLabelText('Contacto del Generador')).not.toBeInTheDocument()
    expect(screen.queryByRole('checkbox', { name: 'No está registrado como contacto' })).not.toBeInTheDocument()
    expect(screen.queryByRole('group', { name: 'Conductor' })).not.toBeInTheDocument()
    const signer = screen.getByRole('group', { name: 'Firmante' })
    expect(within(signer).getByText('María López')).toBeInTheDocument()
    expect(within(signer).getByText('CC 52111222')).toBeInTheDocument()
    expect(within(signer).queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('combobox', { name: 'Tipo de documento' })).not.toBeInTheDocument()
  })

  // Quinta ronda: el modo lo dice `signing_mode`, no `signable_roles`.
  test('el modo sale de signing_mode aunque signable_roles traiga los dos roles', () => {
    render(
      <ManifestSigningPanel
        manifest={{ ...remote, permissions: { ...remote.permissions, signable_roles: ['GENERATOR_REPRESENTATIVE', 'DRIVER'] } }}
        onSigned={vi.fn()}
      />
    )
    expect(screen.getByText('Está firmando de forma remota como encargado del Generador')).toBeInTheDocument()
    expect(screen.queryByLabelText('Contacto del Generador')).not.toBeInTheDocument()
  })

  test('envía siempre person_id propio y la huella del contenido; nunca campos libres ni capture_mode', async () => {
    createSignatureMock.mockResolvedValue({
      manifest_load: {
        ...representativeDone,
        signatures: [signature({ capture_mode: 'REMOTE' })],
        signing_mode: 'REMOTE',
        permissions: remote.permissions,
      },
    })
    render(<ManifestSigningPanel manifest={remote} onSigned={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    await waitFor(() => expect(createSignatureMock).toHaveBeenCalled())
    const payload = createSignatureMock.mock.calls[0]![1]
    expect(payload).toEqual({
      role: 'GENERATOR_REPRESENTATIVE',
      expected_version: 1,
      content_hash: CONTENT_HASH,
      person_id: 3301,
      signature_png: 'data:image/png;base64,TRAZO',
    })
    expect(payload).not.toHaveProperty('signer_name')
    expect(payload).not.toHaveProperty('capture_mode')
    // Al terminar: pendiente del conductor, que firma solo en sitio.
    // T072: el transportador firma con el conductor o el auxiliar (aclaración 31).
    expect(await screen.findByText('Pendiente de la firma del transportador (conductor o auxiliar)')).toBeInTheDocument()
    expect(screen.getByText('El conductor o el auxiliar del recorrido firma en sitio, con el transportador.')).toBeInTheDocument()
    expect(screen.queryByText('Lienzo de conductor')).not.toBeInTheDocument()
  })

  test('muestra solo los datos que tiene la persona del usuario', () => {
    render(
      <ManifestSigningPanel
        manifest={{ ...remote, signer_defaults: { person_id: 3301, signer_name: 'María López', signer_document_type: null, signer_document_number: null } }}
        onSigned={vi.fn()}
      />
    )
    const signer = screen.getByRole('group', { name: 'Firmante' })
    expect(within(signer).getByText('María López')).toBeInTheDocument()
    expect(within(signer).queryByText(/CC/)).not.toBeInTheDocument()
  })

  // Quinta ronda: `person_id` es opcional; el servidor usa la persona del
  // usuario y responde 422 en `person_id` si no tiene o es otra.
  test('sin persona en signer_defaults firma sin person_id ni campos libres, y muestra el 422 de person_id', async () => {
    createSignatureMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', { person_id: ['Su usuario no tiene una persona asociada para firmar.'] })
    )
    render(<ManifestSigningPanel manifest={{ ...remote, signer_defaults: null }} onSigned={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    await waitFor(() => expect(createSignatureMock).toHaveBeenCalled())
    const payload = createSignatureMock.mock.calls[0]![1]
    expect(payload).toEqual({
      role: 'GENERATOR_REPRESENTATIVE',
      expected_version: 1,
      content_hash: CONTENT_HASH,
      signature_png: 'data:image/png;base64,TRAZO',
    })
    expect(await screen.findByText('Su usuario no tiene una persona asociada para firmar.')).toBeInTheDocument()
  })

  test('signing_mode null: sin controles de firma', () => {
    render(<ManifestSigningPanel manifest={{ ...remote, signing_mode: null }} onSigned={vi.fn()} />)
    expect(screen.queryByRole('button', { name: 'Guardar firma' })).not.toBeInTheDocument()
    expect(screen.getByText('No puede firmar este manifiesto.')).toBeInTheDocument()
  })

  test('403 → "No tiene permiso para firmar este manifiesto"', async () => {
    createSignatureMock.mockRejectedValue(new ForbiddenError('This action is unauthorized.'))
    render(<ManifestSigningPanel manifest={remote} onSigned={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(await screen.findByText('No tiene permiso para firmar este manifiesto')).toBeInTheDocument()
  })

  test('409 → aviso de recarga', async () => {
    createSignatureMock.mockRejectedValue(new ConflictError('Versión distinta.'))
    render(<ManifestSigningPanel manifest={remote} onSigned={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(await screen.findByText(/El manifiesto cambió, recargue/)).toBeInTheDocument()
  })
})

// Spec 014 (US6, T067, T068, T069, aclaraciones 31 y 32, contracts §5).
describe('ManifestSigningPanel: firma del transportador (spec 014, US6)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  test('el Auxiliar firma en sitio con SUS datos de solo lectura (carrier_signer), no los del conductor del manifiesto', async () => {
    createSignatureMock.mockResolvedValue({ manifest_load: signedManifest() })
    render(
      <ManifestSigningPanel
        manifest={{
          ...representativeDone,
          carrier_signer: { capture_mode: 'ON_SITE', signer_capacity: 'AUXILIAR', signer_name: 'Luis Rojas', signer_document_type: 'CC', signer_document_number: '80111222' },
        }}
        onSigned={vi.fn()}
      />
    )
    expect(screen.getByText('Paso 2 de 2 · Auxiliar')).toBeInTheDocument()
    const signer = screen.getByRole('group', { name: 'Auxiliar' })
    expect(within(signer).getByText('Luis Rojas')).toBeInTheDocument()
    expect(within(signer).getByText('CC 80111222')).toBeInTheDocument()
    expect(within(signer).queryByText('Pedro Gómez')).not.toBeInTheDocument()
    expect(within(signer).queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.getByText('Lienzo de auxiliar')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    await waitFor(() => expect(createSignatureMock).toHaveBeenCalledWith(77, expect.objectContaining({ role: 'DRIVER', content_hash: CONTENT_HASH })))
    const payload = createSignatureMock.mock.calls[0]![1]
    expect(payload).not.toHaveProperty('signer_name')
    expect(payload).not.toHaveProperty('capture_mode')
  })

  const replacementForLogistics = manifestDetail({
    version: 2,
    status: { code: 'PARTIALLY_SIGNED', name: 'Parcialmente firmado' },
    signatures: [signature()],
    next_signer: 'DRIVER',
    signing_mode: 'REMOTE',
    replaces: { id: 70, manifest_number: 'MAN-2026-000120' } as never,
    carrier_signer: { capture_mode: 'REMOTE', signer_capacity: null, signer_name: 'Andrea Rojas', signer_document_type: 'CC', signer_document_number: '52999000' },
    permissions: { can_sign: true, signable_roles: ['DRIVER'], can_resend: false, can_download: false },
  })

  test('Logística en un reemplazo: firma remota del transportador a su nombre', async () => {
    createSignatureMock.mockResolvedValue({ manifest_load: signedManifest() })
    render(<ManifestSigningPanel manifest={replacementForLogistics} onSigned={vi.fn()} />)
    expect(screen.getByText('Está firmando de forma remota como transportador')).toBeInTheDocument()
    const signer = screen.getByRole('group', { name: 'Firmante' })
    expect(within(signer).getByText('Andrea Rojas')).toBeInTheDocument()
    expect(within(signer).getByText('CC 52999000')).toBeInTheDocument()
    expect(screen.queryByText(/encargado del Generador/)).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    await waitFor(() =>
      expect(createSignatureMock).toHaveBeenCalledWith(77, { role: 'DRIVER', expected_version: 2, content_hash: CONTENT_HASH, signature_png: 'data:image/png;base64,TRAZO' })
    )
  })

  test('Logística en un reemplazo, falta el encargado: no ofrece firmar al encargado', () => {
    render(
      <ManifestSigningPanel
        manifest={{ ...replacementForLogistics, version: 1, status: { code: 'GENERATED', name: 'Generado' }, signatures: [], next_signer: 'GENERATOR_REPRESENTATIVE', permissions: { ...replacementForLogistics.permissions, can_sign: false } }}
        onSigned={vi.fn()}
      />
    )
    expect(screen.getByText('Pendiente de la firma del encargado del Generador')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Guardar firma' })).not.toBeInTheDocument()
    expect(screen.queryByText('Está firmando de forma remota como encargado del Generador')).not.toBeInTheDocument()
  })

  // T061b (M7, aclaraciones 32 y 35): tras la firma remota del encargado en un
  // reemplazo, el texto no dice solo "firma en sitio": también puede firmar
  // Logística de forma remota.
  test('reemplazo: el Generador que ya firmó ve que el transportador firma en sitio o Logística de forma remota', () => {
    render(
      <ManifestSigningPanel
        manifest={{ ...replacementForLogistics, carrier_signer: null, permissions: { can_sign: false, signable_roles: [], can_resend: false, can_download: false } }}
        onSigned={vi.fn()}
      />
    )
    expect(screen.getByText('Pendiente de la firma del transportador (conductor o auxiliar)')).toBeInTheDocument()
    expect(
      screen.getByText('Es un manifiesto de reemplazo: lo firma en sitio el conductor o el auxiliar, o Logística del transportador de forma remota.')
    ).toBeInTheDocument()
    expect(screen.queryByText('El conductor o el auxiliar del recorrido firma en sitio, con el transportador.')).not.toBeInTheDocument()
  })

  test('422 REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED se muestra como aviso general', async () => {
    // Spec 016 (aclaraciones 5 y 18): mensaje de `ManifestLoadSignatureService` tras la 016.
    const message =
      'La firma remota del transportador solo se permite en un manifiesto que se volvió a generar por una corrección o que quedó pendiente al reasignar el recorrido (transbordo o cambio de tripulación). Este manifiesto lo firma en el punto el conductor o el auxiliar del recorrido.'
    createSignatureMock.mockRejectedValue(new ApiValidationError('Datos inválidos.', { role: [message] }, { code: 'REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED', errors: { role: [message] } }))
    render(<ManifestSigningPanel manifest={replacementForLogistics} onSigned={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(await screen.findByRole('alert')).toHaveTextContent(message)
  })

  test('403 al firmar como transportador', async () => {
    createSignatureMock.mockRejectedValue(new ForbiddenError('No autorizado.'))
    render(<ManifestSigningPanel manifest={replacementForLogistics} onSigned={vi.fn()} />)
    fireEvent.click(screen.getByRole('button', { name: 'Guardar firma' }))
    expect(await screen.findByText(/No tiene permiso para firmar este manifiesto/)).toBeInTheDocument()
  })
})
