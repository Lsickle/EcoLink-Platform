import { render, screen, within } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { CertificateItemsForm } from './CertificateItemsForm'
import { itemDisposalMethod, itemTreatmentRange } from './certificateFormat'
import { certificateDetail, certificateItem, lotNeed, treatmentSummary } from './certificateTestFixtures'

// Spec 021 (T020, US1 escenarios 3 y 4, FR-005) ajustado por la spec 025
// (T016, FR-012, US3 escenarios 2 y 4): las fechas de tratamiento y el método
// de disposición ya no se escriben a mano en el borrador; salen de los
// tratamientos finalizados (`treatment_summary`), en solo lectura.
describe('fechas y método del certificado (spec 025 FR-012, antes validación local de la spec 021 FR-006)', () => {
  test('borrador: el rango sale de la primera fecha de inicio y la última de fin de los tratamientos', () => {
    const item = certificateItem({ treated_from: '2026-11-01', treated_until: '2026-11-02', treatment_summary: treatmentSummary() })
    expect(itemTreatmentRange(item, true)).toBe('21/11/2026 – 24/11/2026')
    // Emitido: lo que quedó guardado al emitir (FR-014, los emitidos no cambian).
    expect(itemTreatmentRange(item, false)).toBe('01/11/2026 – 02/11/2026')
  })

  test('borrador sin tratamientos finalizados: no hay fechas ni método todavía', () => {
    const item = certificateItem({ treatment_summary: null })
    expect(itemTreatmentRange(item, true)).toBeNull()
    expect(itemDisposalMethod(item, true)).toBeNull()
  })

  // Contrato final §10: un residuo tratado solo por cierre de saldo no tiene fechas y conserva el método precargado.
  test('spec 025 FR-010 residuo cerrado solo por saldo: sin fechas y con el método precargado', () => {
    const item = certificateItem({
      disposal_method: 'Incineración (Térmico)',
      treatment_summary: treatmentSummary({ treated_from: null, treated_until: null, methods: [], executions: [], is_treated: true }),
    })
    expect(itemTreatmentRange(item, true)).toBe('Saldo cerrado sin tratamiento')
    expect(itemDisposalMethod(item, true)).toBe('Incineración (Térmico)')
  })

  test('spec 025 US3 escenario 4 dos tratamientos con métodos distintos: se muestran ambos, sin repetir', () => {
    const item = certificateItem({ treatment_summary: treatmentSummary({ methods: ['Incineración', 'Coprocesamiento', 'Incineración'] }) })
    expect(itemDisposalMethod(item, true)).toBe('Incineración · Coprocesamiento')
    expect(itemDisposalMethod(certificateItem({ disposal_method: 'Guardado' }), false)).toBe('Guardado')
  })
})

