import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import { ApiValidationError, ConflictError } from 'app/lib/api-client'
import { VersionHistory, versionChanges } from './VersionHistory'
import { ROLES, eventDetail, version } from './notificationEventTestFixtures'

const listVersionsMock = vi.fn()
const restoreMock = vi.fn()
vi.mock('app/features/admin/notificationEventsApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('app/features/admin/notificationEventsApi')>()
  return {
    ...actual,
    listNotificationEventVersions: (...args: unknown[]) => listVersionsMock(...args),
    restoreNotificationEventVersion: (...args: unknown[]) => restoreMock(...args),
  }
})

const V1 = version()
const V2 = version({
  version: 2,
  reason: 'EDIT',
  title: 'Solicitud enviada',
  changed_fields: ['title'],
  created_by: { name: 'Ana Admin' },
  created_at: '2026-11-26T09:00:00-05:00',
})
const V3 = version({
  version: 3,
  reason: 'EDIT',
  title: 'Solicitud enviada',
  is_active: false,
  roles: [ROLES.logistics],
  changed_fields: ['is_active', 'role_ids'],
  created_by: { name: 'Luis Staff' },
  created_at: '2026-11-26T10:00:00-05:00',
})
// Restaurar copia solo el texto (decisión del usuario): activación y roles siguen los de la v3.
const V4 = version({
  version: 4,
  reason: 'RESTORE',
  restored_from_version: 1,
  is_active: false,
  roles: [ROLES.logistics],
  changed_fields: ['title'],
  created_by: { name: 'Ana Admin' },
  created_at: '2026-11-26T11:00:00-05:00',
})

async function renderHistory(props: Partial<Parameters<typeof VersionHistory>[0]> = {}) {
  const onRestored = vi.fn()
  const onConflict = vi.fn()
  render(<VersionHistory code="service_request.submitted" currentVersion={4} canRestore onRestored={onRestored} onConflict={onConflict} {...props} />)
  await waitFor(() => expect(listVersionsMock).toHaveBeenCalled())
  await act(async () => {})
  return { onRestored, onConflict }
}

function rowOf(versionNumber: number): HTMLElement {
  const cell = screen.getByRole('cell', { name: `v${versionNumber}` })
  const row = cell.closest('tr')
  if (!row) throw new Error(`Sin fila para v${versionNumber}`)
  return row
}

async function click(element: HTMLElement) {
  await act(async () => {
    fireEvent.click(element)
  })
}

