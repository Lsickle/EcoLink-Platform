import { fireEvent, render, screen, within } from '@testing-library/react'
import { useState } from 'react'
import { describe, expect, test, vi } from 'vitest'
import type { CertificateItem } from 'app/features/admin/certificateTypes'
import { CertificateItemsForm } from './CertificateItemsForm'
import { initialItemValues, localItemErrors, incompleteItemIds, type ItemDraftValues } from './certificateFormat'
import { certificateDetail, certificateItem } from './certificateTestFixtures'

const TODAY = '2026-11-25'

function Harness({ items, onChangeSpy = vi.fn(), ...rest }: { items: CertificateItem[]; onChangeSpy?: (id: number, patch: object) => void } & Partial<React.ComponentProps<typeof CertificateItemsForm>>) {
  const [values, setValues] = useState<ItemDraftValues>(initialItemValues(items))
  return (
    <CertificateItemsForm
      items={items}
      values={values}
      today={TODAY}
      onChange={(id, patch) => {
        onChangeSpy(id, patch)
        setValues((previous) => ({ ...previous, [id]: { ...previous[id]!, ...patch } }))
      }}
      {...rest}
    />
  )
}

// Spec 021 (T020, US1 escenarios 3 y 4, FR-005, FR-006).
describe('validación local de fechas de tratamiento (FR-006)', () => {
  const item = certificateItem({ first_received_on: '2026-11-20' })

  test('desde antes de la primera recepción, futura, y hasta antes de desde', () => {
    expect(localItemErrors([item], { 1: { disposal_method: 'x', treated_from: '2026-11-19', treated_until: '' } }, TODAY)[1]).toEqual({
      treated_from: 'No puede ser anterior a la primera recepción en planta (20/11/2026).',
    })
    expect(
      localItemErrors([item], { 1: { disposal_method: 'x', treated_from: '2026-11-26', treated_until: '2026-11-27' } }, TODAY)[1]
    ).toEqual({ treated_from: 'No puede ser una fecha futura.', treated_until: 'No puede ser una fecha futura.' })
    expect(
      localItemErrors([item], { 1: { disposal_method: 'x', treated_from: '2026-11-22', treated_until: '2026-11-21' } }, TODAY)[1]
    ).toEqual({ treated_until: 'No puede ser anterior a la fecha «desde».' })
  })

  test('fechas válidas o vacías no dan error; las vacías cuentan como incompletas', () => {
    const values = { 1: { disposal_method: 'x', treated_from: '2026-11-20', treated_until: TODAY } }
    expect(localItemErrors([item], values, TODAY)).toEqual({})
    expect(incompleteItemIds([item], values)).toEqual([])
    expect(incompleteItemIds([item], { 1: { disposal_method: 'x', treated_from: '2026-11-20', treated_until: '' } })).toEqual([1])
  })

  test('sin método de disposición también cuenta como incompleto (el backend responde INCOMPLETE_DATES)', () => {
    expect(incompleteItemIds([item], { 1: { disposal_method: '  ', treated_from: '2026-11-20', treated_until: TODAY } })).toEqual([1])
  })
})

describe('CertificateItemsForm (T020)', () => {
  test('tabla por residuo: nombre, corriente y peligrosidad, cantidad, tratamiento, método y fechas', () => {
    render(<Harness items={certificateDetail().items} />)
    const table = screen.getByRole('table', { name: 'Residuos del certificado' })
    const headers = within(table).getAllByRole('columnheader').map((cell) => cell.textContent)
    expect(headers).toEqual(['Residuo', 'Corriente y peligrosidad', 'Cantidad', 'Tratamiento', 'Método de disposición final', 'Fecha de tratamiento'])
    const row = within(table).getByRole('row', { name: /Aceite usado/ })
    expect(within(row).getByText('Y8')).toBeInTheDocument()
    expect(within(row).getByText('Tóxico')).toBeInTheDocument()
    expect(within(row).getByText('120,5 kg')).toBeInTheDocument()
    expect(within(row).getByText('Incineración')).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: 'Método de disposición final — Aceite usado' })).toHaveValue('Incineración controlada')
    const from = screen.getByLabelText('Tratado desde — Aceite usado')
    expect(from).toHaveAttribute('type', 'date')
    expect(from).toHaveAttribute('min', '2026-11-20')
    expect(from).toHaveAttribute('max', TODAY)
  })

  test('editar método y fechas avisa al padre; el error local aparece junto al campo', () => {
    const spy = vi.fn()
    render(<Harness items={certificateDetail().items} onChangeSpy={spy} />)
    fireEvent.change(screen.getByRole('textbox', { name: 'Método de disposición final — Aceite usado' }), { target: { value: 'Coprocesamiento' } })
    expect(spy).toHaveBeenCalledWith(1, { disposal_method: 'Coprocesamiento' })
    fireEvent.change(screen.getByLabelText('Tratado desde — Aceite usado'), { target: { value: '2026-11-19' } })
    expect(spy).toHaveBeenCalledWith(1, { treated_from: '2026-11-19' })
    expect(screen.getByLabelText('Tratado desde — Aceite usado')).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText('No puede ser anterior a la primera recepción en planta (20/11/2026).')).toBeInTheDocument()
  })

  test('errores del servidor por ítem y resaltado de ítems sin fechas completas', () => {
    render(
      <Harness
        items={certificateDetail().items}
        serverErrors={{ 2: { treated_until: 'La fecha final no puede ser futura.' } }}
        highlightedIds={[1]}
      />
    )
    expect(screen.getByText('La fecha final no puede ser futura.')).toBeInTheDocument()
    expect(screen.getByLabelText('Tratado hasta — Trapos contaminados')).toHaveAttribute('aria-invalid', 'true')
    const row = screen.getByRole('row', { name: /Aceite usado/ })
    expect(row).toHaveAttribute('data-highlighted', 'true')
    expect(within(row).getByText('Falta la fecha de tratamiento.')).toBeInTheDocument()
  })

  test('solo lectura: sin campos, con el método y el rango como texto', () => {
    const items = [certificateItem({ treated_from: '2026-11-21', treated_until: '2026-11-22' })]
    render(<Harness items={items} readOnly />)
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
    expect(screen.getByText('Incineración controlada')).toBeInTheDocument()
    expect(screen.getByText('21/11/2026 – 22/11/2026')).toBeInTheDocument()
  })
})
