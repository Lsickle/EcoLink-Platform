import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { ConciliationBadge } from './ConciliationBadge'

// Spec 019 (T032, US4, FR-022, contracts §7): estado de conciliación por grupo.
describe('ConciliationBadge (spec 019, T032)', () => {
  test('sin props: marca general de la recepción (spec 015)', () => {
    render(<ConciliationBadge />)
    expect(screen.getByText('Pendiente de conciliación')).toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  test('NONE con conciliations.read: "Por conciliar" enlaza al grupo', () => {
    render(
      <ConciliationBadge
        groupId={812}
        canReadConciliations
        conciliation={{ status: 'NONE', uuid: null, reference_number: null, agreed_quantity_kg: null }}
      />
    )
    expect(screen.getByRole('link', { name: 'Por conciliar' })).toHaveAttribute('href', '/admin/conciliations/groups/812')
  })

  test('OPEN: "Conciliación abierta" enlaza al detalle', () => {
    render(
      <ConciliationBadge
        groupId={812}
        conciliation={{ status: 'OPEN', uuid: 'c-1', reference_number: 'CNC-2026-000001', agreed_quantity_kg: null }}
      />
    )
    expect(screen.getByRole('link', { name: /Conciliación abierta/ })).toHaveAttribute('href', '/admin/conciliations/c-1')
  })

  test('AGREED: "Acordada: X kg" enlaza al detalle', () => {
    render(
      <ConciliationBadge
        groupId={812}
        conciliation={{ status: 'AGREED', uuid: 'c-2', reference_number: 'CNC-2026-000002', agreed_quantity_kg: '1250.500' }}
      />
    )
    expect(screen.getByRole('link', { name: /Acordada: 1\.250,5 kg/ })).toHaveAttribute('href', '/admin/conciliations/c-2')
  })

  // H7 (revisión de seguridad): sin `conciliations.read` (p. ej. conductores)
  // el backend anula uuid, reference_number y agreed_quantity_kg; el estado
  // se muestra como texto, sin enlace.
  test('NONE sin conciliations.read: "Por conciliar" sin enlace', () => {
    render(
      <ConciliationBadge
        groupId={812}
        conciliation={{ status: 'NONE', uuid: null, reference_number: null, agreed_quantity_kg: null }}
      />
    )
    expect(screen.getByText('Por conciliar')).toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  test('OPEN con uuid nulo: "Conciliación abierta" sin enlace', () => {
    render(
      <ConciliationBadge
        groupId={812}
        canReadConciliations
        conciliation={{ status: 'OPEN', uuid: null, reference_number: null, agreed_quantity_kg: null }}
      />
    )
    expect(screen.getByText('Conciliación abierta')).toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  test('AGREED con datos anulados: "Acordada" sin cantidad ni enlace', () => {
    render(
      <ConciliationBadge
        groupId={812}
        conciliation={{ status: 'AGREED', uuid: null, reference_number: null, agreed_quantity_kg: null }}
      />
    )
    expect(screen.getByText('Acordada')).toBeInTheDocument()
    expect(screen.queryByText(/kg/)).not.toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  test('null: vuelve a la marca general', () => {
    render(<ConciliationBadge groupId={812} conciliation={null} />)
    expect(screen.getByText('Pendiente de conciliación')).toBeInTheDocument()
  })
})
