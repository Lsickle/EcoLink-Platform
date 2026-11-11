import { render, screen, within } from '@testing-library/react'
import { describe, expect, test } from 'vitest'
import { ManifestPreview } from './ManifestPreview'
import { snapshot } from './manifestTestFixtures'

describe('ManifestPreview (T069)', () => {
  test('muestra Generador, sede, transportador, placa, conductor y los residuos con clasificación, cantidad y unidad', () => {
    render(<ManifestPreview snapshot={snapshot()} />)
    const preview = screen.getByRole('region', { name: 'Vista previa del manifiesto MAN-2026-000123' })
    expect(within(preview).getByText('Clínica Norte')).toBeInTheDocument()
    expect(within(preview).getByText(/Sede Calle 80/)).toBeInTheDocument()
    expect(within(preview).getByText('Subgestor S')).toBeInTheDocument()
    expect(within(preview).getByText('TSX123')).toBeInTheDocument()
    expect(within(preview).getByText(/Pedro Gómez · CC 1012345/)).toBeInTheDocument()
    const row = within(preview).getByText('Biosanitarios').closest('tr') as HTMLElement
    expect(within(row).getByText('Y1 · Infeccioso')).toBeInTheDocument()
    expect(within(row).getByText('120 KG')).toBeInTheDocument()
    expect(within(preview).getByText('Planta Mosquera · Km 3 vía Mosquera')).toBeInTheDocument()
    // Prueba en navegador (390 px): la tabla hace scroll en su propio contenedor.
    expect(preview.className).toContain('min-w-0')
    const scroller = screen.getByRole('table').closest('[data-testid="manifest-lines-scroll"]') as HTMLElement
    expect(scroller.className).toContain('overflow-x-auto')
    expect(scroller.className).toContain('max-w-full')
  })

  test('sin planta (flujo no directo, P1): "asignada por el transportador"', () => {
    render(<ManifestPreview snapshot={snapshot({ destination_plant: null, plant_masked: true })} />)
    expect(screen.getByText('Planta de destino: asignada por el transportador')).toBeInTheDocument()
    expect(screen.queryByText(/Planta Mosquera/)).not.toBeInTheDocument()
  })
})