describe('CertificateItemsForm (T020, ajustado por la spec 025 T016)', () => {
  test('tabla por residuo: nombre, corriente y peligrosidad, cantidad, tratamiento, método, fechas y tratamientos', () => {
    const items = certificateDetail().items.map((item) => ({ ...item, treatment_summary: treatmentSummary() }))
    render(<CertificateItemsForm items={items} isDraft />)
    const table = screen.getByRole('table', { name: 'Residuos del certificado' })
    const headers = within(table).getAllByRole('columnheader').map((cell) => cell.textContent)
    expect(headers).toEqual(['Residuo', 'Corriente y peligrosidad', 'Cantidad', 'Tratamiento', 'Método de disposición final', 'Fecha de tratamiento', 'Tratamientos'])
    const row = within(table).getByRole('row', { name: /Aceite usado/ })
    expect(within(row).getByText('Y8')).toBeInTheDocument()
    expect(within(row).getByText('Tóxico')).toBeInTheDocument()
    expect(within(row).getByText('120,5 kg')).toBeInTheDocument()
    expect(within(row).getByText('Incineración')).toBeInTheDocument()
    expect(within(row).getByText('Incineración controlada')).toBeInTheDocument()
    expect(within(row).getByText('21/11/2026 – 24/11/2026')).toBeInTheDocument()
  })

  test('spec 025 US3 escenario 2 el borrador no tiene campos: el método y las fechas son de solo lectura, con enlace a cada tratamiento', () => {
    render(<CertificateItemsForm items={[certificateItem({ treatment_summary: treatmentSummary() })]} isDraft />)
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.queryByLabelText(/Tratado desde/)).not.toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'TRT-2026-000001' })).toHaveAttribute('href', '/admin/treatments/executions/trt-1')
    expect(screen.getByRole('link', { name: 'TRT-2026-000002' })).toHaveAttribute('href', '/admin/treatments/executions/trt-2')
  })

  test('residuo resaltado (pendiente de tratar al emitir) y sin tratamiento finalizado', () => {
    render(<CertificateItemsForm items={certificateDetail().items} isDraft highlightedIds={[1]} />)
    const row = screen.getByRole('row', { name: /Aceite usado/ })
    expect(row).toHaveAttribute('data-highlighted', 'true')
    expect(within(row).getAllByText('Sin tratamiento finalizado')).toHaveLength(2)
    expect(screen.getByRole('row', { name: /Trapos contaminados/ })).not.toHaveAttribute('data-highlighted')
  })

  test('spec 028 FR-008 residuo sin disponible suficiente: muestra lo que falta', () => {
    render(<CertificateItemsForm items={[certificateItem({ treatment_summary: treatmentSummary({ balance_kg: '200.000', is_treated: false, ready: false }) })]} isDraft />)
    expect(screen.getByRole('row', { name: /Aceite usado/ })).toHaveTextContent('Faltan 200 kg tratados')
  })

  // Spec 028 (T020, FR-012, US3 escenarios 1–3 y 5, contracts §3).
  test('spec 028 FR-012 por ítem: lote de origen, necesario, disponible y faltante (uno por lote)', () => {
    const item = certificateItem({
      treatment_summary: treatmentSummary({
        ready: false,
        is_treated: false,
        balance_kg: '200.000',
        lots: [lotNeed(), lotNeed({ lot_uuid: 'lot-11', kind: 'PER_WASTE', name: 'Aceite usado', needed_kg: '20.000', available_kg: '30.000', missing_kg: '0.000' })],
      }),
    })
    render(<CertificateItemsForm items={[item]} isDraft />)
    const headers = screen.getAllByRole('columnheader').map((header) => header.textContent)
    expect(headers).toContain('Lote de origen')
    const lots = screen.getByRole('list', { name: 'Lotes de origen de Aceite usado' })
    const [grouped, perWaste] = within(lots).getAllByRole('listitem')
    expect(grouped).toHaveTextContent('Agrupado Incineración · MDE-2026-000001')
    expect(within(grouped!).getByText('Agrupado')).toBeInTheDocument()
    expect(grouped).toHaveTextContent('Necesario 700 kg')
    expect(grouped).toHaveTextContent('Disponible 500 kg')
    expect(grouped).toHaveTextContent('Faltan 200 kg')
    expect(perWaste).toHaveTextContent('Necesario 20 kg')
    expect(perWaste).toHaveTextContent('Disponible 30 kg')
    expect(perWaste).toHaveTextContent('Alcanza')
  })

  test('spec 028 SC-005 sin lotes (generador, Subgestor, matriz) no aparece la columna', () => {
    render(<CertificateItemsForm items={[certificateItem({ treatment_summary: treatmentSummary({ lots: [] }) })]} isDraft />)
    expect(screen.queryByRole('columnheader', { name: 'Lote de origen' })).not.toBeInTheDocument()
  })

  test('spec 028 Clarification 19 emitido: lo comprometido por lote y el respaldo heredado', () => {
    const item = certificateItem({
      treated_from: '2026-11-21',
      treated_until: '2026-11-22',
      treatment_summary: treatmentSummary({ lots: [lotNeed({ needed_kg: '320.000', available_kg: null, missing_kg: '0.000', legacy_kg: '20.000' })] }),
    })
    render(<CertificateItemsForm items={[item]} isDraft={false} />)
    const lot = within(screen.getByRole('list', { name: 'Lotes de origen de Aceite usado' })).getByRole('listitem')
    expect(lot).toHaveTextContent('Comprometido 320 kg')
    expect(lot).toHaveTextContent('Emitido antes de Tratamientos: 20 kg')
    expect(lot).not.toHaveTextContent('Disponible')
  })

  test('emitido: el método y el rango guardados como texto', () => {
    const items = [certificateItem({ treated_from: '2026-11-21', treated_until: '2026-11-22' })]
    render(<CertificateItemsForm items={items} isDraft={false} />)
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.getByText('Incineración controlada')).toBeInTheDocument()
    expect(screen.getByText('21/11/2026 – 22/11/2026')).toBeInTheDocument()
  })
})
