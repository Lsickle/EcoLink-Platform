/**
 * Spec 012b (R1.5, FR-020, FR-021, FR-023, T038): configuración del estilo del
 * mapa, leída de variables públicas. Cambiar de estilo = cambiar la variable;
 * las pantallas no cambian. Ninguna clave privada va en `NEXT_PUBLIC_*`.
 */
export const DEFAULT_MAP_STYLE_URL = 'https://tiles.openfreemap.org/styles/liberty'
export const DEFAULT_MAP_ATTRIBUTION = 'OpenFreeMap © OpenMapTiles · Datos © colaboradores de OpenStreetMap'
export const DEFAULT_MAP_CENTER = { longitude: -74.0721, latitude: 4.711 } as const

export type MapConfig = {
  styleUrl: string
  attribution: string
  defaultCenter: { longitude: number; latitude: number }
}

type MapEnv = Partial<
  Record<'NEXT_PUBLIC_MAP_STYLE_URL' | 'NEXT_PUBLIC_MAP_ATTRIBUTION' | 'NEXT_PUBLIC_MAP_DEFAULT_CENTER', string | undefined>
>

function parseCenter(value: string | undefined): { longitude: number; latitude: number } {
  const parts = (value ?? '').split(',').map((part) => part.trim())
  if (parts.length !== 2 || parts.some((part) => part === '')) return { ...DEFAULT_MAP_CENTER }
  const [longitude, latitude] = parts.map(Number) as [number, number]
  if (!Number.isFinite(longitude) || !Number.isFinite(latitude)) return { ...DEFAULT_MAP_CENTER }
  if (Math.abs(longitude) > 180 || Math.abs(latitude) > 90) return { ...DEFAULT_MAP_CENTER }
  return { longitude, latitude }
}

export function readMapConfig(env: MapEnv): MapConfig {
  return {
    styleUrl: env.NEXT_PUBLIC_MAP_STYLE_URL?.trim() || DEFAULT_MAP_STYLE_URL,
    attribution: env.NEXT_PUBLIC_MAP_ATTRIBUTION?.trim() || DEFAULT_MAP_ATTRIBUTION,
    defaultCenter: parseCenter(env.NEXT_PUBLIC_MAP_DEFAULT_CENTER),
  }
}

// Next.js solo sustituye `process.env.NEXT_PUBLIC_*` escrito literalmente.
export const mapConfig: MapConfig = readMapConfig({
  NEXT_PUBLIC_MAP_STYLE_URL: process.env.NEXT_PUBLIC_MAP_STYLE_URL,
  NEXT_PUBLIC_MAP_ATTRIBUTION: process.env.NEXT_PUBLIC_MAP_ATTRIBUTION,
  NEXT_PUBLIC_MAP_DEFAULT_CENTER: process.env.NEXT_PUBLIC_MAP_DEFAULT_CENTER,
})
