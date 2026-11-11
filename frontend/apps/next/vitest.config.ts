import react from '@vitejs/plugin-react'
import { defineConfig } from 'vitest/config'

// Los campos `datetime-local` usan la hora local del navegador (ver
// packages/app/features/admin/dateTimeLocal.ts) y los tests esperan horas de
// Bogotá, la zona del negocio. El runner de CI está en UTC: sin esto, "07:00"
// se lee como "12:00". Se fija aquí para que los tests no dependan del equipo.
process.env.TZ = 'America/Bogota'

export default defineConfig({
  resolve: {
    tsconfigPaths: true,
  },
  plugins: [react()],
  test: {
    environment: 'jsdom',
    setupFiles: ['./vitest.setup.ts'],
    globals: true,
    // Mitigación, no arreglo: en el runner de CI el menú de acciones de
    // Base UI a veces no abre tras el clic sintético (`findByRole('menu')`
    // no lo encuentra) en tests que pasan en local y al reintentar. Causa
    // raíz sin determinar; en local no se reintenta para no ocultarla.
    retry: process.env.CI ? 2 : 0,
    // Cierra el gap de test-location: `packages/app` es lógica compartida
    // sin su propio harness de Vitest -- se corre aquí para poder colocar
    // los tests junto al código de packages/app (convención pedida
    // explícitamente para `roleLabel.ts`, 2026-09-28), sin duplicar
    // configuración en un segundo `vitest.config.ts`.
    include: ['**/*.{test,spec}.?(c|m)[jt]s?(x)', '../../packages/app/**/*.{test,spec}.?(c|m)[jt]s?(x)'],
  },
})
