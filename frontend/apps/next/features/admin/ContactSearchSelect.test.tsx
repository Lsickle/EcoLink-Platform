import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { ContactSearchSelect } from './ContactSearchSelect'

const searchContactsMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    searchContacts: (...args: unknown[]) => searchContactsMock(...args),
  }
})

const emptyPage = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 10 }

describe('ContactSearchSelect', () => {
  beforeEach(() => {
    searchContactsMock.mockResolvedValue(emptyPage)
  })

  afterEach(() => {
    searchContactsMock.mockReset()
  })

  // Gap de UX documentado: sin el cargo visible, el usuario no puede
  // distinguir quién tiene el cargo "Conductor" al buscar un contacto para
  // registrar Personal de Transporte (ver CreateTransportPersonnelForm.tsx).
  test('shows the position_title alongside name and document when present', async () => {
    searchContactsMock.mockResolvedValue({
      data: [
        { id: 42, first_name: 'Juan', last_name: 'Pérez', document_number: '123456', email: null, position_title: 'Conductor' },
      ],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 10,
    })
    render(
      <ContactSearchSelect
        label="Contacto"
        htmlId="contact"
        selectedId={null}
        selectedLabel={null}
        onSelect={() => {}}
        onClear={() => {}}
      />
    )

    fireEvent.change(screen.getByLabelText('Contacto'), { target: { value: 'Juan' } })

    expect(await screen.findByText(/Juan Pérez/)).toBeInTheDocument()
    expect(screen.getByText(/123456/)).toBeInTheDocument()
    expect(screen.getByText(/Conductor/)).toBeInTheDocument()
  })

  test('shows a fallback when position_title is null', async () => {
    searchContactsMock.mockResolvedValue({
      data: [
        { id: 7, first_name: 'Ana', last_name: 'Ríos', document_number: '999', email: null, position_title: null },
      ],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 10,
    })
    render(
      <ContactSearchSelect
        label="Contacto"
        htmlId="contact"
        selectedId={null}
        selectedLabel={null}
        onSelect={() => {}}
        onClear={() => {}}
      />
    )

    fireEvent.change(screen.getByLabelText('Contacto'), { target: { value: 'Ana' } })

    expect(await screen.findByText(/Ana Ríos/)).toBeInTheDocument()
    expect(screen.getByText(/Sin cargo registrado/)).toBeInTheDocument()
  })

  // Corrección de UX confirmada por el usuario, 2026-08-13: antes el campo
  // se quedaba vacío hasta escribir algo, obligando a ya saber el nombre
  // exacto de lo que se busca. Ahora el foco/clic inicial (SIN escribir)
  // también dispara una búsqueda -- el backend ya soporta listar sin filtro
  // de texto cuando no hay `transportScheduleId` de por medio.
  test('shows an initial browsable list on focus, before typing anything (no transportScheduleId)', async () => {
    searchContactsMock.mockResolvedValue({
      data: [
        { id: 1, first_name: 'Camila', last_name: 'Ruiz', document_number: '111', email: null, position_title: null },
      ],
      current_page: 1,
      last_page: 1,
      total: 1,
      per_page: 10,
    })
    render(
      <ContactSearchSelect
        label="Contacto"
        htmlId="contact"
        selectedId={null}
        selectedLabel={null}
        onSelect={() => {}}
        onClear={() => {}}
      />
    )

    expect(searchContactsMock).not.toHaveBeenCalled()
    fireEvent.focus(screen.getByLabelText('Contacto'))

    await waitFor(() => expect(searchContactsMock).toHaveBeenCalledWith({ q: undefined, perPage: 10, transportScheduleId: undefined }))
    expect(await screen.findByText(/Camila Ruiz/)).toBeInTheDocument()
  })

  // Caso de uso "Generar Manifiesto de Cargue" (buscar el firmante del
  // Generador de una `transport_schedule` puntual, no de la organización del
  // actor) -- ver `OrganizationController::searchContacts()`.
  describe('scoped to a transport_schedule (transportScheduleId prop)', () => {
    test('forwards transportScheduleId to searchContacts and shows a scoped placeholder before typing', async () => {
      render(
        <ContactSearchSelect
          label="Firmante del Generador"
          htmlId="signer"
          selectedId={null}
          selectedLabel={null}
          onSelect={() => {}}
          onClear={() => {}}
          transportScheduleId={9}
        />
      )

      expect(screen.getByPlaceholderText('Escribe para buscar contactos del Generador…')).toBeInTheDocument()
      expect(searchContactsMock).not.toHaveBeenCalled()

      fireEvent.change(screen.getByLabelText('Firmante del Generador'), { target: { value: 'María' } })

      await waitFor(() =>
        expect(searchContactsMock).toHaveBeenCalledWith({ q: 'María', perPage: 10, transportScheduleId: 9 })
      )
    })

    // A diferencia del caso SIN transportScheduleId (ver arriba), aquí el
    // backend exige `q` no vacío -- el foco solo NO debe disparar la
    // búsqueda, no hay "listado completo" posible en este contexto.
    test('does NOT search on focus alone (backend requires non-empty q here)', async () => {
      render(
        <ContactSearchSelect
          label="Firmante del Generador"
          htmlId="signer"
          selectedId={null}
          selectedLabel={null}
          onSelect={() => {}}
          onClear={() => {}}
          transportScheduleId={9}
        />
      )

      fireEvent.focus(screen.getByLabelText('Firmante del Generador'))
      await new Promise((resolve) => setTimeout(resolve, 350))

      expect(searchContactsMock).not.toHaveBeenCalled()
    })

    // El 422 "falta q" no debería ocurrir (el input nunca busca con q vacío),
    // pero si llegara a pasar no debe mostrarse como un error crudo al
    // usuario -- se ignora en silencio, igual que un resultado vacío.
    test('silently ignores a 422 ApiValidationError (missing q)', async () => {
      searchContactsMock.mockRejectedValue(new ApiValidationError('Error de validación.', { q: ['El campo q es obligatorio.'] }))
      render(
        <ContactSearchSelect
          label="Firmante del Generador"
          htmlId="signer"
          selectedId={null}
          selectedLabel={null}
          onSelect={() => {}}
          onClear={() => {}}
          transportScheduleId={9}
        />
      )

      fireEvent.change(screen.getByLabelText('Firmante del Generador'), { target: { value: 'x' } })

      await waitFor(() => expect(searchContactsMock).toHaveBeenCalled())
      expect(screen.queryByRole('alert')).not.toBeInTheDocument()
      expect(screen.queryByText(/obligatorio/)).not.toBeInTheDocument()
    })

    // 403 (`No tiene acceso a esta programación de transporte.`) / 404
    // (programación inexistente) sí deben mostrarse -- son accionables.
    test('shows a clear error message for a 403/404 (non-validation) failure', async () => {
      searchContactsMock.mockRejectedValue(new Error('No tiene acceso a esta programación de transporte.'))
      render(
        <ContactSearchSelect
          label="Firmante del Generador"
          htmlId="signer"
          selectedId={null}
          selectedLabel={null}
          onSelect={() => {}}
          onClear={() => {}}
          transportScheduleId={9}
        />
      )

      fireEvent.change(screen.getByLabelText('Firmante del Generador'), { target: { value: 'María' } })

      expect(await screen.findByRole('alert')).toHaveTextContent('No tiene acceso a esta programación de transporte.')
    })
  })

  // Bug (2026-11-03): mismo problema que OrganizationSearchSelect -- un clic
  // lento perdía la selección y una respuesta vieja pisaba la lista.
  test('pressing an option keeps the input focused, so a slow click still selects it', async () => {
    const juan = { id: 42, first_name: 'Juan', last_name: 'Pérez', document_number: '123456', email: null, position_title: null }
    searchContactsMock.mockResolvedValue({ ...emptyPage, data: [juan], total: 1 })
    const onSelect = vi.fn()
    render(<ContactSearchSelect label="Contacto" htmlId="contact" selectedId={null} selectedLabel={null} onSelect={onSelect} onClear={() => {}} />)

    fireEvent.focus(screen.getByLabelText('Contacto'))
    const option = await screen.findByRole('option', { name: /Juan Pérez/ })

    expect(fireEvent.mouseDown(option)).toBe(false)
    fireEvent.click(option)

    expect(onSelect).toHaveBeenCalledWith(juan)
  })

  test('ignores a stale response that arrives after a newer one', async () => {
    const contact = (id: number, firstName: string) => ({ id, first_name: firstName, last_name: 'Prueba', document_number: String(id), email: null, position_title: null })
    const pending = new Map<string | undefined, (value: unknown) => void>()
    searchContactsMock.mockImplementation(({ q }: { q?: string }) => new Promise((resolve) => pending.set(q, resolve)))
    render(<ContactSearchSelect label="Contacto" htmlId="contact" selectedId={null} selectedLabel={null} onSelect={() => {}} onClear={() => {}} />)
    const input = screen.getByLabelText('Contacto')

    fireEvent.change(input, { target: { value: 'a' } })
    await waitFor(() => expect(pending.has('a')).toBe(true))
    fireEvent.change(input, { target: { value: 'ana' } })
    await waitFor(() => expect(pending.has('ana')).toBe(true))

    await act(async () => pending.get('ana')!({ ...emptyPage, data: [contact(1, 'Ana')] }))
    await act(async () => pending.get('a')!({ ...emptyPage, data: [contact(1, 'Ana'), contact(2, 'Andrés')] }))

    expect(screen.getByRole('option', { name: /Ana Prueba/ })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: /Andrés Prueba/ })).not.toBeInTheDocument()
  })

  // Spec 013 (prueba en navegador): patrón combobox de ARIA (WAI-ARIA APG).
  describe('patrón combobox de ARIA', () => {
    const people = [
      { id: 1, first_name: 'Ana', last_name: 'Ruiz', document_number: '11', email: null, position_title: null },
      { id: 2, first_name: 'Beto', last_name: 'Gil', document_number: '22', email: null, position_title: null },
    ]

    test('combobox con aria-expanded y aria-controls; listbox con opciones y aria-selected', async () => {
      searchContactsMock.mockResolvedValue({ ...emptyPage, data: people, total: 2 })
      render(<ContactSearchSelect label="Contacto" htmlId="contact" selectedId={null} selectedLabel={null} onSelect={() => {}} onClear={() => {}} />)
      const input = screen.getByRole('combobox', { name: 'Contacto' })
      expect(input).toHaveAttribute('aria-expanded', 'false')
      expect(input).toHaveAttribute('aria-autocomplete', 'list')

      fireEvent.focus(input)
      const listbox = await screen.findByRole('listbox')
      expect(input).toHaveAttribute('aria-expanded', 'true')
      expect(input).toHaveAttribute('aria-controls', listbox.id)
      const options = screen.getAllByRole('option')
      expect(options).toHaveLength(2)
      options.forEach((option) => expect(option).toHaveAttribute('aria-selected', 'false'))
    })

    test('flechas mueven la opción activa (aria-activedescendant) y Enter selecciona; Escape cierra', async () => {
      searchContactsMock.mockResolvedValue({ ...emptyPage, data: people, total: 2 })
      const onSelect = vi.fn()
      render(<ContactSearchSelect label="Contacto" htmlId="contact" selectedId={null} selectedLabel={null} onSelect={onSelect} onClear={() => {}} />)
      const input = screen.getByRole('combobox', { name: 'Contacto' })
      fireEvent.focus(input)
      await screen.findByRole('listbox')
      await waitFor(() => expect(searchContactsMock).toHaveBeenCalledTimes(1))

      fireEvent.keyDown(input, { key: 'ArrowDown' })
      const [ana, beto] = screen.getAllByRole('option')
      await waitFor(() => expect(input).toHaveAttribute('aria-activedescendant', ana!.id))
      expect(ana).toHaveAttribute('aria-selected', 'true')
      fireEvent.keyDown(input, { key: 'ArrowDown' })
      expect(input).toHaveAttribute('aria-activedescendant', beto!.id)
      fireEvent.keyDown(input, { key: 'ArrowUp' })
      expect(input).toHaveAttribute('aria-activedescendant', ana!.id)

      fireEvent.keyDown(input, { key: 'Enter' })
      expect(onSelect).toHaveBeenCalledWith(people[0])

      fireEvent.focus(input)
      await screen.findByRole('listbox')
      fireEvent.keyDown(input, { key: 'Escape' })
      expect(screen.queryByRole('listbox')).not.toBeInTheDocument()
      expect(input).toHaveAttribute('aria-expanded', 'false')
    })
  })
})
