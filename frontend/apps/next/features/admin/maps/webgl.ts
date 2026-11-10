/**
 * Spec 012b (R2): maplibre-gl v6 requiere WebGL2. Sin él no se intenta el
 * mapa y se muestra el aviso (FR-015). Va aparte para simularlo en los tests
 * (jsdom no tiene WebGL).
 */
export function supportsWebGL2(): boolean {
  if (typeof window === 'undefined' || typeof document === 'undefined') return false
  if (typeof (window as { WebGL2RenderingContext?: unknown }).WebGL2RenderingContext === 'undefined') return false
  try {
    return document.createElement('canvas').getContext('webgl2') !== null
  } catch {
    return false
  }
}
