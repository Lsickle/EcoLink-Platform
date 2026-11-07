import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { ReceptionBranchSelect } from './ReceptionBranchSelect'

const branches = [
  { id: 27, name: 'Planta Norte', organizationId: 5, isOwn: true },
  { id: 40, name: 'Planta Gestor Sur', organizationId: 9, isOwn: false },
]

describe('ReceptionBranchSelect (spec 010, FR-007)', () => {
  test('al abrirlo muestra de verdad las sedes como opciones, con las ajenas en solo lectura', async () => {
    render(<ReceptionBranchSelect branches={branches} value={27} onChange={vi.fn()} />)

    fireEvent.click(screen.getByRole('combobox', { name: 'Sede receptora' }))

    expect(await screen.findByRole('option', { name: 'Planta Norte' })).toBeInTheDocument()
    expect(await screen.findByRole('option', { name: 'Planta Gestor Sur (solo lectura)' })).toBeInTheDocument()
  })

  test('escoger una opción avisa el id de la sede', async () => {
    const onChange = vi.fn()
    render(<ReceptionBranchSelect branches={branches} value={27} onChange={onChange} />)

    fireEvent.click(screen.getByRole('combobox', { name: 'Sede receptora' }))
    const option = await screen.findByRole('option', { name: 'Planta Gestor Sur (solo lectura)' })
    await act(async () => {
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })

    await waitFor(() => expect(onChange).toHaveBeenCalledWith(40))
  })

  // Prueba en navegador (2026-11-07): "Sin sedes disponibles" salía mientras cargaba.
  test('mientras cargan las sedes dice "Cargando sedes…" y queda deshabilitado', () => {
    render(<ReceptionBranchSelect branches={[]} value={null} onChange={vi.fn()} isLoading />)

    const trigger = screen.getByRole('combobox', { name: 'Sede receptora' })
    expect(trigger).toBeDisabled()
    expect(trigger).toHaveTextContent('Cargando sedes…')
    expect(trigger).not.toHaveTextContent('Sin sedes disponibles')
  })

  test('sin sedes queda deshabilitado y lo dice', () => {
    render(<ReceptionBranchSelect branches={[]} value={null} onChange={vi.fn()} isLoading={false} />)

    const trigger = screen.getByRole('combobox', { name: 'Sede receptora' })
    expect(trigger).toBeDisabled()
    expect(trigger).toHaveTextContent('Sin sedes disponibles')
  })
})
