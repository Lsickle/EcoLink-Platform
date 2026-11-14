import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError } from 'app/features/admin/api'
import { AdditionalWasteDialog, WithdrawAdditionalWasteDialog } from './AdditionalWasteDialog'

const listMock = vi.fn()
const addMock = vi.fn()
const withdrawMock = vi.fn()

vi.mock('app/features/admin/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/api')>()
  return {
    ...actual,
    listAdditionalWastes: (...args: unknown[]) => listMock(...args),
    addAdditionalWaste: (...args: unknown[]) => addMock(...args),
    withdrawAdditionalWaste: (...args: unknown[]) => withdrawMock(...args),
  }
})

async function pick(option: HTMLElement) {
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

const eligible = (overrides: Record<string, unknown> = {}) => ({
  waste_treatment_approval_id: 55,
  waste: { id: 9, name: 'Aceites usados', code: 'RES-0101' },
  treatment: { name: 'Incineración' },
  treatment_plant: { id: 27, name: 'Planta Mosquera' },
  plant_in_route: true,
  ...overrides,
})

const options = (overrides: Record<string, unknown> = {}) => ({
  eligible: [eligible(), eligible({ waste_treatment_approval_id: 56, waste: { id: 10, name: 'Baterías', code: null }, treatment: { name: 'Aprovechamiento' }, treatment_plant: { id: 30, name: 'Planta Funza' }, plant_in_route: false })],
  unload_stops: [{ id: 905, stop_sequence: 2, branch: { id: 27, name: 'Planta Mosquera' } }],
  ...overrides,
})

function renderDialog() {
  const props = { routeId: 51, version: 6, stopId: 901, stopLabel: 'SOL-2026-0812 · Clínica Norte', onClose: vi.fn(), onDone: vi.fn(), onConflict: vi.fn() }
  render(<AdditionalWasteDialog {...props} />)
  return props
}

// Spec 014 (T054, US5, FR-028 a FR-032).
describe('AdditionalWasteDialog', () => {
  beforeEach(() => vi.clearAllMocks())

  test('carga los elegibles; el Select del residuo y el del descargue muestran sus opciones', async () => {
    listMock.mockResolvedValue(options())
    renderDialog()
    await waitFor(() => expect(listMock).toHaveBeenCalledWith(51, 901))

    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    expect(await screen.findByRole('option', { name: 'Aceites usados (RES-0101) · Incineración' })).toBeInTheDocument()
    await pick(screen.getByRole('option', { name: 'Baterías · Aprovechamiento' }))
    expect(screen.getByRole('combobox', { name: /Residuo/ })).toHaveTextContent('Baterías · Aprovechamiento')

    // Único descargue válido: ya viene elegido y se ve su etiqueta (prop `items`).
    expect(screen.getByRole('combobox', { name: /Punto de descargue/ })).toHaveTextContent('Parada 2 · Planta Mosquera')
    fireEvent.click(screen.getByRole('combobox', { name: /Punto de descargue/ }))
    expect(await screen.findByRole('option', { name: 'Parada 2 · Planta Mosquera' })).toBeInTheDocument()
  })

  test('advierte si la planta del tratamiento no es un descargue del recorrido', async () => {
    listMock.mockResolvedValue(options())
    renderDialog()
    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Baterías · Aprovechamiento' }))
    expect(screen.getByRole('status', { name: 'Advertencia de planta' })).toHaveTextContent(
      'La planta del tratamiento aprobado (Planta Funza) no es un punto de descargue de este recorrido. Se puede agregar igual; quedará registrada la advertencia.'
    )
  })

  // T061b (M2): la planta del tratamiento está en el recorrido, pero el
  // descargue elegido es otra planta: se advierte antes de confirmar.
  test('advierte si el descargue elegido no es la planta del tratamiento', async () => {
    listMock.mockResolvedValue(options({ unload_stops: [{ id: 906, stop_sequence: 3, branch: { id: 30, name: 'Planta Funza' } }] }))
    renderDialog()
    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Aceites usados (RES-0101) · Incineración' }))
    expect(screen.getByRole('status', { name: 'Advertencia de planta' })).toHaveTextContent(
      'La planta del tratamiento aprobado (Planta Mosquera) no es la del descargue elegido (Planta Funza). Se puede agregar igual; quedará registrada la advertencia.'
    )
    expect(addMock).not.toHaveBeenCalled()
  })

  test('sin advertencia si el descargue elegido es la planta del tratamiento', async () => {
    listMock.mockResolvedValue(options())
    renderDialog()
    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Aceites usados (RES-0101) · Incineración' }))
    expect(screen.queryByRole('status', { name: 'Advertencia de planta' })).not.toBeInTheDocument()
  })

  test('agrega con expected_version y entrega las advertencias del servidor (planta y capacidad)', async () => {
    listMock.mockResolvedValue(options())
    const result = {
      collection_route: { id: 51, version: 7 },
      warnings: [
        { code: 'PLANT_NOT_TREATMENT_BRANCH', message: 'La planta de descargue elegida no es la sede del tratamiento aprobado de este residuo.' },
        { code: 'CAPACITY_EXCEEDED_KG', message: 'La carga supera la capacidad del vehículo (kg).' },
      ],
    }
    addMock.mockResolvedValue(result)
    const props = renderDialog()
    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Aceites usados (RES-0101) · Incineración' }))
    fireEvent.click(screen.getByRole('button', { name: 'Agregar residuo' }))
    await waitFor(() => expect(addMock).toHaveBeenCalledWith(51, 901, { expectedVersion: 6, wasteTreatmentApprovalId: 55, unloadStopId: 905 }))
    expect(props.onDone).toHaveBeenCalledWith(result)
  })

  // Spec 015 (aclaración 16, contracts 014 §3 `unload_stop_ids`): el
  // descargue que no es válido para el residuo elegido queda deshabilitado.
  test('deshabilita los descargues no válidos para el residuo y propone el único válido', async () => {
    listMock.mockResolvedValue(
      options({
        eligible: [eligible({ unload_stop_ids: [906] }), eligible({ waste_treatment_approval_id: 56, waste: { id: 10, name: 'Baterías', code: null }, treatment: { name: 'Aprovechamiento' }, unload_stop_ids: [905, 906] })],
        unload_stops: [
          { id: 905, stop_sequence: 2, branch: { id: 27, name: 'Planta Mosquera' } },
          { id: 906, stop_sequence: 3, branch: { id: 30, name: 'Planta Funza' } },
        ],
      })
    )
    renderDialog()
    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Aceites usados (RES-0101) · Incineración' }))
    const unloadCombo = screen.getByRole('combobox', { name: /Punto de descargue/ })
    expect(unloadCombo).toHaveTextContent('Parada 3 · Planta Funza')
    fireEvent.click(unloadCombo)
    const invalid = await screen.findByRole('option', { name: /Parada 2 · Planta Mosquera/ })
    expect(invalid).toHaveAttribute('aria-disabled', 'true')
    expect(invalid).toHaveTextContent('no válido para este residuo')
    expect(screen.getByRole('option', { name: 'Parada 3 · Planta Funza' })).not.toHaveAttribute('aria-disabled', 'true')
  })

  test('al cambiar a un residuo para el que el descargue elegido no es válido, lo limpia', async () => {
    listMock.mockResolvedValue(
      options({
        eligible: [eligible({ unload_stop_ids: [905, 906] }), eligible({ waste_treatment_approval_id: 56, waste: { id: 10, name: 'Baterías', code: null }, treatment: { name: 'Aprovechamiento' }, unload_stop_ids: [906] })],
        unload_stops: [
          { id: 905, stop_sequence: 2, branch: { id: 27, name: 'Planta Mosquera' } },
          { id: 906, stop_sequence: 3, branch: { id: 30, name: 'Planta Funza' } },
        ],
      })
    )
    renderDialog()
    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Aceites usados (RES-0101) · Incineración' }))
    fireEvent.click(screen.getByRole('combobox', { name: /Punto de descargue/ }))
    await pick(await screen.findByRole('option', { name: 'Parada 2 · Planta Mosquera' }))
    expect(screen.getByRole('combobox', { name: /Punto de descargue/ })).toHaveTextContent('Parada 2 · Planta Mosquera')
    fireEvent.click(screen.getByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Baterías · Aprovechamiento' }))
    expect(screen.getByRole('combobox', { name: /Punto de descargue/ })).toHaveTextContent('Parada 3 · Planta Funza')
  })

  test('sin descargue válido para el residuo elegido lo avisa y no deja agregar', async () => {
    listMock.mockResolvedValue(options({ eligible: [eligible({ unload_stop_ids: [] })] }))
    renderDialog()
    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Aceites usados (RES-0101) · Incineración' }))
    expect(screen.getByRole('alert')).toHaveTextContent('Ningún punto de descargue del recorrido es válido para este residuo')
    expect(screen.queryByRole('combobox', { name: /Punto de descargue/ })).not.toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Agregar residuo' })).toBeDisabled()
  })

  test('exige elegir el residuo', async () => {
    listMock.mockResolvedValue(options())
    renderDialog()
    await screen.findByRole('combobox', { name: /Residuo/ })
    fireEvent.click(screen.getByRole('button', { name: 'Agregar residuo' }))
    expect(await screen.findByText('Elija el residuo.')).toBeInTheDocument()
    expect(addMock).not.toHaveBeenCalled()
  })

  test('sin elegibles o sin descargue válido lo explica y no deja agregar', async () => {
    listMock.mockResolvedValue(options({ eligible: [], unload_stops: [] }))
    renderDialog()
    expect(await screen.findByText('No hay residuos de este Generador que se puedan agregar en este punto.')).toBeInTheDocument()
    expect(screen.getByText('Esta recolección no tiene un punto de descargue válido en el recorrido.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Agregar residuo' })).toBeDisabled()
  })

  test('422 del servidor (p. ej. MANIFEST_EXISTS) se muestra', async () => {
    listMock.mockResolvedValue(options())
    addMock.mockRejectedValue(
      new ApiValidationError('Datos inválidos.', { stop: ['Este punto ya tiene manifiesto: el residuo adicional se agrega antes de marcar Recogido.'] }, { code: 'MANIFEST_EXISTS' })
    )
    renderDialog()
    fireEvent.click(await screen.findByRole('combobox', { name: /Residuo/ }))
    await pick(await screen.findByRole('option', { name: 'Aceites usados (RES-0101) · Incineración' }))
    fireEvent.click(screen.getByRole('button', { name: 'Agregar residuo' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Este punto ya tiene manifiesto')
  })
})

describe('WithdrawAdditionalWasteDialog (FR-035)', () => {
  beforeEach(() => vi.clearAllMocks())

  test('retira con motivo obligatorio', async () => {
    withdrawMock.mockResolvedValue({ collection_route: { id: 51, version: 8 } })
    const onDone = vi.fn()
    render(<WithdrawAdditionalWasteDialog routeId={51} version={7} stopId={901} itemId={3005} wasteName="Aceites usados" onClose={vi.fn()} onDone={onDone} />)
    const dialog = screen.getByRole('dialog', { name: 'Retirar residuo adicional' })
    expect(dialog).toHaveTextContent('Aceites usados')
    // T061b (M7): obligatorio con * rojo (`<Label required>`).
    expect(within(dialog).getByText('Motivo', { selector: 'label' })).toHaveAttribute('data-required')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Retirar residuo' }))
    expect(await within(dialog).findByText('Indique el motivo (mínimo 3 caracteres).')).toBeInTheDocument()
    expect(withdrawMock).not.toHaveBeenCalled()

    fireEvent.change(within(dialog).getByLabelText(/Motivo/), { target: { value: 'El Generador ya no lo tenía.' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Retirar residuo' }))
    await waitFor(() => expect(withdrawMock).toHaveBeenCalledWith(51, 901, 3005, { expectedVersion: 7, reason: 'El Generador ya no lo tenía.' }))
    expect(onDone).toHaveBeenCalledWith({ id: 51, version: 8 })
  })
})
