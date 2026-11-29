import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ForbiddenError, NotFoundError } from 'app/lib/api-client'
import { TreatmentPendingScreen } from './TreatmentPendingScreen'
import { treatmentPendingUrl, treatmentPendingUrlState } from './treatmentFormat'
import { FILTER_OPTIONS, GESTOR_OPTIONS, groupedLot, page, pendingLine } from './treatmentTestFixtures'

const listMock = vi.fn()
const createMock = vi.fn()
const closeMock = vi.fn()
const closuresMock = vi.fn()
vi.mock('app/features/admin/treatmentExecutionsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/treatmentExecutionsApi')>()
  return {
    ...actual,
    listTreatmentPending: (...args: unknown[]) => listMock(...args),
    createTreatmentExecution: (...args: unknown[]) => createMock(...args),
    closeTreatmentBalance: (...args: unknown[]) => closeMock(...args),
    listLotBalanceClosures: (...args: unknown[]) => closuresMock(...args),
  }
})

// Spec 027 (T021): ubicaciones vigentes del residuo recibido (`GET received-lots/{uuid}/storage-placements`).
const placementsMock = vi.fn()
vi.mock('app/features/admin/storageInventoryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/storageInventoryApi')>()
  return { ...actual, listLotStoragePlacements: (...args: unknown[]) => placementsMock(...args) }
})

const replaceMock = vi.fn()
const pushMock = vi.fn()
vi.mock('next/navigation', () => ({ useRouter: () => ({ push: pushMock, replace: replaceMock }) }))

const useRequireAuthMock = vi.fn()
vi.mock('app/provider/auth', () => ({ useRequireAuth: (...args: unknown[]) => useRequireAuthMock(...args) }))

const LINES = [
  pendingLine(),
  pendingLine({
    lot_uuid: 'lot-12',
    name: 'Trapos contaminados',
    generator: { id: 12, name: 'Generador Caribe' },
    service_request: { id: 43, code: 'SOL-2026-0043' },
    waste: { id: 6, name: 'Trapos contaminados', code: 'RES-0006' },
    // Clarification 11: recibido en otra sede; solo Funza es elegible.
    branch: { id: 5, name: 'Planta Funza' },
    receiving_branch: { id: 5, name: 'Planta Funza' },
    eligible_branches: [{ id: 5, name: 'Planta Funza' }],
    cap_kg: '30.000',
    distributed_kg: '30.000',
    treated_kg: '10.000',
    in_progress_kg: '5.000',
    balance_kg: '20.000',
  }),
  pendingLine({
    lot_uuid: 'lot-13',
    name: 'Lodos',
    waste: { id: 7, name: 'Lodos', code: 'RES-0007' },
    treatment: { id: 8, name: 'Coprocesamiento' },
    cap_kg: '1234.500',
    distributed_kg: '1234.500',
    treated_kg: '0.000',
    balance_kg: '1234.500',
  }),
]

const PERMISSIONS = { manage: true, close_balance: true }

async function renderScreen(props: Parameters<typeof TreatmentPendingScreen>[0] = {}) {
  render(<TreatmentPendingScreen {...props} />)
  await waitFor(() => expect(listMock).toHaveBeenCalled())
  await act(async () => {})
}

async function chooseOption(comboboxName: string, optionName: string) {
  fireEvent.click(screen.getByRole('combobox', { name: comboboxName }))
  const listbox = await screen.findByRole('listbox')
  const option = within(listbox).getByRole('option', { name: optionName })
  await act(async () => {
    fireEvent.pointerDown(option)
    fireEvent.click(option)
  })
}

function rowOf(waste: string): HTMLElement {
  const row = screen.getByText(waste).closest('tr')
  if (!row) throw new Error(`Sin fila para ${waste}`)
  return row
}

function checkboxOf(waste: string): HTMLElement {
  return within(rowOf(waste)).getByRole('checkbox')
}

