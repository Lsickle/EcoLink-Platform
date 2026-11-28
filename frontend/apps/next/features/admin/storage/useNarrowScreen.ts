'use client'

import { useEffect, useState } from 'react'

/** Spec 026 (edge "pantallas pequeñas"): por debajo de este ancho el diseño queda en solo lectura. */
export const NARROW_SCREEN_MAX = 1024

export function useNarrowScreen(): boolean {
  const [narrow, setNarrow] = useState(false)
  useEffect(() => {
    const update = () => setNarrow(window.innerWidth < NARROW_SCREEN_MAX)
    update()
    window.addEventListener('resize', update)
    return () => window.removeEventListener('resize', update)
  }, [])
  return narrow
}
