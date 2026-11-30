import { fireEvent, render, screen, within } from '@testing-library/react'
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

// Spec 021 (T020, US1 escenario 5, FR-007, FR-009) y spec 029 (Clarification 15):
// el nombre y el documento salen de la persona del usuario; ya no se escriben.
describe('CertificateSignDialog', () => {
  test('spec 029 Clarification 15 muestra quién firma en solo lectura, sin campos de nombre ni documento', () => {
    render(<CertificateSignDialog open isWorking={false} signerName="Ana Ruiz" signerDocument="CC 52123456" onCancel={vi.fn()} onSubmit={vi.fn()} />)
    const dialog = screen.getByRole('dialog', { name: 'Firmar y emitir el certificado' })
    expect(within(dialog).getByText('Firma como: Ana Ruiz · CC 52123456')).toBeInTheDocument()
    expect(within(dialog).queryByRole('textbox')).not.toBeInTheDocument()
    expect(within(dialog).queryByRole('combobox')).not.toBeInTheDocument()
  })

  test('spec 029 sin documento en la ficha lo advierte (el servidor responde SIGNER_IDENTITY_REQUIRED)', () => {
    render(<CertificateSignDialog open isWorking={false} signerName="Ana Ruiz" signerDocument={null} onCancel={vi.fn()} onSubmit={vi.fn()} />)
    expect(screen.getByText('Firma como: Ana Ruiz · sin documento')).toBeInTheDocument()
    expect(screen.getByText('Complete su ficha de persona con su documento para poder firmar.')).toBeInTheDocument()
  })

  test('spec 029 envía solo el trazo', () => {
    const onSubmit = vi.fn()
    render(<CertificateSignDialog open isWorking={false} signerName="Ana Ruiz" signerDocument="CC 52123456" onCancel={vi.fn()} onSubmit={onSubmit} />)
    fireEvent.click(screen.getByRole('button', { name: 'Firmar y emitir' }))
    expect(onSubmit).toHaveBeenCalledWith({ signature: 'data:image/png;base64,TRAZO' })
  })

  test('muestra el error de la firma (INVALID_SIGNATURE) junto al lienzo y el error general', () => {
    render(
      <CertificateSignDialog
        open
        isWorking={false}
        signerName="Ana"
        signerDocument="CC 1"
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
