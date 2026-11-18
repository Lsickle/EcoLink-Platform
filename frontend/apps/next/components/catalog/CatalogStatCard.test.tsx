import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { CatalogStatCard } from './CatalogStatCard'

// Sistema visual compartido "Catálogos Maestros" (Figma CountriesPage /
// HazardCharacteristicsPage, fileKey pX6vqXxnJ66YSIYpE7v9pV): tarjeta KPI
// con barra de acento izquierda, valor grande, etiqueta y sub-etiqueta.
describe('CatalogStatCard', () => {
  test('renders value, label and sublabel', () => {
    render(<CatalogStatCard value={42} label="Total" sublabel="Registrados en el sistema" />)

    expect(screen.getByText('42')).toBeInTheDocument()
    expect(screen.getByText('Total')).toBeInTheDocument()
    expect(screen.getByText('Registrados en el sistema')).toBeInTheDocument()
  })

  test('does not render sublabel when omitted', () => {
    render(<CatalogStatCard value={1} label="Activos" />)

    expect(screen.queryByText('Registrados en el sistema')).not.toBeInTheDocument()
  })

  test('renders the icon slot when provided', () => {
    render(<CatalogStatCard value={1} label="Activos" icon={<span data-testid="stat-icon" />} />)

    expect(screen.getByTestId('stat-icon')).toBeInTheDocument()
  })

  test('defaults to the primary (emerald) color variant', () => {
    render(<CatalogStatCard value={1} label="Total" />)

    expect(screen.getByTestId('catalog-stat-card')).toHaveClass('border-l-primary')
  })

  test.each([
    ['blue', 'border-l-blue-500'],
    ['green', 'border-l-emerald-500'],
    ['red', 'border-l-red-500'],
    ['orange', 'border-l-orange-500'],
    ['purple', 'border-l-purple-500'],
  ] as const)('applies the accent bar class for colorVariant=%s', (variant, expectedClass) => {
    render(<CatalogStatCard value={1} label="Activos" colorVariant={variant} />)

    expect(screen.getByTestId('catalog-stat-card')).toHaveClass(expectedClass)
  })

  // Más color (pedido del usuario, 2026-11-17, "la aplicación se ve muy
  // blanca"): tinte de fondo de su color e ícono sobre una ficha de color.
  test('lleva el tinte de su color y el ícono sobre una ficha de color', () => {
    render(<CatalogStatCard value={1} label="Activos" colorVariant="blue" icon={<span data-testid="stat-icon" />} />)

    expect(screen.getByTestId('catalog-stat-card')).toHaveClass('bg-blue-500/5')
    expect(screen.getByTestId('stat-icon').parentElement).toHaveClass('bg-blue-500/15', 'rounded-md')
  })

  // Fichas de un clic (pedido del usuario, 2026-11-03): con `onSelect` la
  // ficha es un botón que filtra la lista, y se ve claramente seleccionada.
  describe('seleccionable', () => {
    test('sin onSelect es solo informativa: no es un botón', () => {
      render(<CatalogStatCard value={3} label="Activos" />)

      expect(screen.queryByRole('button')).not.toBeInTheDocument()
    })

    test('con onSelect es un botón que avisa al hacer clic', () => {
      const onSelect = vi.fn()
      render(<CatalogStatCard value={3} label="Activos" onSelect={onSelect} />)

      fireEvent.click(screen.getByRole('button', { name: /Activos/ }))

      expect(onSelect).toHaveBeenCalledTimes(1)
    })

    test('seleccionada: aria-pressed, borde resaltado en su color y marca de check', () => {
      render(<CatalogStatCard value={3} label="Activos" colorVariant="green" selected onSelect={() => {}} />)

      const button = screen.getByRole('button', { name: /Activos/ })
      expect(button).toHaveAttribute('aria-pressed', 'true')
      expect(screen.getByTestId('catalog-stat-card')).toHaveClass('ring-2', 'ring-emerald-500')
      expect(screen.getByTestId('catalog-stat-card-check')).toBeInTheDocument()
    })

    test('no seleccionada: aria-pressed false y sin marca', () => {
      render(<CatalogStatCard value={3} label="Activos" selected={false} onSelect={() => {}} />)

      expect(screen.getByRole('button', { name: /Activos/ })).toHaveAttribute('aria-pressed', 'false')
      expect(screen.queryByTestId('catalog-stat-card-check')).not.toBeInTheDocument()
    })

    // Estados con color propio en su catálogo (p. ej. estados de organización).
    test('con accentColor usa ese color en la barra y en el anillo de seleccionada', () => {
      render(<CatalogStatCard value={3} label="ACTIVA" accentColor="#228b33" selected onSelect={() => {}} />)

      const card = screen.getByTestId('catalog-stat-card')
      expect(card.style.borderLeftColor).toBe('rgb(34, 139, 51)')
      expect(card.style.boxShadow).toContain('#228b33')
    })
  })

  // Spec 017 (T005, research R7): tarjetas de Inicio que llevan a la vista
  // donde se resuelve el pendiente -- un enlace real (abrir en pestaña nueva,
  // accesibilidad de enlace), con la misma presentación.
  describe('enlace (spec 017 T005)', () => {
    test('con href es un enlace a esa ruta, no un botón', () => {
      render(<CatalogStatCard value={3} label="Recorridos de hoy" href="/admin/collection-routes?date=2026-11-17" />)

      const link = screen.getByRole('link', { name: /Recorridos de hoy/ })
      expect(link).toHaveAttribute('href', '/admin/collection-routes?date=2026-11-17')
      expect(screen.queryByRole('button')).not.toBeInTheDocument()
    })

    test('conserva la barra, el tinte y el ícono de su color', () => {
      render(
        <CatalogStatCard value={3} label="Activos" colorVariant="blue" href="/admin/x" icon={<span data-testid="stat-icon" />} />
      )

      const card = screen.getByTestId('catalog-stat-card')
      expect(card).toHaveClass('border-l-4', 'border-l-blue-500', 'bg-blue-500/5')
      expect(screen.getByTestId('stat-icon').parentElement).toHaveClass('bg-blue-500/15')
      expect(screen.getByRole('link')).toContainElement(card)
    })

    // Color del módulo del menú (variable CSS, no de la paleta): la barra,
    // el tinte y la ficha del ícono toman ese color.
    test('con accentColor tiñe la tarjeta y la ficha del ícono con ese color', () => {
      render(
        <CatalogStatCard
          value={3}
          label="Activos"
          accentColor="var(--sidebar-group-logistica-to)"
          href="/admin/x"
          icon={<span data-testid="stat-icon" />}
        />
      )

      const card = screen.getByTestId('catalog-stat-card')
      expect(card.getAttribute('style')).toContain('border-left-color: var(--sidebar-group-logistica-to)')
      expect(card.getAttribute('style')).toContain('color-mix(in oklch, var(--sidebar-group-logistica-to)')
      const chip = screen.getByTestId('stat-icon').parentElement!
      expect(chip.getAttribute('style')).toContain('color: var(--sidebar-group-logistica-to)')
      expect(chip.getAttribute('style')).toContain('color-mix(in oklch, var(--sidebar-group-logistica-to)')
    })
  })
})
