'use client'

import dynamic from 'next/dynamic'
import { Skeleton } from '@/components/ui/skeleton'
import type { GeoMapProps } from './types'

export type { GeoAreaRing, GeoMapLine, GeoMapMarker, GeoMapProps, GeoPointLike } from './types'

function MapSkeleton() {
  return <Skeleton className="h-80 w-full rounded-lg" aria-label="Cargando el mapa" />
}

// Spec 012b (R2, T041): maplibre-gl toca `window` y WebGL al importarse; se
// carga solo en el cliente. Las pantallas importan ESTE componente, nunca
// `GeoMapClient` ni `maplibre-gl`.
const GeoMapClient = dynamic(() => import('./GeoMapClient'), { ssr: false, loading: MapSkeleton })

export function GeoMap(props: GeoMapProps) {
  return <GeoMapClient {...props} />
}
