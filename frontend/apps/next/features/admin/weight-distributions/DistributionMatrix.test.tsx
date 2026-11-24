import { fireEvent, render, screen, within } from '@testing-library/react'
import { useState } from 'react'
import { describe, expect, test, vi } from 'vitest'
import type { WeightDistributionDetail } from 'app/features/admin/weightDistributionTypes'
import { DistributionMatrix } from './DistributionMatrix'
import {
  distributionMatrixSummary,
  initialMatrixValues,
  matrixCellPayload,
  parseCellGrams,
} from './distributionMatrixMath'

// Dos grupos y dos generadores/sede (contracts §2):
//   grupo 10 Incineración · Veolia (base 500): Aceite usado (10:55), Trapos (10:56)
//   grupo 20 Celda de seguridad · Ecoserv (base 100): Lodos (20:70)
// Celdas con carga: 10:55:31, 10:56:31, 10:55:32, 20:70:32.
// Bloqueadas: 10:56:32 (B no cargó trapos) y 20:70:31 (A no cargó lodos).
function distribution(overrides: Partial<WeightDistributionDetail> = {}): WeightDistributionDetail {
  return {
    uuid: 'wd-1',
    mode: 'SUBGESTOR',
    status: { code: 'DRAFT', name: 'Borrador' },
    version: 3,
    structure_hash: 'h',
    reception: { uuid: 'r-1', weighed_at: null, route_code: 'RT-1', receiving_organization: { id: 1, name: 'Planta' } },
    groups: [
      {
        id: 10,
        treatment: { id: 1, name: 'Incineración' },
        gestor: { id: 2, name: 'Veolia' },
        base_kg: '500.000',
        base_source: 'SCALE',
        conciliation_uuid: null,
        sum_kg: '500.000',
        difference_kg: '0.000',
      },
      {
        id: 20,
        treatment: { id: 3, name: 'Celda de seguridad' },
        gestor: { id: 4, name: 'Ecoserv' },
        base_kg: '100.000',
        base_source: 'AGREED',
        conciliation_uuid: 'c-1',
        sum_kg: '100.000',
        difference_kg: '0.000',
      },
    ],
    columns: [
      { key: '10:55', group_id: 10, waste: { id: 55, name: 'Aceite usado' } },
      { key: '10:56', group_id: 10, waste: { id: 56, name: 'Trapos' } },
      { key: '20:70', group_id: 20, waste: { id: 70, name: 'Lodos' } },
    ],
    rows: [
      { key: '7:31', generator: { id: 7, name: 'Generador A' }, branch: { id: 31, name: 'Sede Norte' } },
      { key: '8:32', generator: { id: 8, name: 'Generador B' }, branch: { id: 32, name: 'Sede Sur' } },
    ],
    cells: {
      '10:55:31': { quantity_kg: '300.000', suggested_kg: '300.000', loaded_kg: '290.000', line_count: 1 },
      '10:56:31': { quantity_kg: '100.000', suggested_kg: '100.000', loaded_kg: '95.000', line_count: 1 },
      '10:55:32': { quantity_kg: '100.000', suggested_kg: '100.000', loaded_kg: '100.000', line_count: 2 },
      '20:70:32': { quantity_kg: '100.000', suggested_kg: '100.000', loaded_kg: '98.000', line_count: 1 },
    },
    confirmed_at: null,
    confirmed_by: null,
    timeline: [],
    permissions: { manage: true },
    ...overrides,
  }
}

const A_OIL = 'Generador A / Sede Norte — Aceite usado (Incineración · Veolia), kg'
const A_RAGS = 'Generador A / Sede Norte — Trapos (Incineración · Veolia), kg'
const B_OIL = 'Generador B / Sede Sur — Aceite usado (Incineración · Veolia), kg'
const B_SLUDGE = 'Generador B / Sede Sur — Lodos (Celda de seguridad · Ecoserv), kg'

function Controlled(props: { detail?: WeightDistributionDetail; onChange?: (key: string, raw: string) => void; serverUnbalancedGroupIds?: number[]; cellErrors?: Record<string, string> }) {
  const detail = props.detail ?? distribution()
  const [values, setValues] = useState(() => initialMatrixValues(detail))
  return (
    <DistributionMatrix
      distribution={detail}
      values={values}
      onChange={(key, raw) => {
        props.onChange?.(key, raw)
        setValues((current) => ({ ...current, [key]: raw }))
      }}
      serverUnbalancedGroupIds={props.serverUnbalancedGroupIds}
      cellErrors={props.cellErrors}
    />
  )
}

