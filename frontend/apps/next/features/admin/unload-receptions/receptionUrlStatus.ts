// Spec 017 (T025, research R5): estados de "Recepciones por registrar" que se
// aceptan desde `?status=`. Archivo sin 'use client' para que la página (un
// componente de servidor) pueda leerlos.
export const UNLOAD_RECEPTION_URL_STATUSES = ['DECLARED', 'WEIGHED', 'CLOSED'] as const

export type UnloadReceptionUrlStatus = (typeof UNLOAD_RECEPTION_URL_STATUSES)[number]

export function unloadReceptionUrlStatus(value: string | string[] | undefined): UnloadReceptionUrlStatus | undefined {
  return UNLOAD_RECEPTION_URL_STATUSES.find((status) => status === value)
}
