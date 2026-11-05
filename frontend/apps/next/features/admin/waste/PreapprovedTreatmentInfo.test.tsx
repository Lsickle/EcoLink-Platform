import { render, screen } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { PreapprovedTreatmentInfo, PreapprovedTreatmentLegend } from './PreapprovedTreatmentInfo'

// Ayuda del encabezado "Tratamiento" del listado de preaprobados (pedido del
// usuario, 2026-11-03), mismo patrón que `RoleRiskLevelInfo`.
describe('PreapprovedTreatmentInfo', () => {
  test('el disparador es un botón con nombre accesible', () => {
    render(<PreapprovedTreatmentInfo />)

    expect(screen.getByRole('button', { name: 'Ver las condiciones de un tratamiento preaprobado' })).toBeInTheDocument()
  })
})

describe('PreapprovedTreatmentLegend', () => {
  // Reglas reales: PreapprovedWasteController::store() (sede propia, RN-191;
  // aprobación técnica al crear), WasteTreatmentApprovalController::
  // preapprovedMatches() (coincidencia por corriente Y/A o código UN) y
  // usePreapprovedMatch()/submit() (spec 004, FR-017b/FR-017c: el residuo
  // hereda la aprobación técnica, queda Clasificado y falta la aprobación
  // final; el Gestor NO tiene que confirmar nada).
  test('explica cómo se aprueba, cuándo se sugiere y qué pasa al usarlo', () => {
    const { container } = render(<PreapprovedTreatmentLegend />)

    expect(container).toHaveTextContent(/sede de la misma organización Gestor/)
    expect(container).toHaveTextContent(/aprobado técnicamente desde que se crea/)
    expect(container).toHaveTextContent(/al menos una corriente Y\/A o un código UN/)
    expect(container).toHaveTextContent(
      'El residuo del Generador hereda la aprobación técnica de este tratamiento (al declararlo, o en el momento si ya estaba declarado) y queda Clasificado. Falta la aprobación final.'
    )
    expect(container).not.toHaveTextContent(/Gestor debe confirmar/)
    expect(container).toHaveTextContent(/fuera de la plataforma/)
  })
})