function groupHeader(name: string) {
  return screen.getByRole('columnheader', { name: new RegExp(`^${name}`) })
}

function type(label: string, value: string) {
  fireEvent.change(screen.getByRole('textbox', { name: label }), { target: { value } })
}

// Spec 020 (T019, FR-005, FR-007, FR-009, US1 escenarios 1–3).
describe('DistributionMatrix (spec 020, T019)', () => {
  test('FR-005: encabezado de dos niveles y filas generador / sede', () => {
    render(<Controlled />)
    const incineration = groupHeader('Incineración · Veolia')
    expect(incineration).toHaveAttribute('colspan', '2')
    expect(groupHeader('Celda de seguridad · Ecoserv')).toHaveAttribute('colspan', '1')
    for (const waste of ['Aceite usado', 'Trapos', 'Lodos']) {
      expect(screen.getByRole('columnheader', { name: waste })).toBeInTheDocument()
    }
    const rowA = screen.getByRole('rowheader', { name: /Generador A/ })
    expect(rowA).toHaveTextContent('Sede Norte')
    expect(screen.getByRole('rowheader', { name: /Generador B/ })).toHaveTextContent('Sede Sur')
    // Columna de generador/sede fija al desplazar en horizontal.
    expect(rowA.className).toContain('sticky')
  })

  test('FR-005: solo las celdas con carga son editables; las demás bloqueadas en gris', () => {
    render(<Controlled />)
    expect(screen.getAllByRole('textbox')).toHaveLength(4)
    for (const label of [A_OIL, A_RAGS, B_OIL, B_SLUDGE]) {
      expect(screen.getByRole('textbox', { name: label })).toBeInTheDocument()
    }
    const blocked = document.querySelectorAll('[data-blocked="true"]')
    expect(blocked).toHaveLength(2)
    for (const cell of Array.from(blocked)) {
      expect(cell.className).toContain('bg-muted')
      expect(cell).toHaveTextContent('Sin carga')
      expect(cell.querySelector('input')).toBeNull()
    }
  })

  test('arranca con los valores del servidor con coma decimal', () => {
    const detail = distribution()
    detail.cells['10:55:31'].quantity_kg = '299.500'
    detail.cells['10:56:31'].quantity_kg = '100.500'
    render(<Controlled detail={detail} />)
    expect(screen.getByRole('textbox', { name: A_OIL })).toHaveValue('299,5')
    expect(screen.getByRole('textbox', { name: A_RAGS })).toHaveValue('100,5')
  })

  test('controlado: escribir avisa con la llave de la celda', () => {
    const onChange = vi.fn()
    render(<Controlled onChange={onChange} />)
    type(B_SLUDGE, '99,5')
    expect(onChange).toHaveBeenCalledWith('20:70:32', '99,5')
  })

  test('FR-005: base, suma y diferencia por grupo en vivo; resalta el descuadrado', () => {
    render(<Controlled />)
    const incineration = groupHeader('Incineración · Veolia')
    expect(within(incineration).getByText('Base: 500 kg')).toBeInTheDocument()
    expect(within(incineration).getByText('Suma: 500 kg')).toBeInTheDocument()
    expect(within(incineration).getByText('Diferencia: 0 kg')).toBeInTheDocument()
    expect(incineration).toHaveAttribute('data-unbalanced', 'false')

    type(A_OIL, '300,5')
    expect(within(incineration).getByText('Suma: 500,5 kg')).toBeInTheDocument()
    expect(within(incineration).getByText('Diferencia: +0,5 kg')).toBeInTheDocument()
    expect(incineration).toHaveAttribute('data-unbalanced', 'true')
    expect(within(incineration).getByText('No cuadra')).toBeInTheDocument()
    // El otro grupo sigue cuadrado.
    expect(groupHeader('Celda de seguridad · Ecoserv')).toHaveAttribute('data-unbalanced', 'false')

    type(B_SLUDGE, '99')
    expect(within(groupHeader('Celda de seguridad · Ecoserv')).getByText('Diferencia: −1 kg')).toBeInTheDocument()
    expect(screen.getByRole('status')).toHaveTextContent('2 grupos no cuadran')
  })

  test('aritmética exacta en gramos: 0,1 + 0,2 cuadra con 0,3', () => {
    const detail = distribution({
      groups: [{ ...distribution().groups[0], base_kg: '0.300' }],
      columns: distribution().columns.slice(0, 2),
      rows: distribution().rows.slice(0, 1),
      cells: {
        '10:55:31': { quantity_kg: '0.100', suggested_kg: '0.100', loaded_kg: null, line_count: 1 },
        '10:56:31': { quantity_kg: '0.200', suggested_kg: '0.200', loaded_kg: null, line_count: 1 },
      },
    })
    render(<Controlled detail={detail} />)
    expect(groupHeader('Incineración · Veolia')).toHaveAttribute('data-unbalanced', 'false')
    expect(within(groupHeader('Incineración · Veolia')).getByText('Diferencia: 0 kg')).toBeInTheDocument()
  })

  test('FR-007: sin negativos, hasta 3 decimales y número válido (error por celda)', () => {
    render(<Controlled />)
    type(A_OIL, '-5')
    expect(screen.getByRole('textbox', { name: A_OIL })).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText('No puede ser negativo.')).toBeInTheDocument()

    type(A_RAGS, '1,2345')
    expect(screen.getByText('Máximo 3 decimales.')).toBeInTheDocument()

    type(B_OIL, 'abc')
    expect(screen.getByText('Escriba un número válido, por ejemplo 1250,5.')).toBeInTheDocument()

    type(A_OIL, '1.250,125')
    expect(screen.getByRole('textbox', { name: A_OIL })).not.toHaveAttribute('aria-invalid', 'true')
    expect(screen.queryByText('No puede ser negativo.')).not.toBeInTheDocument()
  })

  test('error de celda del servidor y grupos que el servidor devolvió descuadrados', () => {
    render(<Controlled cellErrors={{ '10:55:32': 'La celda cambió.' }} serverUnbalancedGroupIds={[20]} />)
    expect(screen.getByRole('textbox', { name: B_OIL })).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByRole('textbox', { name: B_OIL })).toHaveAccessibleDescription('La celda cambió.')
    const sludge = groupHeader('Celda de seguridad · Ecoserv')
    expect(sludge).toHaveAttribute('data-unbalanced', 'true')
    expect(within(sludge).getByText('No cuadra')).toBeInTheDocument()
  })

  test('solo lectura: muestra los kg sin campos editables', () => {
    const detail = distribution()
    render(<DistributionMatrix distribution={detail} values={initialMatrixValues(detail)} onChange={vi.fn()} readOnly />)
    expect(screen.queryAllByRole('textbox')).toHaveLength(0)
    const rowA = screen.getByRole('row', { name: /Generador A/ })
    expect(within(rowA).getByText('300 kg')).toBeInTheDocument()
    expect(within(groupHeader('Incineración · Veolia')).getByText('Suma: 500 kg')).toBeInTheDocument()
  })
})