// Spec 025 (T012, US1, FR-001–FR-003, FR-010, contracts §1, §3, §9).
describe('TreatmentPendingScreen', () => {
  beforeEach(() => {
    listMock.mockReset().mockResolvedValue(page(LINES, { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    createMock.mockReset()
    closeMock.mockReset()
    replaceMock.mockReset()
    pushMock.mockReset()
    useRequireAuthMock.mockReset().mockReturnValue({ isAuthorized: true, user: { id: 1 }, isLoading: false })
  })

  test('spec 025 FR-017 exige treatments.executions.read', async () => {
    await renderScreen()
    expect(useRequireAuthMock).toHaveBeenCalledWith('treatments.executions.read')
  })

  test('spec 025 FR-001 tabla con generador, solicitud, residuo, tratamiento, sede, recepción y kg', async () => {
    await renderScreen()
    const headers = screen.getAllByRole('columnheader').map((header) => header.textContent)
    expect(headers).toEqual([
      'Seleccionar',
      'Generador',
      'Solicitud',
      'Residuo',
      'Tratamiento',
      'Sede de recepción',
      'Recibido el',
      'Tope',
      'Distribuido',
      'Tratado',
      'En proceso',
      'Cerrado',
      'Saldo',
      'Diferencia',
      'Acciones',
    ])
    const row = rowOf('Trapos contaminados')
    expect(within(row).getByText('Generador Caribe')).toBeInTheDocument()
    expect(within(row).getByRole('link', { name: 'SOL-2026-0043' })).toHaveAttribute('href', '/admin/service-requests/43')
    expect(within(row).getByText('Planta Funza')).toBeInTheDocument()
    expect(within(row).getByText('20/11/2026')).toBeInTheDocument()
    expect(within(row).getAllByText('30 kg')).toHaveLength(2)
    expect(within(row).getByText('10 kg')).toBeInTheDocument()
    expect(within(row).getByText('5 kg')).toBeInTheDocument()
    expect(within(row).getByText('20 kg')).toBeInTheDocument()
    expect(within(rowOf('Lodos')).getAllByText('1.234,5 kg')).toHaveLength(3)
    expect(screen.queryByRole('columnheader', { name: 'Gestor' })).not.toBeInTheDocument()
  })

  test('spec 025 FR-002 pide la página y los filtros de la URL', async () => {
    await renderScreen({ initialFilters: { branch_id: 4, received_from: '2026-11-01' }, initialPage: 2 })
    expect(listMock).toHaveBeenCalledWith({ branch_id: 4, received_from: '2026-11-01', page: 2 })
  })

  test('spec 025 FR-002 los Select cargan las opciones de meta.filters y filtran (URL y página 1)', async () => {
    await renderScreen({ initialPage: 3 })

    await chooseOption('Sede de recepción', 'Planta Funza')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ branch_id: 5, page: 1 }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/treatments/pending?branch_id=5', { scroll: false })

    await chooseOption('Tratamiento', 'Coprocesamiento')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ branch_id: 5, treatment_id: 8, page: 1 }))

    await chooseOption('Generador', 'Generador Caribe')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ branch_id: 5, treatment_id: 8, generator_organization_id: 12, page: 1 }))

    fireEvent.change(screen.getByLabelText('Recibido desde'), { target: { value: '2026-11-01' } })
    await waitFor(() => expect(listMock.mock.calls.at(-1)?.[0]).toMatchObject({ received_from: '2026-11-01' }))

    fireEvent.click(screen.getByRole('button', { name: 'Limpiar filtros' }))
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ page: 1 }))
  })

  // Clarification 11: ya no exige la misma sede de recepción, solo el mismo tratamiento.
  test('spec 025 FR-003 selección múltiple solo del mismo tratamiento (sedes de recepción distintas sí); si mezcla, avisa', async () => {
    await renderScreen()
    fireEvent.click(checkboxOf('Aceite usado'))
    fireEvent.click(checkboxOf('Trapos contaminados'))
    expect(screen.getByText('2 residuos seleccionados')).toBeInTheDocument()

    fireEvent.click(checkboxOf('Lodos'))
    expect(screen.getByRole('alert')).toHaveTextContent('Un tratamiento solo agrupa residuos del mismo tratamiento.')
    expect(checkboxOf('Lodos')).toHaveAttribute('aria-checked', 'false')
    expect(screen.getByText('2 residuos seleccionados')).toBeInTheDocument()

    fireEvent.click(checkboxOf('Aceite usado'))
    fireEvent.click(checkboxOf('Trapos contaminados'))
    fireEvent.click(checkboxOf('Lodos'))
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(screen.getByText('1 residuo seleccionado')).toBeInTheDocument()
  })

  // Clarification 11: la sede del tratamiento sale de las sedes elegibles
  // comunes a las líneas marcadas; con una sola, queda preseleccionada.
  test('spec 025 FR-003 §3 "Crear tratamiento" con la sede común preseleccionada, la fecha de inicio y abre el detalle', async () => {
    createMock.mockResolvedValue({ uuid: 'trt-9' })
    await renderScreen()
    expect(screen.getByRole('button', { name: 'Crear tratamiento' })).toBeDisabled()
    fireEvent.click(checkboxOf('Aceite usado'))
    fireEvent.click(checkboxOf('Trapos contaminados'))
    expect(screen.getByRole('combobox', { name: 'Sede del tratamiento' })).toHaveTextContent('Planta Funza')
    fireEvent.change(screen.getByLabelText('Fecha de inicio (opcional)'), { target: { value: '2026-11-26' } })
    fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))
    await waitFor(() => expect(createMock).toHaveBeenCalledWith({ branch_id: 5, treatment_id: 7, lot_uuids: ['lot-11', 'lot-12'], started_on: '2026-11-26' }))
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith('/admin/treatments/executions/trt-9'))
  })

  test('spec 025 FR-003 con varias sedes elegibles comunes hay que elegir una; el Select carga solo la intersección', async () => {
    createMock.mockResolvedValue({ uuid: 'trt-9' })
    await renderScreen()
    fireEvent.click(checkboxOf('Aceite usado'))
    expect(screen.getByRole('button', { name: 'Crear tratamiento' })).toBeDisabled()
    fireEvent.click(screen.getByRole('combobox', { name: 'Sede del tratamiento' }))
    const listbox = await screen.findByRole('listbox')
    expect(within(listbox).getAllByRole('option').map((option) => option.textContent)).toEqual(['Planta Mosquera', 'Planta Funza'])
    await act(async () => {
      const option = within(listbox).getByRole('option', { name: 'Planta Mosquera' })
      fireEvent.pointerDown(option)
      fireEvent.click(option)
    })
    fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))
    await waitFor(() => expect(createMock).toHaveBeenCalledWith({ branch_id: 4, treatment_id: 7, lot_uuids: ['lot-11'] }))
  })

  test('spec 025 FR-003 sin sede elegible común: se avisa y no se puede crear', async () => {
    listMock.mockResolvedValue(
      page([pendingLine(), pendingLine({ lot_uuid: 'lot-14', name: 'Filtros', waste: { id: 8, name: 'Filtros', code: null }, eligible_branches: [{ id: 6, name: 'Planta Cota' }] })], {
        filters: FILTER_OPTIONS,
        permissions: PERMISSIONS,
      })
    )
    await renderScreen()
    fireEvent.click(checkboxOf('Aceite usado'))
    fireEvent.click(checkboxOf('Filtros'))
    expect(screen.getByText('Los residuos marcados no tienen una sede en común con este tratamiento habilitado.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Crear tratamiento' })).toBeDisabled()
  })

  test('spec 025 §3 422 TREATMENT_NOT_ENABLED al crear se muestra con su mensaje', async () => {
    createMock.mockRejectedValue(
      new ApiValidationError('No habilitado.', { branch_id: ['La sede no tiene el tratamiento habilitado y vigente.'] }, { code: 'TREATMENT_NOT_ENABLED' })
    )
    await renderScreen()
    fireEvent.click(checkboxOf('Trapos contaminados'))
    fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('La sede no tiene el tratamiento habilitado y vigente.')
  })

  test('spec 025 §3 un 422 con código al crear se muestra con su mensaje', async () => {
    createMock.mockRejectedValue(
      new ApiValidationError('No se permite mezclar.', { lot_uuids: ['La sede no permite mezclar residuos distintos en este tratamiento.'] }, { code: 'MIXING_NOT_ALLOWED' })
    )
    await renderScreen()
    fireEvent.click(checkboxOf('Aceite usado'))
    fireEvent.click(checkboxOf('Trapos contaminados'))
    fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('La sede no permite mezclar residuos distintos en este tratamiento.')
    expect(pushMock).not.toHaveBeenCalled()
  })

  test('spec 025 FR-017 sin permissions.manage no hay selección ni "Crear tratamiento"; sin close_balance no hay "Cerrar saldo"', async () => {
    listMock.mockResolvedValue(page(LINES, { filters: FILTER_OPTIONS, permissions: { manage: false, close_balance: false } }))
    await renderScreen()
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Crear tratamiento' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Cerrar saldo/ })).not.toBeInTheDocument()
  })

  test('spec 028 FR-010 §2 "Cerrar saldo" pide la justificación, advierte que no se deshace y recarga', async () => {
    closeMock.mockResolvedValue(undefined)
    await renderScreen()
    fireEvent.click(within(rowOf('Aceite usado')).getByRole('button', { name: 'Cerrar saldo de Aceite usado' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(dialog).toHaveTextContent('1.000 kg')
    expect(dialog).toHaveTextContent('no se puede deshacer')
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    expect(within(dialog).getByText('Escriba la justificación del cierre.')).toBeInTheDocument()
    expect(closeMock).not.toHaveBeenCalled()

    fireEvent.change(within(dialog).getByRole('textbox', { name: /Justificación/ }), { target: { value: '  Merma por humedad ' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    await waitFor(() => expect(closeMock).toHaveBeenCalledWith({ lot_uuid: 'lot-11', justification: 'Merma por humedad' }))
    await waitFor(() => expect(listMock).toHaveBeenCalledTimes(2))
    expect(await screen.findByText('Saldo cerrado: Aceite usado de Generador Andes.')).toBeInTheDocument()
  })

  test('spec 025 §9 con cantidad en proceso el cierre se bloquea con el aviso; el 422 LINE_IN_PROGRESS se muestra en el diálogo', async () => {
    closeMock.mockRejectedValue(
      new ApiValidationError('En proceso.', { line: ['El residuo tiene cantidad en un tratamiento en proceso.'] }, { code: 'LINE_IN_PROGRESS' })
    )
    await renderScreen()
    fireEvent.click(within(rowOf('Trapos contaminados')).getByRole('button', { name: 'Cerrar saldo de Trapos contaminados' }))
    const blocked = await screen.findByRole('alertdialog')
    expect(blocked).toHaveTextContent('5 kg en un tratamiento en proceso')
    expect(within(blocked).getByRole('button', { name: 'Cerrar saldo' })).toBeDisabled()
    fireEvent.click(within(blocked).getByRole('button', { name: 'Cancelar' }))

    fireEvent.click(within(rowOf('Aceite usado')).getByRole('button', { name: 'Cerrar saldo de Aceite usado' }))
    const dialog = await screen.findByRole('alertdialog')
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Justificación/ }), { target: { value: 'Merma' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('El residuo tiene cantidad en un tratamiento en proceso.')
  })

  // Clarification 12: sin ningún kg tratado no se puede cerrar el saldo.
  test('spec 025 FR-010 "Cerrar saldo" deshabilitado sin kg tratado, con el motivo', async () => {
    await renderScreen()
    const button = within(rowOf('Lodos')).getByRole('button', { name: 'Cerrar saldo de Lodos' })
    expect(button).toBeDisabled()
    expect(button).toHaveAccessibleDescription('Para cerrar el saldo, el residuo debe tener al menos un tratamiento finalizado.')
    expect(within(rowOf('Aceite usado')).getByRole('button', { name: 'Cerrar saldo de Aceite usado' })).toBeEnabled()
  })

  test('spec 025 §9 el 422 NO_TREATMENT_YET se muestra en el diálogo', async () => {
    closeMock.mockRejectedValue(
      new ApiValidationError(
        'Sin tratamiento.',
        { line: ['Para cerrar el saldo, el residuo debe tener al menos un tratamiento finalizado.'] },
        { code: 'NO_TREATMENT_YET' }
      )
    )
    await renderScreen()
    fireEvent.click(within(rowOf('Aceite usado')).getByRole('button', { name: 'Cerrar saldo de Aceite usado' }))
    const dialog = await screen.findByRole('alertdialog')
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Justificación/ }), { target: { value: 'Merma' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Para cerrar el saldo, el residuo debe tener al menos un tratamiento finalizado.')
  })

  // Spec 028 (T019, US2, FR-002, FR-004, FR-005, SC-005, contracts §2).
  test('spec 028 FR-002 el agrupado es una sola fila con su nombre, nº de generadores y residuos, tope y "Sin distribución", sin datos de cada generador', async () => {
    listMock.mockResolvedValue(page([groupedLot(), ...LINES], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    const row = rowOf('Agrupado Incineración · MDE-2026-000001')
    expect(within(row).getByText('Agrupado')).toBeInTheDocument()
    expect(within(row).getByText('3 generadores')).toBeInTheDocument()
    expect(within(row).getByText('3 residuos')).toBeInTheDocument()
    expect(within(row).getByText('Sin distribución')).toBeInTheDocument()
    expect(within(row).getByText('1.545 kg')).toBeInTheDocument()
    expect(within(row).getByText('500 kg')).toBeInTheDocument()
    expect(within(row).getByText('1.045 kg')).toBeInTheDocument()
    expect(within(row).queryByRole('link')).not.toBeInTheDocument()
    expect(within(row).getByRole('checkbox', { name: 'Seleccionar Agrupado Incineración · MDE-2026-000001' })).toBeInTheDocument()
  })

  test('spec 028 FR-004 un agrupado sin distribución se trata junto con residuos del mismo tratamiento (lot_uuids)', async () => {
    createMock.mockResolvedValue({ uuid: 'trt-9' })
    listMock.mockResolvedValue(page([groupedLot(), ...LINES], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    fireEvent.click(checkboxOf('Agrupado Incineración · MDE-2026-000001'))
    fireEvent.click(checkboxOf('Aceite usado'))
    await chooseOption('Sede del tratamiento', 'Planta Mosquera')
    fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))
    await waitFor(() => expect(createMock).toHaveBeenCalledWith({ branch_id: 4, treatment_id: 7, lot_uuids: ['lot-g1', 'lot-11'] }))
  })

  test('spec 028 FR-012a la diferencia (tratado sobre lo distribuido) se muestra en su columna', async () => {
    listMock.mockResolvedValue(
      page([pendingLine({ distributed_kg: '50.000', treated_kg: '70.000', balance_kg: '-20.000', difference_kg: '20.000' })], { filters: FILTER_OPTIONS, permissions: PERMISSIONS })
    )
    await renderScreen()
    const row = rowOf('Aceite usado')
    const cells = within(row).getAllByRole('cell')
    const headers = screen.getAllByRole('columnheader').map((header) => header.textContent)
    expect(cells[headers.indexOf('Diferencia')]).toHaveTextContent('20 kg')
  })

  test('spec 028 Clarification 16 cierre de saldo de un agrupado con cantidad parcial (≤ saldo) y justificación', async () => {
    closeMock.mockResolvedValue({ lot_uuid: 'lot-g1' })
    listMock.mockResolvedValue(page([groupedLot()], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Cerrar saldo de Agrupado Incineración · MDE-2026-000001' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(dialog).toHaveTextContent('1.045 kg')
    const quantity = within(dialog).getByRole('textbox', { name: /Cantidad a cerrar/ })
    fireEvent.change(quantity, { target: { value: '2000' } })
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Justificación/ }), { target: { value: 'Merma por humedad' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    expect(within(dialog).getByText('Supera el saldo del residuo (1.045 kg).')).toBeInTheDocument()
    expect(closeMock).not.toHaveBeenCalled()

    fireEvent.change(quantity, { target: { value: '45' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    await waitFor(() => expect(closeMock).toHaveBeenCalledWith({ lot_uuid: 'lot-g1', quantity_kg: 45, justification: 'Merma por humedad' }))
    expect(await screen.findByText('Saldo cerrado: Agrupado Incineración · MDE-2026-000001.')).toBeInTheDocument()
  })

  test('spec 028 Clarification 22 agrupado: avisa el límite del 5 % del tope y manda las evidencias adjuntas', async () => {
    closeMock.mockResolvedValue({ lot_uuid: 'lot-g1' })
    // El límite viene del servidor (`free_closure_limit_kg`), no se calcula en la web.
    listMock.mockResolvedValue(page([groupedLot({ free_closure_limit_kg: '80.000' })], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Cerrar saldo de Agrupado Incineración · MDE-2026-000001' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(within(dialog).getByRole('note')).toHaveTextContent(
      'Si lo cerrado del agrupado supera el 5 % del tope (80 kg), solo puede cerrar el Administrador y debe adjuntar evidencia.'
    )
    expect(within(dialog).getByRole('textbox', { name: /Justificación/ })).toHaveAccessibleDescription(/No incluya datos personales/)

    const acta = new File(['%PDF'], 'acta.pdf', { type: 'application/pdf' })
    const input = within(dialog).getByLabelText(/Evidencias/)
    fireEvent.change(input, { target: { files: [new File(['x'], 'nota.txt', { type: 'text/plain' })] } })
    expect(within(dialog).getByText('La evidencia debe ser un PDF o una imagen JPG o PNG.')).toBeInTheDocument()
    fireEvent.change(input, { target: { files: [acta] } })
    expect(within(dialog).getByText('acta.pdf')).toBeInTheDocument()

    fireEvent.change(within(dialog).getByRole('textbox', { name: /Justificación/ }), { target: { value: 'Merma por humedad' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    await waitFor(() => expect(closeMock).toHaveBeenCalledWith({ lot_uuid: 'lot-g1', justification: 'Merma por humedad', evidences: [acta] }))
  })

  test('spec 028 Clarification 22 sin free_closure_limit_kg (Por residuo) no hay aviso del 5 %', async () => {
    listMock.mockResolvedValue(page([pendingLine({ free_closure_limit_kg: null })], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Cerrar saldo de Aceite usado' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(within(dialog).queryByRole('note')).not.toBeInTheDocument()
    expect(within(dialog).getByLabelText('Evidencias (opcional)')).toBeInTheDocument()
  })

  test('spec 028 Clarification 22 422 CLOSURE_REQUIRES_ADMIN y EVIDENCE_REQUIRED se explican en el diálogo', async () => {
    closeMock
      .mockRejectedValueOnce(
        new ApiValidationError('x', { quantity_kg: ['Solo el Administrador.'] }, { code: 'CLOSURE_REQUIRES_ADMIN', free_limit_kg: '77.250', closed_kg: '45.000' })
      )
      .mockRejectedValueOnce(new ApiValidationError('x', { evidences: ['Adjunte la evidencia del cierre.'] }, { code: 'EVIDENCE_REQUIRED' }))
    listMock.mockResolvedValue(page([groupedLot()], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    fireEvent.click(screen.getByRole('button', { name: 'Cerrar saldo de Agrupado Incineración · MDE-2026-000001' }))
    const dialog = await screen.findByRole('alertdialog')
    fireEvent.change(within(dialog).getByRole('textbox', { name: /Justificación/ }), { target: { value: 'Merma' } })
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    expect(await within(dialog).findByRole('alert')).toHaveTextContent(
      'Este cierre supera el 5 % del tope del agrupado: solo lo puede hacer el Administrador. Sin él se cierran hasta 77,25 kg en total y ya hay 45 kg cerrados.'
    )
    fireEvent.click(within(dialog).getByRole('button', { name: 'Cerrar saldo' }))
    await waitFor(() => expect(within(dialog).getByRole('alert')).toHaveTextContent('Adjunte la evidencia del cierre.'))
  })

  test('spec 028 Clarification 22 lo cerrado (> 0) abre los cierres del lote con sus evidencias', async () => {
    closuresMock.mockResolvedValue([
      { uuid: 'clo-1', quantity_kg: '45.000', justification: 'Merma por humedad', closed_at: '2026-11-28T15:00:00Z', closed_by: { name: 'Ana Ruiz' }, evidences: [] },
    ])
    listMock.mockResolvedValue(page([groupedLot({ closed_kg: '45.000' }), pendingLine()], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    expect(within(rowOf('Aceite usado')).queryByRole('button', { name: /Ver cierres de saldo/ })).not.toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Ver cierres de saldo de Agrupado Incineración · MDE-2026-000001' }))
    const dialog = await screen.findByRole('dialog', { name: 'Cierres de saldo · Agrupado Incineración · MDE-2026-000001' })
    expect(closuresMock).toHaveBeenCalledWith('lot-g1')
    expect(await within(dialog).findByText('Merma por humedad')).toBeInTheDocument()
  })

  test('spec 028 Clarification 17 Por residuo sin distribución no cierra saldo y dice por qué', async () => {
    listMock.mockResolvedValue(page([pendingLine({ distributed_kg: null, distribution: 'PENDING' })], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    const button = screen.getByRole('button', { name: 'Cerrar saldo de Aceite usado' })
    expect(button).toBeDisabled()
    expect(button).toHaveAccessibleDescription('Para cerrar el saldo de un residuo Por residuo, primero se confirma la distribución de pesos.')
    expect(within(rowOf('Aceite usado')).getByText('Sin distribución')).toBeInTheDocument()
  })

  // Clarification 10: el staff de EcoLink consulta en solo lectura.
  test('spec 025 staff: filtro y columna Gestor, sin selección, "Crear tratamiento" ni "Cerrar saldo"', async () => {
    useRequireAuthMock.mockReturnValue({ isAuthorized: true, user: { id: 1, is_platform_staff: true }, isLoading: false })
    listMock.mockResolvedValue(
      page(LINES, { filters: { ...FILTER_OPTIONS, gestors: GESTOR_OPTIONS }, permissions: { manage: false, close_balance: false } })
    )
    await renderScreen()
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Crear tratamiento' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Cerrar saldo/ })).not.toBeInTheDocument()
    expect(screen.getByRole('columnheader', { name: 'Gestor' })).toBeInTheDocument()
    expect(within(rowOf('Aceite usado')).getByText('Veolia')).toBeInTheDocument()

    await chooseOption('Gestor', 'Ecoeficiencia')
    await waitFor(() => expect(listMock).toHaveBeenLastCalledWith({ gestor_organization_id: 21, page: 1 }))
    expect(replaceMock).toHaveBeenLastCalledWith('/admin/treatments/pending?gestor_organization_id=21', { scroll: false })
  })

  test('sin pendientes: mensaje vacío; 404: no encontrado', async () => {
    listMock.mockResolvedValue(page([], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
    await renderScreen()
    expect(screen.getByText('No hay residuos pendientes de tratar.')).toBeInTheDocument()
  })

  test('404 de la API', async () => {
    listMock.mockRejectedValue(new NotFoundError('No encontrado'))
    await renderScreen()
    expect(screen.getByRole('alert')).toHaveTextContent('No se encontraron los pendientes o no tiene acceso a ellos.')
  })
})

describe('filtros de URL de Pendientes (T012)', () => {
  test('lee y escribe los filtros válidos; ignora los mal formados', () => {
    expect(treatmentPendingUrlState({ branch_id: '4', treatment_id: 'x', received_from: '2026-11-01', received_to: '30/11', page: '2' })).toEqual({
      filters: { branch_id: 4, received_from: '2026-11-01' },
      page: 2,
    })
    expect(treatmentPendingUrl({ branch_id: 4, generator_organization_id: 9 }, 3)).toBe('/admin/treatments/pending?branch_id=4&generator_organization_id=9&page=3')
    expect(treatmentPendingUrlState({ gestor_organization_id: '21' }).filters).toEqual({ gestor_organization_id: 21 })
    expect(treatmentPendingUrl({})).toBe('/admin/treatments/pending')
  })

  describe('spec 027 T021: residuos almacenados y cantidad por residuo', () => {
    beforeEach(() => {
      createMock.mockReset()
      pushMock.mockReset()
      placementsMock.mockReset()
      useRequireAuthMock.mockReset().mockReturnValue({ isAuthorized: true, user: { id: 1 }, isLoading: false })
    })

    const stored = () =>
      pendingLine({ stored_kg: '150.000', placements_count: 1, available_kg: '1000.000', eligible_branches: [{ id: 4, name: 'Planta Mosquera' }] })
    const placement = { placement_uuid: 'p-1', space: { id: 5, name: 'Bodega A' }, area: { id: 7, name: 'Bodega' }, floor: { id: 1, name: 'Piso 1' }, quantity_kg: '150.000', quantity_l: null }

    test('spec 027 FR-011 US6-1 pide de qué espacio sale, precargado con lo almacenado', async () => {
      createMock.mockResolvedValue({ uuid: 'trt-9' })
      placementsMock.mockResolvedValue([placement])
      listMock.mockResolvedValue(page([stored()], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
      await renderScreen()
      fireEvent.click(checkboxOf('Aceite usado'))
      expect(screen.getByRole('region', { name: 'Crear tratamiento' })).toHaveTextContent('Almacenado: 150 kg en 1 espacio')
      fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))

      const dialog = await screen.findByRole('dialog', { name: '¿De qué espacio sale?' })
      expect(placementsMock).toHaveBeenCalledWith('lot-11')
      expect(await within(dialog).findByLabelText('Sale de Bodega A (kg)')).toHaveValue('150')
      expect(createMock).not.toHaveBeenCalled()
      fireEvent.change(within(dialog).getByLabelText('Sale de Bodega A (kg)'), { target: { value: '100' } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))

      await waitFor(() =>
        expect(createMock).toHaveBeenCalledWith({ branch_id: 4, treatment_id: 7, lot_uuids: ['lot-11'], storage_sources: [{ placement_uuid: 'p-1', quantity_kg: 100 }] })
      )
      expect(pushMock).toHaveBeenCalledWith('/admin/treatments/executions/trt-9')
    })

    test('spec 027 Clarification 22 la cantidad por residuo viaja en quantities y limita lo que sale de los espacios', async () => {
      createMock.mockResolvedValue({ uuid: 'trt-9' })
      placementsMock.mockResolvedValue([placement])
      listMock.mockResolvedValue(page([stored()], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
      await renderScreen()
      fireEvent.click(checkboxOf('Aceite usado'))
      const quantity = screen.getByLabelText('Cantidad a tratar de Aceite usado (kg)')
      expect(quantity).toHaveValue('1000')
      fireEvent.change(quantity, { target: { value: '2000' } })
      fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))
      expect(screen.getByText('Supera el saldo disponible del residuo.')).toBeInTheDocument()
      expect(createMock).not.toHaveBeenCalled()

      fireEvent.change(quantity, { target: { value: '120' } })
      fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))
      const dialog = await screen.findByRole('dialog', { name: '¿De qué espacio sale?' })
      // Precarga hasta la cantidad a tratar.
      expect(await within(dialog).findByLabelText('Sale de Bodega A (kg)')).toHaveValue('120')
      fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
      await waitFor(() =>
        expect(createMock).toHaveBeenCalledWith({
          branch_id: 4,
          treatment_id: 7,
          lot_uuids: ['lot-11'],
          quantities: [{ lot_uuid: 'lot-11', quantity_kg: 120 }],
          storage_sources: [{ placement_uuid: 'p-1', quantity_kg: 120 }],
        })
      )
    })

    test('hallazgo del /code-review: si no cargan las ubicaciones no se confirma (no se manda storage_sources vacío)', async () => {
      placementsMock.mockRejectedValue(new ForbiddenError('No.'))
      listMock.mockResolvedValue(page([stored()], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
      await renderScreen()
      fireEvent.click(checkboxOf('Aceite usado'))
      fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))

      const dialog = await screen.findByRole('dialog', { name: '¿De qué espacio sale?' })
      expect(await within(dialog).findByText('No se pudieron cargar las ubicaciones. Cierre e intente de nuevo.')).toBeInTheDocument()
      expect(within(dialog).queryByText(/No se encontraron ubicaciones/)).not.toBeInTheDocument()
      expect(within(dialog).getByRole('button', { name: 'Confirmar' })).toBeDisabled()
      expect(createMock).not.toHaveBeenCalled()
    })

    test('spec 027 FR-011 STORAGE_SOURCES_REQUIRED con lots pide todos los residuos de una vez', async () => {
      const second = pendingLine({ lot_uuid: 'lot-14', name: 'Grasas', waste: { id: 8, name: 'Grasas', code: 'RES-0008' }, eligible_branches: [{ id: 4, name: 'Planta Mosquera' }] })
      createMock
        .mockRejectedValueOnce(
          new ApiValidationError('x', { storage_sources: ['Indique de qué espacio(s) sale.'] }, {
            code: 'STORAGE_SOURCES_REQUIRED',
            lot_uuid: 'lot-11',
            placements: [{ placement_uuid: 'p-7', space: { id: 9, name: 'Patio' }, quantity_kg: '40.000', quantity_l: null }],
            lots: [
              { lot_uuid: 'lot-11', placements: [{ placement_uuid: 'p-7', space: { id: 9, name: 'Patio' }, quantity_kg: '40.000', quantity_l: null }] },
              { lot_uuid: 'lot-14', placements: [{ placement_uuid: 'p-8', space: { id: 10, name: 'Tanque' }, quantity_kg: '20.000', quantity_l: '18.000' }] },
            ],
          })
        )
        .mockResolvedValueOnce({ uuid: 'trt-9' })
      listMock.mockResolvedValue(page([pendingLine({ eligible_branches: [{ id: 4, name: 'Planta Mosquera' }] }), second], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
      await renderScreen()
      fireEvent.click(checkboxOf('Aceite usado'))
      fireEvent.click(checkboxOf('Grasas'))
      fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))

      const dialog = await screen.findByRole('dialog', { name: '¿De qué espacio sale?' })
      expect(within(dialog).getByRole('region', { name: 'Aceite usado' })).toBeInTheDocument()
      expect(within(dialog).getByRole('region', { name: 'Grasas' })).toBeInTheDocument()
      expect(within(dialog).getByLabelText('Litros que salen de Tanque')).toHaveValue('18')
      fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
      await waitFor(() =>
        expect(createMock).toHaveBeenLastCalledWith(
          expect.objectContaining({
            storage_sources: [
              { placement_uuid: 'p-7', quantity_kg: 40 },
              { placement_uuid: 'p-8', quantity_kg: 20, quantity_l: 18 },
            ],
          })
        )
      )
    })

    test('spec 027 FR-011 si el servidor pide las fuentes (STORAGE_SOURCES_REQUIRED) se muestran sus ubicaciones', async () => {
      createMock
        .mockRejectedValueOnce(
          new ApiValidationError(
            'x',
            { storage_sources: ['El residuo tiene cantidad almacenada: indique de qué espacio(s) sale.'] },
            { code: 'STORAGE_SOURCES_REQUIRED', lot_uuid: 'lot-11', placements: [{ placement_uuid: 'p-7', space: { id: 9, name: 'Patio' }, quantity_kg: '40.000', quantity_l: null }] }
          )
        )
        .mockResolvedValueOnce({ uuid: 'trt-9' })
      // Pendientes aún no sabía que estaba almacenado.
      listMock.mockResolvedValue(page([pendingLine({ eligible_branches: [{ id: 4, name: 'Planta Mosquera' }] })], { filters: FILTER_OPTIONS, permissions: PERMISSIONS }))
      await renderScreen()
      fireEvent.click(checkboxOf('Aceite usado'))
      fireEvent.click(screen.getByRole('button', { name: 'Crear tratamiento' }))

      const dialog = await screen.findByRole('dialog', { name: '¿De qué espacio sale?' })
      expect(within(dialog).getByLabelText('Sale de Patio (kg)')).toHaveValue('40')
      fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
      await waitFor(() => expect(createMock).toHaveBeenLastCalledWith(expect.objectContaining({ storage_sources: [{ placement_uuid: 'p-7', quantity_kg: 40 }] })))
    })
  })
})
