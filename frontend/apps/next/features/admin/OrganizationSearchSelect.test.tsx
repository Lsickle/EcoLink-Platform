import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, test, vi } from 'vitest'
import type { OrganizationSearchResult } from 'app/features/admin/api'
import { OrganizationSearchSelect } from './OrganizationSearchSelect'

const searchOrganizationsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    searchOrganizations: (...args: unknown[]) => searchOrganizationsMock(...args),
  }
})

function page(data: OrganizationSearchResult[]) {
  return { data, current_page: 1, last_page: 1, total: data.length, per_page: 10 }
}

const ecotrata = { id: 3, legal_name: 'Gestión Ambiental Integral EcoTrata S.A.S.', tax_id: '900234567' }
const empresaGenerador = { id: 5, legal_name: 'EmpresaGenerador', tax_id: '1111111' }

function renderSelect(onSelect = vi.fn()) {
  render(
    <OrganizationSearchSelect
      label="Organización"
      htmlId="org"
      selectedId={null}
      selectedLabel={null}
      onSelect={onSelect}
      onClear={vi.fn()}
    />
  )
  return onSelect
}

// Bug reportado por el usuario (2026-11-03, Crear Contacto como staff): a
// veces la organización no quedaba seleccionada al hacer clic, casi siempre
// con "EmpresaGenerador".
describe('OrganizationSearchSelect', () => {
  afterEach(() => {
    searchOrganizationsMock.mockReset()
  })

  // Causa 1: al presionar la opción el input perdía el foco y la lista se
  // cerraba a los 150 ms; si el clic duraba más, nunca llegaba el `click`.
  test('pressing an option keeps the input focused, so a slow click still selects it', async () => {
    searchOrganizationsMock.mockResolvedValue(page([ecotrata, empresaGenerador]))
    const onSelect = renderSelect()

    fireEvent.focus(screen.getByLabelText('Organización'))
    const option = await screen.findByRole('button', { name: /EmpresaGenerador/ })

    expect(fireEvent.mouseDown(option)).toBe(false) // preventDefault: no hay blur
    fireEvent.click(option)

    expect(onSelect).toHaveBeenCalledWith(empresaGenerador)
  })

  // Causa 2: cada tecla dispara otra búsqueda sin cancelar la anterior; una
  // respuesta vieja que llega tarde reemplazaba la lista bajo el cursor.
  test('ignores a stale response that arrives after a newer one', async () => {
    const pending = new Map<string | undefined, (value: unknown) => void>()
    searchOrganizationsMock.mockImplementation(
      ({ q }: { q?: string }) => new Promise((resolve) => pending.set(q, resolve))
    )
    renderSelect()
    const input = screen.getByLabelText('Organización')

    fireEvent.change(input, { target: { value: 'e' } })
    await waitFor(() => expect(pending.has('e')).toBe(true))
    fireEvent.change(input, { target: { value: 'empresa' } })
    await waitFor(() => expect(pending.has('empresa')).toBe(true))

    await act(async () => pending.get('empresa')!(page([empresaGenerador])))
    await act(async () => pending.get('e')!(page([ecotrata, empresaGenerador])))

    expect(screen.getByRole('button', { name: /EmpresaGenerador/ })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /EcoTrata/ })).not.toBeInTheDocument()
  })
})
