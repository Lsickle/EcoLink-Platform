import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError, NotFoundError, RateLimitError } from 'app/lib/api-client'
import { WeightDistributionScreen } from './WeightDistributionScreen'
import { annulledWeightDistribution, confirmedWeightDistribution, weightDistributionDetail } from './weightDistributionTestFixtures'

const getMock = vi.fn()
const saveMock = vi.fn()
const confirmMock = vi.fn()
const importMock = vi.fn()
const annulMock = vi.fn()

vi.mock('app/features/admin/weightDistributionApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/weightDistributionApi')>()
  return {
    ...actual,
    getWeightDistribution: (...args: unknown[]) => getMock(...args),
    saveWeightDistributionDraft: (...args: unknown[]) => saveMock(...args),
    confirmWeightDistribution: (...args: unknown[]) => confirmMock(...args),
    importWeightDistribution: (...args: unknown[]) => importMock(...args),
    annulWeightDistribution: (...args: unknown[]) => annulMock(...args),
  }
})

vi.mock('app/provider/auth', () => ({
  useRequireAuth: () => ({ isAuthorized: true, user: { id: 1, is_platform_staff: false, permissions: ['weight_distributions.read'] }, isLoading: false }),
}))

const A_OIL = 'Generador A / Sede Norte — Aceite usado (Incineración · Veolia), kg'
const A_RAGS = 'Generador A / Sede Norte — Trapos (Incineración · Veolia), kg'

function groupHeader(name: string) {
  return screen.getByRole('columnheader', { name: new RegExp(`^${name}`) })
}

function unbalancedError(groups: { id: number; base_kg: string; sum_kg: string; difference_kg: string; empty_count?: number }[]) {
  return new ApiValidationError(
    'No cuadra',
    { groups: ['Hay grupos que no suman su base.'] },
    { code: 'GROUPS_UNBALANCED', message: 'No cuadra', groups }
  )
}

