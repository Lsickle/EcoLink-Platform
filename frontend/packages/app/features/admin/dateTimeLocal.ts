// Conversión entre el valor de `<input type="datetime-local">` (hora local del
// navegador, sin zona: "2026-11-10T08:00") y el ISO que viaja al backend, que
// corre en UTC. Sin esto, mandar el valor crudo hace que el servidor lo lea
// como UTC y cada edición corre la hora (spec 009, /code-review).

const pad = (n: number) => String(n).padStart(2, '0')

/** "2026-11-10T08:00" (hora local) -> "2026-11-10T13:00:00.000Z". */
export function dateTimeLocalToIso(value: string): string | null {
  if (!value) return null
  // Sin zona en la cadena, `Date` la interpreta como hora local.
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? null : date.toISOString()
}

/** ISO del servidor (con Z u offset) -> "2026-11-10T08:00" en hora local. */
export function isoToDateTimeLocal(value: string | null | undefined): string {
  if (!value) return ''
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return ''
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}

/**
 * Instante con el offset LOCAL del navegador: "2026-11-10T19:00:00-05:00".
 * Spec 010 (/code-review): enviar `toISOString()` (en Z) hacía que una franja
 * desde las 19:00 en Bogotá se leyera en el servidor como del día siguiente.
 */
export function toLocalIsoWithOffset(date: Date): string {
  const offsetMinutes = -date.getTimezoneOffset()
  const sign = offsetMinutes >= 0 ? '+' : '-'
  const absolute = Math.abs(offsetMinutes)
  return (
    `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}` +
    `T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}` +
    `${sign}${pad(Math.floor(absolute / 60))}:${pad(absolute % 60)}`
  )
}
