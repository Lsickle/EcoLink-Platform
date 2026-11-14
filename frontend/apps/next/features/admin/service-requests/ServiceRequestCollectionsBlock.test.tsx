import { render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import type { ServiceRequestCollection } from 'app/features/admin/api'
import { ServiceRequestCollectionsBlock } from './ServiceRequestCollectionsBlock'

vi.mock('../manifest-loads/ManifestSigningDialog', () => ({ ManifestSigningDialog: () => null }))

function collection(overrides: Partial<ServiceRequestCollection> = {}): ServiceRequestCollection {
  return {
    transport_schedule_id: 3301,
    date: '2026-11-13',
    pickup_window_start: null,
    pickup_window_end: null,
    status: 'COLLECTED',
    vehicle: { plate_number: 'SPC101' },
    driver: { full_name: 'Conductor Uno' },
    items: [
      { waste_service_request_item_id: 1, scheduled_quantity: 5, actual_quantity: 6.5 },
      { waste_service_request_item_id: 2, scheduled_quantity: 0, actual_quantity: null },
    ],
    not_collected_reason: null,
    reception: null,
    ...overrides,
  }
}

// T061b (M3, spec 014 FR-035): el residuo adicional retirado no se lista en
// "Recolecciones" como si se hubiera llevado; se marca "Retirado" como en "Ítems".
describe('ServiceRequestCollectionsBlock', () => {
  test('marca "Retirado" el residuo adicional retirado de la recolección', () => {
    render(
      <ServiceRequestCollectionsBlock
        collections={[collection()]}
        wasteNames={{ 1: 'Aceites usados', 2: 'Baterías' }}
        withdrawnItemIds={[2]}
      />
    )
    const items = within(screen.getByRole('region', { name: 'Recolecciones' })).getAllByRole('listitem').filter((li) => li.closest('ul.list-disc'))
    const withdrawn = items.find((li) => li.textContent?.includes('Baterías'))!
    expect(within(withdrawn).getByText('Retirado')).toBeInTheDocument()
    expect(withdrawn.querySelector('del')).toHaveTextContent('Baterías')
    const kept = items.find((li) => li.textContent?.includes('Aceites usados'))!
    expect(within(kept).queryByText('Retirado')).not.toBeInTheDocument()
  })
})