// Spec 020 (T020, US1 escenarios 1–4, FR-005–FR-012; T027, US3 escenario 3).
describe('WeightDistributionScreen (spec 020, T020/T027)', () => {
  beforeEach(() => {
    getMock.mockReset()
    saveMock.mockReset()
    confirmMock.mockReset()
    importMock.mockReset()
    annulMock.mockReset()
  })

  test('encabezado: recorrido, planta receptora, fecha de pesaje, estado y modo; matriz con los valores del servidor', async () => {
    getMock.mockResolvedValue(weightDistributionDetail())
    render(<WeightDistributionScreen uuid="wd-1" />)
    expect(await screen.findByText('REC-2026-0007')).toBeInTheDocument()
    expect(getMock).toHaveBeenCalledWith('wd-1')
    expect(screen.getByText('Planta Norte')).toBeInTheDocument()
    expect(screen.getByText('15/11/2026, 09:00')).toBeInTheDocument()
    expect(screen.getByText('Borrador')).toBeInTheDocument()
    expect(screen.getByText('Por el Subgestor')).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: A_OIL })).toHaveValue('300')
  })

  test('Guardar borrador envía todas las celdas habilitadas, con las vacías en null', async () => {
    getMock.mockResolvedValue(weightDistributionDetail())
    saveMock.mockResolvedValue(weightDistributionDetail({ version: 4 }))
    render(<WeightDistributionScreen uuid="wd-1" />)
    fireEvent.change(await screen.findByRole('textbox', { name: A_RAGS }), { target: { value: '' } })
    fireEvent.change(screen.getByRole('textbox', { name: A_OIL }), { target: { value: '299,5' } })
    expect(screen.getByText('Hay cambios sin guardar.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))
    await waitFor(() =>
      expect(saveMock).toHaveBeenCalledWith('wd-1', {
        expected_version: 3,
        cells: { '10:55:31': '299.500', '10:56:31': null, '10:55:32': '100.000', '20:70:32': '100.000' },
      })
    )
    expect(await screen.findByText('Borrador guardado.')).toBeInTheDocument()
    expect(screen.queryByText('Hay cambios sin guardar.')).not.toBeInTheDocument()
  })

  test('sin permissions.manage: solo lectura y sin acciones', async () => {
    getMock.mockResolvedValue(weightDistributionDetail({ permissions: { manage: false } }))
    render(<WeightDistributionScreen uuid="wd-1" />)
    expect(await screen.findByText('REC-2026-0007')).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Guardar borrador' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Confirmar distribución' })).not.toBeInTheDocument()
  })

  test('Confirmar se deshabilita con celdas vacías, con errores, con descuadre o con cambios sin guardar', async () => {
    getMock.mockResolvedValue(weightDistributionDetail())
    render(<WeightDistributionScreen uuid="wd-1" />)
    const confirm = await screen.findByRole('button', { name: 'Confirmar distribución' })
    expect(confirm).toBeEnabled()
    const oil = screen.getByRole('textbox', { name: A_OIL })

    fireEvent.change(oil, { target: { value: '' } })
    expect(confirm).toBeDisabled()
    fireEvent.change(oil, { target: { value: 'abc' } })
    expect(confirm).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Guardar borrador' })).toBeDisabled()
    fireEvent.change(oil, { target: { value: '299' } })
    expect(confirm).toBeDisabled()
    // Cuadra otra vez, pero sin guardar: confirmar tomaría la versión del servidor.
    fireEvent.change(oil, { target: { value: '300,0' } })
    expect(confirm).toBeDisabled()
    expect(screen.getByText('Guarde el borrador antes de confirmar.')).toBeInTheDocument()
  })

  test('Confirmar pide confirmación avisando que queda inmutable y deja la distribución en solo lectura', async () => {
    getMock.mockResolvedValue(weightDistributionDetail())
    confirmMock.mockResolvedValue(confirmedWeightDistribution())
    render(<WeightDistributionScreen uuid="wd-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Confirmar distribución' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(dialog).toHaveTextContent(/no se podrá modificar/)
    fireEvent.click(within(dialog).getByRole('button', { name: 'Confirmar' }))
    await waitFor(() => expect(confirmMock).toHaveBeenCalledWith('wd-1', { expected_version: 3 }))
    expect(await screen.findByText('Confirmada')).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Confirmar distribución' })).not.toBeInTheDocument()
  })

  test('422 GROUPS_UNBALANCED resalta los grupos del servidor y se limpia al editar una celda', async () => {
    getMock.mockResolvedValue(weightDistributionDetail())
    confirmMock.mockRejectedValue(unbalancedError([{ id: 10, base_kg: '500.000', sum_kg: '499.000', difference_kg: '-1.000' }]))
    render(<WeightDistributionScreen uuid="wd-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Confirmar distribución' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Confirmar' }))
    await waitFor(() => expect(groupHeader('Incineración · Veolia')).toHaveAttribute('data-unbalanced', 'true'))
    expect(groupHeader('Celda de seguridad · Ecoserv')).toHaveAttribute('data-unbalanced', 'false')
    expect(screen.getByRole('alert')).toHaveTextContent('Incineración · Veolia')
    expect(screen.getByRole('alert')).toHaveTextContent('−1 kg')

    // Mismo valor en gramos: cuadra en el cliente, y el resaltado del servidor se va.
    fireEvent.change(screen.getByRole('textbox', { name: A_OIL }), { target: { value: '300,0' } })
    expect(groupHeader('Incineración · Veolia')).toHaveAttribute('data-unbalanced', 'false')
  })

  test('422 GROUPS_UNBALANCED informa las celdas vacías del grupo (empty_count)', async () => {
    getMock.mockResolvedValue(weightDistributionDetail())
    confirmMock.mockRejectedValue(
      unbalancedError([{ id: 10, base_kg: '500.000', sum_kg: '300.000', difference_kg: '-200.000', empty_count: 2 }])
    )
    render(<WeightDistributionScreen uuid="wd-1" />)
    fireEvent.click(await screen.findByRole('button', { name: 'Confirmar distribución' }))
    fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Confirmar' }))
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('2 celdas vacías'))
  })

  test('errores de validación por celda del 422 se muestran en la celda', async () => {
    getMock.mockResolvedValue(weightDistributionDetail())
    saveMock.mockRejectedValue(new ApiValidationError('Datos inválidos', { 'cells.10:55:31': ['El valor no puede ser negativo.'] }))
    render(<WeightDistributionScreen uuid="wd-1" />)
    fireEvent.change(await screen.findByRole('textbox', { name: A_OIL }), { target: { value: '299' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))
    expect(await screen.findByText('El valor no puede ser negativo.')).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: A_OIL })).toHaveAttribute('aria-invalid', 'true')
  })

  test('409 DISTRIBUTION_CHANGED: avisa que otra persona la cambió y recarga', async () => {
    getMock.mockResolvedValueOnce(weightDistributionDetail()).mockResolvedValueOnce(weightDistributionDetail({ version: 5 }))
    saveMock.mockRejectedValue(new ConflictError('Cambió', { code: 'DISTRIBUTION_CHANGED', message: 'Cambió' }))
    render(<WeightDistributionScreen uuid="wd-1" />)
    fireEvent.change(await screen.findByRole('textbox', { name: A_OIL }), { target: { value: '299' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))
    expect(await screen.findByText(/Otra persona cambió la distribución/)).toBeInTheDocument()
    await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
    await waitFor(() => expect(screen.getByRole('textbox', { name: A_OIL })).toHaveValue('300'))
  })

  test('422 CONFIRMED_IMMUTABLE: recarga y queda en solo lectura', async () => {
    getMock.mockResolvedValueOnce(weightDistributionDetail()).mockResolvedValueOnce(confirmedWeightDistribution())
    saveMock.mockRejectedValue(
      new ApiValidationError('Ya confirmada', { distribution: ['Ya confirmada'] }, { code: 'CONFIRMED_IMMUTABLE', message: 'Ya confirmada' })
    )
    render(<WeightDistributionScreen uuid="wd-1" />)
    fireEvent.change(await screen.findByRole('textbox', { name: A_OIL }), { target: { value: '299' } })
    fireEvent.click(screen.getByRole('button', { name: 'Guardar borrador' }))
    expect(await screen.findByText(/ya fue confirmada/)).toBeInTheDocument()
    await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
    expect(await screen.findByText('Confirmada')).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
  })

  test('confirmada: solo lectura con quién y cuándo la confirmó', async () => {
    getMock.mockResolvedValue(confirmedWeightDistribution())
    render(<WeightDistributionScreen uuid="wd-1" />)
    expect(await screen.findByText('Confirmada')).toBeInTheDocument()
    expect(screen.getByText('Ana P.')).toBeInTheDocument()
    expect(screen.getByText('15/11/2026, 12:00')).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Guardar borrador' })).not.toBeInTheDocument()
  })

  // T027 (US3 escenario 3, FR-016).
  test('automática: etiqueta "Automática", explicación y solo lectura aunque tenga manage', async () => {
    getMock.mockResolvedValue(confirmedWeightDistribution({ mode: 'AUTOMATIC', confirmed_by: null, permissions: { manage: true } }))
    render(<WeightDistributionScreen uuid="wd-1" />)
    expect(await screen.findByText('Automática')).toBeInTheDocument()
    expect(screen.getByText(/en proporción al peso cargado/)).toBeInTheDocument()
    expect(screen.getByText('El sistema')).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Guardar borrador' })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Confirmar distribución' })).not.toBeInTheDocument()
  })

  test('404: distribución inexistente o no visible', async () => {
    getMock.mockRejectedValue(new NotFoundError('No encontrado'))
    render(<WeightDistributionScreen uuid="nope" />)
    expect(await screen.findByRole('alert')).toHaveTextContent('No se encontró la distribución o no tiene acceso a ella.')
  })

  // T035 (US2, FR-013–FR-015): plantilla solo en un borrador del Subgestor con manage.
  describe('plantilla de Excel (T035)', () => {
    function xlsx() {
      return new File(['x'], 'plantilla.xlsx')
    }

    function upload() {
      fireEvent.change(screen.getByLabelText('Archivo de la plantilla (.xlsx)'), { target: { files: [xlsx()] } })
      fireEvent.click(screen.getByRole('button', { name: 'Cargar plantilla' }))
    }

    test('en borrador con manage se ofrece la plantilla', async () => {
      getMock.mockResolvedValue(weightDistributionDetail())
      render(<WeightDistributionScreen uuid="wd-1" />)
      expect(await screen.findByRole('region', { name: 'Plantilla de Excel' })).toBeInTheDocument()
      expect(screen.getByRole('button', { name: 'Descargar plantilla' })).toBeInTheDocument()
    })

    test.each([
      ['sin manage', weightDistributionDetail({ permissions: { manage: false } })],
      ['confirmada', confirmedWeightDistribution()],
      ['automática', confirmedWeightDistribution({ mode: 'AUTOMATIC', permissions: { manage: true } })],
    ])('%s: sin plantilla', async (_label, detail) => {
      getMock.mockResolvedValue(detail)
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByText('REC-2026-0007')
      expect(screen.queryByRole('button', { name: 'Descargar plantilla' })).not.toBeInTheDocument()
    })

    test('al aceptarse, la matriz toma los valores de la plantilla', async () => {
      getMock.mockResolvedValue(weightDistributionDetail())
      const base = weightDistributionDetail()
      const imported = weightDistributionDetail({
        version: 4,
        cells: {
          ...base.cells,
          '10:55:31': { ...base.cells['10:55:31']!, quantity_kg: '250.000' },
          '10:56:31': { ...base.cells['10:56:31']!, quantity_kg: '150.000' },
        },
      })
      importMock.mockResolvedValue({ import: { uuid: 'imp-1', status: 'ACCEPTED' }, distribution: imported })
      render(<WeightDistributionScreen uuid="wd-1" />)
      expect(await screen.findByRole('textbox', { name: A_OIL })).toHaveValue('300')
      upload()
      await waitFor(() => expect(screen.getByRole('textbox', { name: A_OIL })).toHaveValue('250'))
      expect(screen.getByRole('textbox', { name: A_RAGS })).toHaveValue('150')
      expect(importMock).toHaveBeenCalledWith('wd-1', expect.any(File))
    })

    test('con cambios sin guardar avisa que la carga los reemplaza', async () => {
      getMock.mockResolvedValue(weightDistributionDetail())
      render(<WeightDistributionScreen uuid="wd-1" />)
      fireEvent.change(await screen.findByRole('textbox', { name: A_OIL }), { target: { value: '299' } })
      expect(screen.getByText('Hay cambios sin guardar: cargar una plantilla los reemplaza.')).toBeInTheDocument()
    })

    test('422 CONFIRMED_IMMUTABLE al cargar: recarga en solo lectura', async () => {
      getMock.mockResolvedValueOnce(weightDistributionDetail()).mockResolvedValueOnce(confirmedWeightDistribution())
      importMock.mockRejectedValue(
        new ApiValidationError('Ya está confirmada.', { distribution: ['Ya está confirmada.'] }, { code: 'CONFIRMED_IMMUTABLE' })
      )
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByRole('textbox', { name: A_OIL })
      upload()
      expect(await screen.findByText('La distribución ya fue confirmada y no admite cambios. Se cargó en solo lectura.')).toBeInTheDocument()
      await waitFor(() => expect(screen.queryByRole('textbox')).not.toBeInTheDocument())
      expect(getMock).toHaveBeenCalledTimes(2)
    })
  })

  // T045 (US4 escenario 5, FR-019): línea de tiempo en el orden del servidor.
  test('línea de tiempo: tipo, usuario u "El sistema", organización y fecha', async () => {
    getMock.mockResolvedValue(
      confirmedWeightDistribution({
        timeline: [
          { type: 'CREATED', at: '2026-11-15T14:05:00Z', user: null, organization: null, detail: {} },
          { type: 'DRAFT_SAVED', at: '2026-11-15T15:00:00Z', user: { name: 'Ana P.' }, organization: { name: 'Transportes Andes' }, detail: {} },
          { type: 'IMPORT_REJECTED', at: '2026-11-15T15:30:00Z', user: { name: 'Ana P.' }, organization: { name: 'Transportes Andes' }, detail: { error_count: 3 } },
          { type: 'IMPORT_ACCEPTED', at: '2026-11-15T16:00:00Z', user: { name: 'Ana P.' }, organization: { name: 'Transportes Andes' }, detail: {} },
          { type: 'CONFIRMED', at: '2026-11-15T17:00:00Z', user: { name: 'Luis R.' }, organization: { name: 'Transportes Andes' }, detail: {} },
          { type: 'AUTO_CONFIRMED', at: '2026-11-15T17:05:00Z', user: null, organization: null, detail: {} },
        ],
      })
    )
    render(<WeightDistributionScreen uuid="wd-1" />)
    const list = await screen.findByRole('list', { name: 'Línea de tiempo' })
    const items = within(list).getAllByRole('listitem')
    expect(items.map((item) => item.textContent)).toEqual([
      'Distribución preparadaEl sistema · 15/11/2026, 09:05',
      'Borrador guardadoAna P. (Transportes Andes) · 15/11/2026, 10:00',
      'Plantilla rechazada3 erroresAna P. (Transportes Andes) · 15/11/2026, 10:30',
      'Plantilla cargadaAna P. (Transportes Andes) · 15/11/2026, 11:00',
      'ConfirmadaLuis R. (Transportes Andes) · 15/11/2026, 12:00',
      'Confirmada automáticamenteEl sistema · 15/11/2026, 12:05',
    ])
  })

  test('línea de tiempo vacía', async () => {
    getMock.mockResolvedValue(weightDistributionDetail())
    render(<WeightDistributionScreen uuid="wd-1" />)
    expect(await screen.findByText('Todavía no hay eventos registrados.')).toBeInTheDocument()
  })

  // T056 (US5, FR-025, Clarification 21, contracts §4b): anulación.
  describe('anulación (T056)', () => {
    const REASON = 'Motivo de la anulación'

    function openDialog() {
      fireEvent.click(screen.getByRole('button', { name: 'Anular distribución' }))
      return screen.getByRole('alertdialog')
    }

    test('confirmada con permissions.annul: botón "Anular distribución"', async () => {
      getMock.mockResolvedValue(confirmedWeightDistribution({ permissions: { manage: true, annul: true } }))
      render(<WeightDistributionScreen uuid="wd-1" />)
      expect(await screen.findByRole('button', { name: 'Anular distribución' })).toBeInTheDocument()
    })

    test.each([
      ['confirmada sin annul', confirmedWeightDistribution({ permissions: { manage: true, annul: false } })],
      ['borrador con annul', weightDistributionDetail({ permissions: { manage: true, annul: true } })],
      ['anulada', annulledWeightDistribution()],
    ])('%s: sin botón de anular', async (_label, detail) => {
      getMock.mockResolvedValue(detail)
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByText('REC-2026-0007')
      expect(screen.queryByRole('button', { name: 'Anular distribución' })).not.toBeInTheDocument()
    })

    test('el diálogo avisa que se preparará una nueva, exige el motivo y cuenta los caracteres', async () => {
      getMock.mockResolvedValue(confirmedWeightDistribution({ permissions: { manage: true, annul: true } }))
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByRole('button', { name: 'Anular distribución' })
      const dialog = openDialog()
      expect(within(dialog).getByText(/Se preparará una\s+nueva distribución para este descargue/)).toBeInTheDocument()
      const reason = within(dialog).getByRole('textbox', { name: /Motivo/ })
      expect(reason).toHaveAttribute('maxLength', '2000')
      expect(within(dialog).getByText('0 / 2000')).toBeInTheDocument()
      const submit = within(dialog).getByRole('button', { name: 'Anular' })
      fireEvent.click(submit)
      expect(within(dialog).getByText('Escriba el motivo de la anulación.')).toBeInTheDocument()
      expect(annulMock).not.toHaveBeenCalled()
      fireEvent.change(reason, { target: { value: '   ' } })
      fireEvent.click(submit)
      expect(annulMock).not.toHaveBeenCalled()
      fireEvent.change(reason, { target: { value: 'Error' } })
      expect(within(dialog).getByText('5 / 2000')).toBeInTheDocument()
    })

    test('al confirmar llama al API con la versión y el motivo, y muestra la anulada', async () => {
      getMock.mockResolvedValue(confirmedWeightDistribution({ permissions: { manage: true, annul: true } }))
      annulMock.mockResolvedValue(annulledWeightDistribution({ annulment_reason: REASON, replaced_by_uuid: null }))
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByRole('button', { name: 'Anular distribución' })
      const dialog = openDialog()
      fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: `  ${REASON}  ` } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Anular' }))
      await waitFor(() => expect(annulMock).toHaveBeenCalledWith('wd-1', { expected_version: 4, reason: REASON }))
      const banner = await screen.findByRole('region', { name: 'Distribución anulada' })
      expect(within(banner).getByText(REASON)).toBeInTheDocument()
      expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Anular distribución' })).not.toBeInTheDocument()
    })

    test('anulada: solo lectura, banner con motivo, quién y cuándo, y enlace a la vigente', async () => {
      getMock.mockResolvedValue(annulledWeightDistribution())
      render(<WeightDistributionScreen uuid="wd-1" />)
      const banner = await screen.findByRole('region', { name: 'Distribución anulada' })
      expect(within(banner).getByText('Se digitó mal la sede del Generador B.')).toBeInTheDocument()
      expect(within(banner).getByText('Luis R.')).toBeInTheDocument()
      expect(within(banner).getByText('16/11/2026, 10:30')).toBeInTheDocument()
      expect(within(banner).getByRole('link', { name: 'Ver la distribución vigente' })).toHaveAttribute(
        'href',
        '/admin/weight-distributions/wd-2'
      )
      expect(screen.getAllByText('Anulada').length).toBeGreaterThan(0)
      expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Guardar borrador' })).not.toBeInTheDocument()
      expect(screen.queryByRole('button', { name: 'Descargar plantilla' })).not.toBeInTheDocument()
    })

    test('anulada sin reemplazo todavía: "se está preparando" y botón para recargar', async () => {
      getMock
        .mockResolvedValueOnce(annulledWeightDistribution({ replaced_by_uuid: null }))
        .mockResolvedValueOnce(annulledWeightDistribution({ replaced_by_uuid: 'wd-2' }))
      render(<WeightDistributionScreen uuid="wd-1" />)
      const banner = await screen.findByRole('region', { name: 'Distribución anulada' })
      expect(within(banner).getByText('La nueva distribución se está preparando.')).toBeInTheDocument()
      fireEvent.click(within(banner).getByRole('button', { name: 'Recargar' }))
      expect(await screen.findByRole('link', { name: 'Ver la distribución vigente' })).toBeInTheDocument()
      expect(getMock).toHaveBeenCalledTimes(2)
    })

    test('con annulled_predecessors: avisa que reemplaza a una anulada, con enlace', async () => {
      getMock.mockResolvedValue(
        weightDistributionDetail({
          uuid: 'wd-2',
          annulled_predecessors: [
            { uuid: 'wd-1', annulled_at: '2026-11-16T15:30:00Z', annulled_by: { name: 'Luis R.' }, reason: 'Sede equivocada' },
          ],
        })
      )
      render(<WeightDistributionScreen uuid="wd-2" />)
      const note = await screen.findByRole('note', { name: 'Reemplaza a una distribución anulada' })
      expect(within(note).getByText(/Sede equivocada/)).toBeInTheDocument()
      expect(within(note).getByRole('link', { name: 'Ver la distribución anulada' })).toHaveAttribute(
        'href',
        '/admin/weight-distributions/wd-1'
      )
    })

    test('409 DISTRIBUTION_CHANGED al anular: aviso y recarga', async () => {
      getMock
        .mockResolvedValueOnce(confirmedWeightDistribution({ permissions: { manage: true, annul: true } }))
        .mockResolvedValueOnce(annulledWeightDistribution())
      annulMock.mockRejectedValue(new ConflictError('Cambió.', { code: 'DISTRIBUTION_CHANGED', message: 'Cambió.' }))
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByRole('button', { name: 'Anular distribución' })
      const dialog = openDialog()
      fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: REASON } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Anular' }))
      expect(await screen.findByText(/Otra persona cambió la distribución/)).toBeInTheDocument()
      await waitFor(() => expect(getMock).toHaveBeenCalledTimes(2))
      expect(await screen.findByRole('region', { name: 'Distribución anulada' })).toBeInTheDocument()
    })

    test('429: "Demasiados intentos, espere un momento" dentro del diálogo', async () => {
      getMock.mockResolvedValue(confirmedWeightDistribution({ permissions: { manage: true, annul: true } }))
      annulMock.mockRejectedValue(new RateLimitError(60))
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByRole('button', { name: 'Anular distribución' })
      const dialog = openDialog()
      fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: REASON } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Anular' }))
      expect(await within(dialog).findByText('Demasiados intentos, espere un momento.')).toBeInTheDocument()
    })

    test('422 ALREADY_ANNULLED: muestra el mensaje del servidor y recarga', async () => {
      getMock
        .mockResolvedValueOnce(confirmedWeightDistribution({ permissions: { manage: true, annul: true } }))
        .mockResolvedValueOnce(annulledWeightDistribution())
      annulMock.mockRejectedValue(
        new ApiValidationError('Ya está anulada.', { distribution: ['Ya está anulada.'] }, { code: 'ALREADY_ANNULLED' })
      )
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByRole('button', { name: 'Anular distribución' })
      const dialog = openDialog()
      fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: REASON } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Anular' }))
      expect(await screen.findByText('Ya está anulada.')).toBeInTheDocument()
      expect(await screen.findByRole('region', { name: 'Distribución anulada' })).toBeInTheDocument()
    })

    // Spec 021 (T034, ECO-441, contracts §10): la distribución respalda un certificado emitido.
    test('422 CERTIFIED: explica que primero hay que revocar el certificado', async () => {
      getMock.mockResolvedValue(confirmedWeightDistribution({ permissions: { manage: true, annul: true } }))
      annulMock.mockRejectedValue(
        new ApiValidationError('No se puede anular.', { distribution: ['No se puede anular.'] }, { code: 'CERTIFIED' })
      )
      render(<WeightDistributionScreen uuid="wd-1" />)
      await screen.findByRole('button', { name: 'Anular distribución' })
      const dialog = openDialog()
      fireEvent.change(within(dialog).getByRole('textbox', { name: /Motivo/ }), { target: { value: REASON } })
      fireEvent.click(within(dialog).getByRole('button', { name: 'Anular' }))
      expect(
        await screen.findByText('Esta distribución respalda un certificado emitido. Primero hay que revocar el certificado.')
      ).toBeInTheDocument()
    })

    test('línea de tiempo: evento ANNULLED con el motivo', async () => {
      getMock.mockResolvedValue(
        annulledWeightDistribution({
          timeline: [
            {
              type: 'ANNULLED',
              at: '2026-11-16T15:30:00Z',
              user: { name: 'Luis R.' },
              organization: { name: 'Transportes Andes' },
              detail: { reason: 'Sede equivocada' },
            },
          ],
        })
      )
      render(<WeightDistributionScreen uuid="wd-1" />)
      const list = await screen.findByRole('list', { name: 'Línea de tiempo' })
      expect(within(list).getAllByRole('listitem').map((item) => item.textContent)).toEqual([
        'AnuladaMotivo: Sede equivocadaLuis R. (Transportes Andes) · 16/11/2026, 10:30',
      ])
    })
  })
})