describe('distributionMatrixMath', () => {
  test('parseCellGrams', () => {
    expect(parseCellGrams('')).toEqual({ kind: 'empty' })
    expect(parseCellGrams('120,5')).toEqual({ kind: 'ok', grams: 120500 })
    expect(parseCellGrams('0,001')).toEqual({ kind: 'ok', grams: 1 })
    expect(parseCellGrams('-1')).toEqual({ kind: 'negative' })
    expect(parseCellGrams('1,0005')).toEqual({ kind: 'too_many_decimals' })
    expect(parseCellGrams('x')).toEqual({ kind: 'invalid' })
  })

  test('resumen por grupo y payload con punto y 3 decimales', () => {
    const detail = distribution()
    const values = { ...initialMatrixValues(detail), '10:55:31': '300,25', '20:70:32': '' }
    const summary = distributionMatrixSummary(detail, values)
    expect(summary.groups).toEqual([
      { id: 10, baseGrams: 500000, sumGrams: 500250, differenceGrams: 250, emptyCount: 0, errorCount: 0, balanced: false },
      { id: 20, baseGrams: 100000, sumGrams: 0, differenceGrams: -100000, emptyCount: 1, errorCount: 0, balanced: false },
    ])
    expect(summary.allBalanced).toBe(false)
    expect(summary.hasErrors).toBe(false)
    expect(summary.hasEmpty).toBe(true)
    expect(matrixCellPayload(detail, values)).toEqual({
      '10:55:31': '300.250',
      '10:56:31': '100.000',
      '10:55:32': '100.000',
      '20:70:32': null,
    })
  })
})
