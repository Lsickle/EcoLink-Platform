import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { REVOKE_REASON_MAX, RevokeDialog } from './RevokeDialog'

function renderDialog(overrides: Partial<Parameters<typeof RevokeDialog>[0]> = {}) {
  const onSubmit = vi.fn()
  const onCancel = vi.fn()
  render(
    <RevokeDialog
      open
      certificateCode="CER-2026-000001"
      isWorking={false}
      error={null}
      onCancel={onCancel}
      onSubmit={onSubmit}
      {...overrides}
    />
  )
  return { onSubmit, onCancel, dialog: screen.getByRole('alertdialog', { name: 'Revocar el certificado CER-2026-000001' }) }
}

// Spec 021 (T034, US3, FR-020/FR-021, contracts §7).
describe('RevokeDialog (T034)', () => {
  test('avisa del borrador nuevo para la misma solicitud y de no incluir datos personales', () => {
    const { dialog } = renderDialog()
    expect(dialog).toHaveTextContent('Se generará un borrador nuevo para la misma solicitud')
    expect(dialog).toHaveTextContent('No incluya datos personales')
  })

  test('motivo obligatorio: vacío o solo espacios no envía', () => {
    const { dialog, onSubmit } = renderDialog()
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: '   ' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Revocar' }))
    expect(onSubmit).not.toHaveBeenCalled()
    expect(within(dialog).getByText('Escriba el motivo de la revocación.')).toBeInTheDocument()
  })

  test('contador de caracteres y envío del motivo recortado', () => {
    const { dialog, onSubmit } = renderDialog()
    const textbox = within(dialog).getByRole('textbox', { name: /Motivo/ })
    expect(textbox).toHaveAttribute('maxLength', String(REVOKE_REASON_MAX))
    fireEvent.change(textbox, { target: { value: '  Fecha de tratamiento errada  ' } })
    expect(dialog).toHaveTextContent(`31 / ${REVOKE_REASON_MAX}`)
    fireEvent.click(within(dialog).getByRole('button', { name: 'Revocar' }))
    expect(onSubmit).toHaveBeenCalledWith('Fecha de tratamiento errada')
  })

  test('muestra el error del servidor y deshabilita mientras trabaja', () => {
    const { dialog } = renderDialog({ error: 'No tiene permiso para realizar esta acción.', isWorking: true })
    expect(within(dialog).getByRole('alert')).toHaveTextContent('No tiene permiso para realizar esta acción.')
    expect(within(dialog).getByRole('button', { name: 'Revocar' })).toBeDisabled()
  })
})
