import { act, fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { CertificateSignDialog } from './CertificateSignDialog'

// El lienzo real se prueba en manifest-loads/SignaturePad.test.tsx.
vi.mock('signature_pad', () => ({ default: class {} }))
vi.mock('../manifest-loads/SignaturePad', () => ({
  SignaturePad: (props: { roleLabel: string; onSave: (dataUrl: string) => void; error?: string | null; isSaving?: boolean; saveLabel?: string }) => (
    <div data-testid="signature-pad">
      <span>{`Lienzo de ${props.roleLabel}`}</span>
      {props.error && <p role="alert">{props.error}</p>}
      <button type="button" disabled={props.isSaving} onClick={() => props.onSave('data:image/png;base64,TRAZO')}>
        {props.saveLabel ?? 'Guardar firma'}
      </button>
    </div>
  ),
}))

async function chooseDocumentType(code: string) {
  fireEvent.click(screen.getByRole('combobox', { name: 'Tipo de documento' }))
  const listbox = await screen.findByRole('listbox')
  const option = within(listbox).getByRole('option', { name: code })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

// Spec 021 (T020, US1 escenario 5, FR-007, FR-009, Clarification 8).
describe('CertificateSignDialog (T020)', () => {
  test('aviso de inmutabilidad, nombre precargado y campos obligatorios', async () => {
    const onSubmit = vi.fn()
    render(<CertificateSignDialog open isWorking={false} defaultSignerName="Ana Ruiz" onCancel={vi.fn()} onSubmit={onSubmit} />)
    const dialog = screen.getByRole('dialog', { name: 'Firmar y emitir el certificado' })
    expect(within(dialog).getByText(/queda emitido, con su número de la serie CER y su PDF, y no se podrá modificar/)).toBeInTheDocument()
    expect(screen.getByLabelText('Nombre de quien firma')).toHaveValue('Ana Ruiz')
    expect(screen.getByText('Nombre de quien firma', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Tipo de documento', { selector: 'label' })).toHaveAttribute('data-required')
    expect(screen.getByText('Número de documento', { selector: 'label' })).toHaveAttribute('data-required')

    fireEvent.change(screen.getByLabelText('Nombre de quien firma'), { target: { value: '  ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Firmar y emitir' }))
    expect(await screen.findByText('Escriba el nombre de quien firma.')).toBeInTheDocument()
    expect(screen.getByText('Indique el tipo de documento.')).toBeInTheDocument()
    expect(screen.getByText('Escriba el número de documento.')).toBeInTheDocument()
    expect(onSubmit).not.toHaveBeenCalled()
  })

  test('con todo completo envía la firma y los datos recortados', async () => {
    const onSubmit = vi.fn()
    render(<CertificateSignDialog open isWorking={false} defaultSignerName="" onCancel={vi.fn()} onSubmit={onSubmit} />)
    fireEvent.change(screen.getByLabelText('Nombre de quien firma'), { target: { value: ' Ana Ruiz ' } })
    await chooseDocumentType('CC')
    fireEvent.change(screen.getByLabelText('Número de documento'), { target: { value: ' 52123456 ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Firmar y emitir' }))
    expect(onSubmit).toHaveBeenCalledWith({
      signature: 'data:image/png;base64,TRAZO',
      signer_name: 'Ana Ruiz',
      signer_document_type: 'CC',
      signer_document_number: '52123456',
    })
  })

  test('muestra el error de la firma (INVALID_SIGNATURE) junto al lienzo y el error general', () => {
    render(
      <CertificateSignDialog
        open
        isWorking={false}
        defaultSignerName="Ana"
        signatureError="La firma no es válida. Vuelva a firmar."
        error="No tiene permiso para firmar."
        onCancel={vi.fn()}
        onSubmit={vi.fn()}
      />
    )
    expect(within(screen.getByTestId('signature-pad')).getByRole('alert')).toHaveTextContent('La firma no es válida. Vuelva a firmar.')
    expect(screen.getByText('No tiene permiso para firmar.')).toBeInTheDocument()
  })
})
