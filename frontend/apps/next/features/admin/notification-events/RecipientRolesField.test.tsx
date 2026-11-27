import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { RecipientRolesField } from './RecipientRolesField'
import { ROLES } from './notificationEventTestFixtures'

const AVAILABLE = [ROLES.admin, ROLES.logistics, ROLES.operations]

// Spec 023 (T015, US3, FR-010–FR-012, Clarifications 5, 13 y 16).
describe('RecipientRolesField', () => {
  test('spec 023 FR-010 por permiso: muestra todas las opciones de available_roles como casillas', () => {
    render(
      <RecipientRolesField mode="ORGANIZATION_PERMISSION" permissionCode="weight_distributions.read" availableRoles={AVAILABLE} value={[2]} onChange={vi.fn()} />
    )

    const group = screen.getByRole('group', { name: 'Roles que lo ven en la bandeja' })
    expect(group).toBeInTheDocument()
    expect(screen.getAllByRole('checkbox')).toHaveLength(3)
    expect(screen.getByRole('checkbox', { name: 'Administrador' })).not.toBeChecked()
    expect(screen.getByRole('checkbox', { name: 'Logística' })).toBeChecked()
    expect(screen.getByRole('checkbox', { name: 'Operaciones' })).not.toBeChecked()
  })

  test('spec 023 FR-010/FR-011 explica el permiso, el respaldo sin coincidencias y que el correo no cambia', () => {
    render(
      <RecipientRolesField mode="ORGANIZATION_PERMISSION" permissionCode="weight_distributions.read" availableRoles={AVAILABLE} value={[]} onChange={vi.fn()} />
    )

    const help = screen.getByText(/solo quienes además tienen el permiso/i)
    expect(help).toHaveTextContent('weight_distributions.read')
    expect(help).toHaveTextContent(/si nadie de la organización cumple, lo ven todos los usuarios con el permiso/i)
    expect(help).toHaveTextContent(/el correo no cambia/i)
    expect(screen.getByText(/sin roles elegidos, lo ven todos los usuarios con el permiso/i)).toBeInTheDocument()
  })

  test('marcar y desmarcar un rol llama onChange con la lista nueva', () => {
    const onChange = vi.fn()
    const { rerender } = render(
      <RecipientRolesField mode="ORGANIZATION_PERMISSION" permissionCode="x.read" availableRoles={AVAILABLE} value={[2]} onChange={onChange} />
    )

    fireEvent.click(screen.getByRole('checkbox', { name: 'Operaciones' }))
    expect(onChange).toHaveBeenLastCalledWith([2, 3])

    rerender(<RecipientRolesField mode="ORGANIZATION_PERMISSION" permissionCode="x.read" availableRoles={AVAILABLE} value={[2, 3]} onChange={onChange} />)
    fireEvent.click(screen.getByRole('checkbox', { name: 'Logística' }))
    expect(onChange).toHaveBeenLastCalledWith([3])
  })

  test('deshabilitado: las casillas no se pueden cambiar', () => {
    render(
      <RecipientRolesField mode="ORGANIZATION_PERMISSION" permissionCode="x.read" availableRoles={AVAILABLE} value={[]} onChange={vi.fn()} disabled />
    )

    for (const checkbox of screen.getAllByRole('checkbox')) expect(checkbox).toHaveAttribute('aria-disabled', 'true')
  })

  test('sin available_roles avisa que no hay roles para elegir', () => {
    render(<RecipientRolesField mode="ORGANIZATION_PERMISSION" permissionCode="x.read" availableRoles={[]} value={[]} onChange={vi.fn()} />)

    expect(screen.queryAllByRole('checkbox')).toHaveLength(0)
    expect(screen.getByText(/no hay roles disponibles/i)).toBeInTheDocument()
  })

  test('spec 023 FR-012 destinatarios fijos: texto explicativo y sin casillas', () => {
    render(<RecipientRolesField mode="FIXED" permissionCode={null} availableRoles={AVAILABLE} value={[]} onChange={vi.fn()} />)

    expect(screen.queryAllByRole('checkbox')).toHaveLength(0)
    expect(screen.getByText(/destinatarios fijos/i)).toBeInTheDocument()
    expect(screen.getByText(/no se pueden elegir roles/i)).toBeInTheDocument()
  })

  test('spec 023 (revisión I2) con varios permisos, los nombra todos', () => {
    render(
      <RecipientRolesField
        mode="ORGANIZATION_PERMISSION"
        permissionCode="generator_gestor_relationships.read"
        permissionCodes={['generator_gestor_relationships.read', 'generator_subgestor_relationships.read']}
        availableRoles={AVAILABLE}
        value={[]}
        onChange={vi.fn()}
      />
    )

    expect(screen.getByText(/solo quienes además tienen el permiso/i)).toHaveTextContent(
      'solo quienes además tienen el permiso generator_gestor_relationships.read o generator_subgestor_relationships.read, según el caso'
    )
  })

  // Revisión de código 023: un rol elegido que ya no está disponible (inactivo o
  // fuera de available_roles) se muestra marcado con "Inactivo"; se puede quitar
  // pero no volver a elegir.
  describe('rol elegido que ya no está disponible', () => {
    const RETIRED = { id: 9, code: 'AUDITOR', name: 'Auditor', is_available: false }
    const FLAGGED = { ...ROLES.operations, is_available: false }

    test('se muestra marcado con la etiqueta "Inactivo"', () => {
      render(
        <RecipientRolesField
          mode="ORGANIZATION_PERMISSION"
          permissionCode="x.read"
          availableRoles={AVAILABLE}
          selectedRoles={[ROLES.logistics, RETIRED, FLAGGED]}
          value={[2, 9, 3]}
          onChange={vi.fn()}
        />
      )

      const retired = screen.getByRole('checkbox', { name: /Auditor/ })
      expect(retired).toBeChecked()
      expect(screen.getByText('Auditor').closest('div')).toHaveTextContent('Inactivo')
      expect(screen.getByRole('checkbox', { name: /Operaciones/ })).toBeChecked()
      expect(screen.getByText('Operaciones').closest('div')).toHaveTextContent('Inactivo')
      expect(screen.getByText('Logística').closest('div')).not.toHaveTextContent('Inactivo')
    })

    test('se puede desmarcar y, ya desmarcado, no se puede volver a marcar', () => {
      const onChange = vi.fn()
      const { rerender } = render(
        <RecipientRolesField
          mode="ORGANIZATION_PERMISSION"
          permissionCode="x.read"
          availableRoles={AVAILABLE}
          selectedRoles={[ROLES.logistics, RETIRED]}
          value={[2, 9]}
          onChange={onChange}
        />
      )

      fireEvent.click(screen.getByRole('checkbox', { name: /Auditor/ }))
      expect(onChange).toHaveBeenLastCalledWith([2])

      rerender(
        <RecipientRolesField
          mode="ORGANIZATION_PERMISSION"
          permissionCode="x.read"
          availableRoles={AVAILABLE}
          selectedRoles={[ROLES.logistics, RETIRED]}
          value={[2]}
          onChange={onChange}
        />
      )
      const retired = screen.getByRole('checkbox', { name: /Auditor/ })
      expect(retired).not.toBeChecked()
      expect(retired).toHaveAttribute('aria-disabled', 'true')
      onChange.mockClear()
      fireEvent.click(retired)
      expect(onChange).not.toHaveBeenCalled()
    })

    test('un rol disponible marcado como is_available=false no se ofrece como opción normal', () => {
      render(
        <RecipientRolesField
          mode="ORGANIZATION_PERMISSION"
          permissionCode="x.read"
          availableRoles={AVAILABLE}
          selectedRoles={[FLAGGED]}
          value={[]}
          onChange={vi.fn()}
        />
      )
      expect(screen.getAllByRole('checkbox', { name: /Operaciones/ })).toHaveLength(1)
      expect(screen.getByRole('checkbox', { name: /Operaciones/ })).toHaveAttribute('aria-disabled', 'true')
    })
  })
})
