import { act, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import { LoginForm } from './LoginForm'

const loginMock = vi.fn()
const refreshMock = vi.fn()
const pushMock = vi.fn()

vi.mock('app/features/auth/api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/auth/api')>()
  return {
    ...actual,
    login: (...args: unknown[]) => loginMock(...args),
  }
})

vi.mock('app/provider/auth', () => ({
  useAuth: () => ({ refresh: refreshMock }),
}))

vi.mock('next/navigation', () => ({
  useRouter: () => ({ push: pushMock }),
  useSearchParams: () => new URLSearchParams(),
}))

function fillAndSubmit() {
  fireEvent.change(screen.getByLabelText('Correo electrónico'), { target: { value: 'ana@example.com' } })
  fireEvent.change(screen.getByLabelText('Contraseña'), { target: { value: 'Passw0rd123' } })
  fireEvent.click(screen.getByRole('button', { name: /iniciar sesión/i }))
}

// RN-181: rate limiting de /api/login (RateLimiter::for('login', ...) en
// backend/app/Providers/AppServiceProvider.php) -- el 429 se traduce a un
// RateLimitError que la UI muestra como cuenta regresiva en español.
describe('LoginForm - rate limiting (429)', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    loginMock.mockReset()
    refreshMock.mockReset()
    pushMock.mockReset()
    vi.useRealTimers()
  })

  test('shows a live countdown in Spanish and disables submit until it reaches 0', async () => {
    const { RateLimitError } = await import('app/features/auth/api')
    loginMock.mockRejectedValueOnce(new RateLimitError(3))

    render(<LoginForm />)

    await act(async () => {
      fillAndSubmit()
    })

    expect(screen.getByText('Demasiados intentos. Intenta de nuevo en 3 segundos.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /iniciar sesión/i })).toBeDisabled()

    await act(async () => {
      vi.advanceTimersByTime(1000)
    })
    expect(screen.getByText('Demasiados intentos. Intenta de nuevo en 2 segundos.')).toBeInTheDocument()

    await act(async () => {
      vi.advanceTimersByTime(2000)
    })

    expect(screen.getByRole('button', { name: /iniciar sesión/i })).not.toBeDisabled()
    expect(screen.queryByText(/Demasiados intentos/)).not.toBeInTheDocument()
  })
})

// Convención de etiquetas (decisión del usuario, 2026-11-03): en el login
// todos sus campos llevan el `*` de obligatorio (loginSchema exige ambos).
describe('LoginForm - campos obligatorios', () => {
  test('marca correo y contraseña con *', () => {
    render(<LoginForm />)

    for (const name of ['Correo electrónico', 'Contraseña']) {
      expect(screen.getByText(name, { selector: 'label' })).toHaveAttribute('data-required')
      expect(screen.getByLabelText(name)).toHaveAttribute('aria-required', 'true')
    }
  })
})

// Spec 014 (T061b, M9): quien solo tiene el acceso de Conductor/Auxiliar entra
// directo a "Mis recorridos" en vez del panel provisional de Inicio.
describe('LoginForm - destino después de iniciar sesión', () => {
  afterEach(() => {
    loginMock.mockReset()
    refreshMock.mockReset()
    pushMock.mockReset()
  })

  async function submitWith(user: unknown) {
    loginMock.mockResolvedValueOnce({ user: { id: 1 } })
    refreshMock.mockResolvedValueOnce(user)
    render(<LoginForm />)
    await act(async () => {
      fillAndSubmit()
    })
  }

  test('Conductor/Auxiliar (solo read_assigned y sus permisos): va a "Mis recorridos"', async () => {
    await submitWith({
      id: 1,
      is_platform_staff: false,
      permissions: ['transport_routes.execute', 'transport_routes.read_assigned', 'manifest_loads.sign', 'manifest_loads.read'],
    })
    expect(pushMock).toHaveBeenCalledWith('/admin/my-routes')
  })

  test('Conductor/Auxiliar que además es Logística: va a Inicio', async () => {
    await submitWith({
      id: 1,
      is_platform_staff: false,
      permissions: ['transport_routes.read_assigned', 'transport_routes.execute', 'transport_schedules.read'],
    })
    expect(pushMock).toHaveBeenCalledWith('/')
  })

  test('sin usuario devuelto por refresh: va a Inicio', async () => {
    await submitWith(undefined)
    expect(pushMock).toHaveBeenCalledWith('/')
  })
})
