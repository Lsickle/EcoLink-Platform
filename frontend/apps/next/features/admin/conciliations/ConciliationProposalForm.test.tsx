import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { ConciliationProposalForm } from './ConciliationProposalForm'
import { conciliationDetail } from './conciliationTestFixtures'

const submitMock = vi.fn()
const onSubmitted = vi.fn()

function file(name: string, type: string, size = 1024) {
  const f = new File(['x'], name, { type })
  Object.defineProperty(f, 'size', { value: size })
  return f
}

function fill(quantity: string, reason = 'Pesaje de la báscula de salida') {
  fireEvent.change(screen.getByLabelText('Cantidad conciliada (kg)'), { target: { value: quantity } })
  fireEvent.change(screen.getByLabelText('Motivo'), { target: { value: reason } })
}

function submitButton(name = 'Abrir conciliación') {
  return screen.getByRole('button', { name })
}

// Spec 019 (T018, FR-005, FR-007, edge cases "Cantidades válidas" y
// "Propuesta igual a la rechazada", research R4).
describe('ConciliationProposalForm (spec 019, T018)', () => {
  beforeEach(() => {
    submitMock.mockReset()
    onSubmitted.mockReset()
    submitMock.mockResolvedValue({ conciliation: conciliationDetail(), warnings: [] })
  })

  test('cantidad y motivo obligatorios, marcados con asterisco', async () => {
    render(<ConciliationProposalForm mode="open" loadedWeightKg="520.000" submit={submitMock} onSubmitted={onSubmitted} />)
    expect(screen.getByLabelText('Cantidad conciliada (kg)')).toHaveAttribute('aria-required', 'true')
    expect(screen.getByLabelText('Motivo')).toHaveAttribute('aria-required', 'true')
    expect(screen.getByText('Cantidad conciliada (kg)')).toHaveAttribute('data-required', 'true')

    fireEvent.click(submitButton())
    expect(await screen.findByText('Escriba la cantidad conciliada en kg.')).toBeInTheDocument()
    expect(screen.getByText('Escriba el motivo de la propuesta.')).toBeInTheDocument()
    expect(submitMock).not.toHaveBeenCalled()
  })

  // H5 (revisión de seguridad): el motivo es visible para la otra parte e
  // inmutable; se advierte no incluir datos personales.
  test.each(['open', 'counter'] as const)('motivo (%s): advierte no incluir datos personales', (mode) => {
    render(
      <ConciliationProposalForm mode={mode} loadedWeightKg="520.000" rejectedQuantityKg="500.000" submit={submitMock} onSubmitted={onSubmitted} />
    )
    expect(screen.getByLabelText('Motivo')).toHaveAccessibleDescription(
      'No incluya datos personales (nombres, cédulas, teléfonos). La otra organización verá este motivo y no se puede borrar.'
    )
  })

  test('acepta la coma decimal y envía la cantidad con 3 decimales', async () => {
    render(<ConciliationProposalForm mode="open" loadedWeightKg="520.000" submit={submitMock} onSubmitted={onSubmitted} />)
    fill('480,5', '  Báscula de salida  ')
    fireEvent.click(submitButton())
    await waitFor(() =>
      expect(submitMock).toHaveBeenCalledWith({ quantityKg: '480.500', reason: 'Báscula de salida', evidence: [] })
    )
    await waitFor(() => expect(onSubmitted).toHaveBeenCalledTimes(1))
  })

  test.each([
    ['abc', 'Escriba un número válido, por ejemplo 1250,5.'],
    ['-1', 'La cantidad no puede ser negativa.'],
    ['10,1234', 'Use como máximo 3 decimales.'],
  ])('rechaza la cantidad %s', async (value, message) => {
    render(<ConciliationProposalForm mode="open" loadedWeightKg="520.000" submit={submitMock} onSubmitted={onSubmitted} />)
    fill(value)
    fireEvent.click(submitButton())
    expect(await screen.findByText(message)).toBeInTheDocument()
    expect(submitMock).not.toHaveBeenCalled()
  })

  test('cero es una cantidad válida', async () => {
    render(<ConciliationProposalForm mode="open" loadedWeightKg="520.000" submit={submitMock} onSubmitted={onSubmitted} />)
    fill('0')
    fireEvent.click(submitButton())
    await waitFor(() => expect(submitMock).toHaveBeenCalledWith(expect.objectContaining({ quantityKg: '0.000' })))
  })

  test('evidencias: hasta 5, PDF o imagen JPG/PNG/WebP, 10 MB cada una', async () => {
    render(<ConciliationProposalForm mode="open" loadedWeightKg="520.000" submit={submitMock} onSubmitted={onSubmitted} />)
    const input = screen.getByLabelText(/Evidencias/)

    fireEvent.change(input, { target: { files: [file('nota.txt', 'text/plain')] } })
    expect(await screen.findByText('«nota.txt» no es un PDF ni una imagen JPG, PNG o WebP.')).toBeInTheDocument()

    fireEvent.change(input, { target: { files: [file('grande.pdf', 'application/pdf', 11 * 1024 * 1024)] } })
    expect(await screen.findByText('«grande.pdf» supera el tamaño máximo de 10 MB.')).toBeInTheDocument()

    const six = Array.from({ length: 6 }, (_, i) => file(`acta-${i + 1}.pdf`, 'application/pdf'))
    fireEvent.change(input, { target: { files: six } })
    expect(await screen.findByText('Puede adjuntar como máximo 5 archivos.')).toBeInTheDocument()
    expect(screen.getByText('acta-5.pdf')).toBeInTheDocument()
    expect(screen.queryByText('acta-6.pdf')).not.toBeInTheDocument()

    fireEvent.click(screen.getByRole('button', { name: 'Quitar acta-1.pdf' }))
    expect(screen.queryByText('acta-1.pdf')).not.toBeInTheDocument()

    fill('480')
    fireEvent.click(submitButton())
    await waitFor(() => expect(submitMock).toHaveBeenCalled())
    expect((submitMock.mock.calls[0]![0] as { evidence: File[] }).evidence.map((f) => f.name)).toEqual([
      'acta-2.pdf',
      'acta-3.pdf',
      'acta-4.pdf',
      'acta-5.pdf',
    ])
  })

  test('ABOVE_LOADED: avisa sin bloquear y continúa al confirmar', async () => {
    submitMock.mockResolvedValue({ conciliation: conciliationDetail(), warnings: ['ABOVE_LOADED'] })
    render(<ConciliationProposalForm mode="open" loadedWeightKg="520.000" submit={submitMock} onSubmitted={onSubmitted} />)
    fill('600')
    expect(screen.getByText(/Es mayor que lo cargado \(520 kg\)/)).toBeInTheDocument()
    fireEvent.click(submitButton())
    expect(await screen.findByText(/La propuesta quedó registrada/)).toBeInTheDocument()
    expect(screen.getByRole('status')).toHaveTextContent('mayor que lo cargado')
    expect(onSubmitted).not.toHaveBeenCalled()
    fireEvent.click(screen.getByRole('button', { name: 'Continuar' }))
    expect(onSubmitted).toHaveBeenCalledWith({ conciliation: expect.any(Object), warnings: ['ABOVE_LOADED'] })
  })

  test('contrapropuesta: explica el rechazo y bloquea la cantidad rechazada', async () => {
    render(
      <ConciliationProposalForm
        mode="counter"
        loadedWeightKg="520.000"
        rejectedQuantityKg="480.000"
        rejectedOrganizationName="Transportes Andes"
        submit={submitMock}
        onSubmitted={onSubmitted}
        onCancel={() => {}}
      />
    )
    expect(screen.getByText(/Rechaza la propuesta de Transportes Andes \(480 kg\)/)).toBeInTheDocument()
    fill('480,000')
    fireEvent.click(submitButton('Rechazar y contraproponer'))
    expect(await screen.findByText('La contrapropuesta debe ser distinta de la cantidad que rechaza (480 kg).')).toBeInTheDocument()
    expect(submitMock).not.toHaveBeenCalled()

    fill('470')
    fireEvent.click(submitButton('Rechazar y contraproponer'))
    await waitFor(() => expect(submitMock).toHaveBeenCalledWith(expect.objectContaining({ quantityKg: '470.000' })))
  })

  test('muestra el mensaje del servidor si el envío falla y el padre no lo maneja', async () => {
    submitMock.mockRejectedValue(
      new ApiValidationError('No válido', { quantity_kg: ['La cantidad es igual a la rechazada.'] }, { code: 'SAME_AS_REJECTED' })
    )
    const onError = vi.fn().mockReturnValue(false)
    render(<ConciliationProposalForm mode="open" loadedWeightKg="520.000" submit={submitMock} onSubmitted={onSubmitted} onError={onError} />)
    fill('480')
    fireEvent.click(submitButton())
    expect(await screen.findByText('La cantidad es igual a la rechazada.')).toBeInTheDocument()
    expect(onError).toHaveBeenCalled()
  })

  // Spec 019 (T028, US3, FR-011): una sola parte, evidencia obligatoria.
  describe('una sola parte (T028)', () => {
    function renderSingle(onError?: (error: unknown) => boolean) {
      render(
        <ConciliationProposalForm
          mode="open"
          singleParty
          loadedWeightKg="520.000"
          submit={submitMock}
          onSubmitted={onSubmitted}
          onError={onError}
        />
      )
    }

    test('H5: el motivo advierte que queda en el historial, sin mencionar a la otra organización', () => {
      renderSingle()
      expect(screen.getByLabelText('Motivo')).toHaveAccessibleDescription(
        'No incluya datos personales (nombres, cédulas, teléfonos). Este motivo queda en el historial y no se puede borrar.'
      )
    })

    test('botón "Registrar cantidad conciliada" y evidencia obligatoria', async () => {
      renderSingle()
      const input = screen.getByLabelText(/Evidencias/)
      expect(input).toHaveAttribute('aria-required', 'true')
      expect(screen.getByText(/^Evidencias/)).toHaveAttribute('data-required', 'true')
      expect(screen.queryByRole('button', { name: 'Abrir conciliación' })).not.toBeInTheDocument()

      fill('480')
      fireEvent.click(submitButton('Registrar cantidad conciliada'))
      expect(await screen.findByText('Adjunte al menos una evidencia (PDF o imagen) que respalde la cantidad.')).toBeInTheDocument()
      expect(submitMock).not.toHaveBeenCalled()

      fireEvent.change(input, { target: { files: [file('comprobante.pdf', 'application/pdf')] } })
      expect(screen.queryByText('Adjunte al menos una evidencia (PDF o imagen) que respalde la cantidad.')).not.toBeInTheDocument()
      fireEvent.click(submitButton('Registrar cantidad conciliada'))
      await waitFor(() =>
        expect(submitMock).toHaveBeenCalledWith({ quantityKg: '480.000', reason: 'Pesaje de la báscula de salida', evidence: [expect.any(File)] })
      )
    })

    test('422 EVIDENCE_REQUIRED del servidor: se muestra junto a las evidencias', async () => {
      submitMock.mockRejectedValue(
        new ApiValidationError('No válido', { evidence: ['Adjunte al menos un archivo.'] }, { code: 'EVIDENCE_REQUIRED' })
      )
      renderSingle(() => false)
      fill('480')
      fireEvent.change(screen.getByLabelText(/Evidencias/), { target: { files: [file('comprobante.pdf', 'application/pdf')] } })
      fireEvent.click(submitButton('Registrar cantidad conciliada'))
      expect(await screen.findByText('Adjunte al menos un archivo.')).toBeInTheDocument()
      expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    })
  })
})
