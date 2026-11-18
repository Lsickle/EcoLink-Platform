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
const workspaceMock = vi.fn()
vi.mock('./ReceptionCalendarWorkspace', () => ({
  ReceptionCalendarWorkspace: (props: Record<string, unknown>) => {
    workspaceMock(props)
    return <div>workspace-stub</div>
  },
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

  // Spec 017 (T025, research R5): `?date=` desde la tarjeta de Inicio.
  test('pasa la fecha inicial al workspace', async () => {
    isAuthorized = true
    render(<ReceptionCalendarScreen initialDate="2026-11-17" />)

    expect(await screen.findByText('workspace-stub')).toBeInTheDocument()
    expect(workspaceMock).toHaveBeenLastCalledWith({ initialDate: '2026-11-17' })
  })

  // Spec 017 (aclaración 16): `?branch=` desde "Citas de hoy".
  test('pasa la planta inicial al workspace', async () => {
    isAuthorized = true
    render(<ReceptionCalendarScreen initialDate="2026-11-17" initialBranchId={27} />)

    expect(await screen.findByText('workspace-stub')).toBeInTheDocument()
    expect(workspaceMock).toHaveBeenLastCalledWith({ initialDate: '2026-11-17', initialBranchId: 27 })
  })
})
