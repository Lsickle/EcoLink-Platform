import { render, screen } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { ReceptionCalendarScreen } from './ReceptionCalendarScreen'

let isAuthorized = true
const useRequireAuthMock = vi.fn()

vi.mock('app/provider/auth', () => ({
  useRequireAuth: (permission: string) => {
    useRequireAuthMock(permission)
    return { isAuthorized, user: null, isLoading: false }
  },
}))

// FullCalendar no se renderiza en jsdom: el workspace se reemplaza por un
// stub. Su lógica se prueba en `useReceptionCalendarState.test.ts`,
// `PendingUnloadRequestsPanel.test.tsx` y `ReceptionEventDialog.test.tsx`.
vi.mock('./ReceptionCalendarWorkspace', () => ({
  ReceptionCalendarWorkspace: () => <div>workspace-stub</div>,
}))

describe('ReceptionCalendarScreen (spec 010, T018)', () => {
  test('exige plant_reception_schedules.read y muestra la carga mientras no está autorizado', () => {
    isAuthorized = false
    render(<ReceptionCalendarScreen />)

    expect(useRequireAuthMock).toHaveBeenCalledWith('plant_reception_schedules.read')
    expect(screen.getByRole('status')).toBeInTheDocument()
    expect(screen.queryByText('workspace-stub')).not.toBeInTheDocument()
  })

  test('carga el workspace del calendario sin SSR una vez autorizado', async () => {
    isAuthorized = true
    render(<ReceptionCalendarScreen />)

    expect(await screen.findByText('workspace-stub')).toBeInTheDocument()
  })
})
