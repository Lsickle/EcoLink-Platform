import { describe, expect, test, vi } from 'vitest'
import { fireEvent, render, screen } from '@testing-library/react'
import { ImportCsvDialog } from './ImportCsvDialog'

// Convención de etiquetas (decisión del usuario, 2026-11-03): obligatorio con
// `*` (data-required en la etiqueta + aria-required en el control). El
// archivo es el único campo del diálogo y sin él no se puede importar.
describe('ImportCsvDialog', () => {
  test('marca el archivo como obligatorio (*)', async () => {
    render(<ImportCsvDialog resourceLabel="códigos UN" headersHint="code,name" onImport={vi.fn()} />)

    fireEvent.click(screen.getByRole('button', { name: 'Importar CSV' }))

    const input = await screen.findByLabelText('Archivo')
    expect(screen.getByText('Archivo', { selector: 'label' })).toHaveAttribute('data-required')
    expect(input).toHaveAttribute('aria-required', 'true')
  })
})
