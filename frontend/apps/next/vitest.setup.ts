import '@testing-library/jest-dom/vitest'
import { configure } from '@testing-library/dom'
import { vi } from 'vitest'

// El valor por defecto (1000 ms) se queda corto en runners lentos (CI): los
// `findBy*` que esperan un menú o diálogo de Base UI fallaban ahí aunque
// pasan en local. Solo es un tope de espera; no ralentiza los tests que pasan.
configure({ asyncUtilTimeout: 5000 })

// Spec 012b (R2, T039): jsdom no tiene WebGL2. `maplibre-gl` y `terra-draw`
// se sustituyen por dobles que registran llamadas (test/mocks/*). Ningún
// test carga teselas ni sale a internet.
vi.mock('maplibre-gl', async () => await import('./test/mocks/maplibre-gl'))
vi.mock('maplibre-gl/dist/maplibre-gl.css', () => ({}))
vi.mock('terra-draw', async () => await import('./test/mocks/terra-draw'))
vi.mock('terra-draw-maplibre-gl-adapter', async () => {
  const { TerraDrawMapLibreGLAdapter } = await import('./test/mocks/terra-draw')
  return { TerraDrawMapLibreGLAdapter }
})