// Spec 023 (T018, US4, FR-013, FR-015, contracts §6–§7).
describe('VersionHistory', () => {
  beforeEach(() => {
    listVersionsMock.mockReset().mockResolvedValue([V4, V3, V2, V1])
    restoreMock.mockReset().mockResolvedValue(eventDetail({ template: { title: 'x', body: 'y', version: 5 } }))
  })

  test('spec 023 FR-013 lista las versiones más reciente primero con usuario, fecha y motivo', async () => {
    await renderHistory()

    expect(listVersionsMock).toHaveBeenCalledWith('service_request.submitted')
    const rows = screen.getAllByRole('row').slice(1)
    expect(rows).toHaveLength(4)
    expect(within(rows[0]!).getByText('v4')).toBeInTheDocument()
    expect(within(rows[0]!).getByText('Restauración')).toBeInTheDocument()
    expect(within(rows[0]!).getByText('Vigente')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Luis Staff')).toBeInTheDocument()
    expect(within(rows[1]!).getByText('Edición')).toBeInTheDocument()
    expect(within(rows[1]!).getByRole('time')).toHaveAttribute('dateTime', '2026-11-26T10:00:00-05:00')
    expect(within(rows[3]!).getByText('Migración')).toBeInTheDocument()
    expect(within(rows[3]!).getByText('Sistema')).toBeInTheDocument()
  })

  test('spec 023 FR-013 resume qué cambió respecto de la versión anterior', async () => {
    await renderHistory()

    expect(rowOf(2)).toHaveTextContent('Título')
    expect(rowOf(3)).toHaveTextContent('Activación: Activo → Inactivo')
    expect(rowOf(3)).toHaveTextContent('Roles: Logística')
    expect(rowOf(4)).toHaveTextContent('Restaurada desde la versión 1')
    expect(rowOf(4)).toHaveTextContent('Título')
    expect(rowOf(4)).not.toHaveTextContent('Activación')
    expect(rowOf(1)).toHaveTextContent('Texto inicial')
  })

  test('versionChanges usa changed_fields del servidor, con los valores de la anterior', () => {
    const previous = version({ roles: [ROLES.logistics] })
    const next = version({ version: 2, reason: 'EDIT', body: 'Otro', criticality: 'CRITICAL', roles: [], changed_fields: ['body', 'criticality', 'role_ids'] })
    expect(versionChanges(next, previous)).toEqual(['Cuerpo', 'Criticidad: Normal → Crítico', 'Roles: todos los del permiso'])
    expect(versionChanges(version({ version: 2, reason: 'EDIT', title: 'Distinto' }), version())).toEqual(['Sin cambios'])
    // Sin la anterior cargada, igual se nombra el campo.
    expect(versionChanges(version({ version: 7, reason: 'EDIT', is_active: false, changed_fields: ['is_active'] }), undefined)).toEqual(['Activación: Inactivo'])
    expect(versionChanges(version(), undefined)).toEqual(['Texto inicial del sistema'])
  })

  test('la versión vigente no tiene "Restaurar"; sin canRestore no hay ninguno', async () => {
    await renderHistory()
    expect(within(rowOf(4)).queryByRole('button', { name: /Restaurar/ })).toBeNull()
    expect(within(rowOf(1)).getByRole('button', { name: 'Restaurar la versión 1' })).toBeInTheDocument()
  })

  test('sin permiso de gestionar no se ofrece restaurar', async () => {
    await renderHistory({ canRestore: false })
    expect(screen.queryAllByRole('button', { name: /Restaurar/ })).toHaveLength(0)
  })

  test('spec 023 FR-013 "Restaurar" pide confirmación y manda expected_version', async () => {
    const { onRestored } = await renderHistory()

    await click(within(rowOf(2)).getByRole('button', { name: 'Restaurar la versión 2' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(dialog).toHaveTextContent(
      'Se restaurará el título y el cuerpo de la versión 2; la activación, la criticidad y los roles actuales no cambian'
    )
    expect(restoreMock).not.toHaveBeenCalled()

    await click(within(dialog).getByRole('button', { name: 'Restaurar' }))

    expect(restoreMock).toHaveBeenCalledWith('service_request.submitted', 2, { expected_version: 4 })
    expect(onRestored).toHaveBeenCalledWith(expect.objectContaining({ template: expect.objectContaining({ version: 5 }) }))
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull())
  })

  test('con cambios sin guardar, la confirmación lo advierte', async () => {
    await renderHistory({ hasUnsavedChanges: true })

    await click(within(rowOf(1)).getByRole('button', { name: 'Restaurar la versión 1' }))
    expect(await screen.findByRole('alertdialog')).toHaveTextContent(/cambios sin guardar/i)
  })

  test('cancelar no restaura', async () => {
    await renderHistory()

    await click(within(rowOf(1)).getByRole('button', { name: 'Restaurar la versión 1' }))
    await click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Cancelar' }))

    expect(restoreMock).not.toHaveBeenCalled()
  })

  test('spec 023 FR-015 409 avisa y pide recargar', async () => {
    restoreMock.mockRejectedValue(new ConflictError('El aviso cambió.', { code: 'TEMPLATE_CHANGED' }))
    const { onConflict, onRestored } = await renderHistory()

    await click(within(rowOf(1)).getByRole('button', { name: 'Restaurar la versión 1' }))
    await click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Restaurar' }))

    expect(await screen.findByRole('alert')).toHaveTextContent(/otro administrador cambió este aviso/i)
    expect(onConflict).toHaveBeenCalled()
    expect(onRestored).not.toHaveBeenCalled()
  })

  test('422 (la versión ya no es válida) muestra el mensaje del servidor', async () => {
    restoreMock.mockRejectedValue(
      new ApiValidationError('Inválida.', { version: ['La versión usa una variable que el aviso ya no ofrece: {placa}.'] }, { code: 'UNKNOWN_VARIABLE', variables: ['placa'] })
    )
    await renderHistory()

    await click(within(rowOf(1)).getByRole('button', { name: 'Restaurar la versión 1' }))
    await click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Restaurar' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('La versión usa una variable que el aviso ya no ofrece: {placa}.')
  })

  test('vuelve a pedir las versiones cuando cambia la versión vigente', async () => {
    const { rerender } = render(
      <VersionHistory code="service_request.submitted" currentVersion={4} canRestore onRestored={vi.fn()} onConflict={vi.fn()} />
    )
    await waitFor(() => expect(listVersionsMock).toHaveBeenCalledTimes(1))

    rerender(<VersionHistory code="service_request.submitted" currentVersion={5} canRestore onRestored={vi.fn()} onConflict={vi.fn()} />)
    await waitFor(() => expect(listVersionsMock).toHaveBeenCalledTimes(2))
  })

  test('un error al cargar se muestra', async () => {
    listVersionsMock.mockRejectedValue(new Error('Error inesperado (500).'))
    render(<VersionHistory code="x" currentVersion={1} canRestore onRestored={vi.fn()} onConflict={vi.fn()} />)

    expect(await screen.findByRole('alert')).toHaveTextContent('Error inesperado (500).')
  })

  test('spec 023 reglas de texto: el 422 por campo de restaurar se muestra dentro del diálogo', async () => {
    restoreMock.mockRejectedValue(new ApiValidationError('Inválido.', { body: ['El cuerpo no puede incluir direcciones web, correos ni dominios.'] }))
    const { onRestored } = await renderHistory()

    await click(within(rowOf(1)).getByRole('button', { name: 'Restaurar la versión 1' }))
    const dialog = await screen.findByRole('alertdialog')
    await click(within(dialog).getByRole('button', { name: 'Restaurar' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('El cuerpo no puede incluir direcciones web, correos ni dominios.')
    expect(screen.getByRole('alertdialog')).toBeInTheDocument()
    expect(onRestored).not.toHaveBeenCalled()
  })
})
