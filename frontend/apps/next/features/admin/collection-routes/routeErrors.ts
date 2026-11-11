import { ApiValidationError, ConflictError } from 'app/features/admin/api'

export type RouteErrors = {
  fields: Record<string, string>
  /** Errores por posición de parada (`stops.N.*`), en el orden enviado. */
  stops: Record<number, string[]>
  general: string[]
}

const HEADER_FIELDS = new Set([
  'vehicle_id',
  'transport_personnel_id',
  'assistant_personnel_id',
  'start_branch_id',
  'departure_at',
  'planned_end_at',
  'return_leg_km',
  'observations',
])

export const CONFLICT_MESSAGE =
  'Otra persona modificó este recorrido mientras lo editaba. Recargue para ver la versión vigente antes de volver a guardar.'

/**
 * 422 del planificador (contracts/api.md): errores de cabecera por campo,
 * `stops.N.*` por parada y el resto (`stops`, `status`, `reason`) generales.
 */
export function splitRouteErrors(error: unknown): RouteErrors {
  const result: RouteErrors = { fields: {}, stops: {}, general: [] }
  if (error instanceof ApiValidationError) {
    // Spec 013 (RN-193, T077): con `missing_manifests` el editor muestra la
    // lista estructurada (con enlaces); el texto plano de `manifests` sobra.
    const hasMissingManifests = Array.isArray(error.body?.missing_manifests) && error.body.missing_manifests.length > 0
    for (const [key, messages] of Object.entries(error.errors)) {
      const message = messages[0]
      if (!message) continue
      if (key === 'manifests' && hasMissingManifests) continue
      const stopMatch = /^stops\.(\d+)(\.|$)/.exec(key)
      if (stopMatch) {
        const index = Number(stopMatch[1])
        result.stops[index] = [...(result.stops[index] ?? []), ...messages]
      } else if (HEADER_FIELDS.has(key)) {
        result.fields[key] = message
      } else {
        result.general.push(...messages)
      }
    }
    if (Object.keys(error.errors).length === 0) result.general.push(error.message)
    return result
  }
  if (error instanceof ConflictError) {
    result.general.push(CONFLICT_MESSAGE)
    return result
  }
  result.general.push(error instanceof Error ? error.message : 'Error inesperado.')
  return result
}
