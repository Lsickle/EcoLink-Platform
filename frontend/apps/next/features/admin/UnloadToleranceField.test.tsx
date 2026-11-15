import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { UnloadToleranceField } from './UnloadToleranceField'

const setToleranceMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return { ...actual, setOrganizationUnloadTolerance: (...args: unknown[]) => setToleranceMock(...args) }
})

// Spec 015 T038b (I1): la tolerancia va en texto con teclado decimal; Chromium
// en es-CO descartaba la coma de un `type="number"` ("2,5" → 25).
describe('UnloadToleranceField (T038b, I1)', () => {
  beforeEach(() => setToleranceMock.mockReset())

  function renderField(value: string | null = null) {
    const onSaved = vi.fn()
    render(<UnloadToleranceField organizationId={20} businessRoleId={3} roleLabel="Gestor" value={value} onSaved={onSaved} />)
    return { input: screen.getByLabelText('Tolerancia de descargue del Gestor (%)'), onSaved }
  }

  test('es un campo de texto decimal y precarga con coma', () => {
    const { input } = renderField('2.50')
    expect(input).toHaveAttribute('type', 'text')
    expect(input).toHaveAttribute('inputmode', 'decimal')
    expect(input).toHaveAttribute('autocomplete', 'off')
    expect(input).toHaveValue('2,5')
  })

  test('"2,5" se guarda como 2.5', async () => {
    setToleranceMock.mockResolvedValue({ unload_tolerance_percent: '2.50' })
    const { input, onSaved } = renderField()
    fireEvent.change(input, { target: { value: '2,5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar tolerancia del Gestor' }))
    await waitFor(() => expect(setToleranceMock).toHaveBeenCalledWith(20, 3, 2.5))
    expect(onSaved).toHaveBeenCalledWith('2.50')
  })

  test.each(['abc', '101', '2,555'])('"%s" muestra el error y no guarda', async (raw) => {
    const { input } = renderField()
    fireEvent.change(input, { target: { value: raw } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar tolerancia del Gestor' }))
    expect(await screen.findByText('Escriba un porcentaje entre 0 y 100, con máximo 2 decimales.')).toBeInTheDocument()
    expect(setToleranceMock).not.toHaveBeenCalled()
  })
})
