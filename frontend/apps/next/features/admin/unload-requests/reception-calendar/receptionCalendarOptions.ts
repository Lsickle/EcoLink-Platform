// Opciones fijas que el Calendario de Recepciones pasa a `EventCalendar`
// (spec 010, FR-006 y FR-009). Viven aparte para poder probarlas: FullCalendar
// no se renderiza en Vitest.

// 24 h con minutos: "06:00" en es-CO (prueba en navegador, 2026-11-07: el eje
// mostraba "0, 1, 2…").
const HOUR_MINUTE_FORMAT = { hour: '2-digit', minute: '2-digit', hour12: false } as const

const pad = (n: number) => String(n).padStart(2, '0')

type WallClock = { hour: number; minute: number }

/**
 * Horas de los eventos: "07:30–09:30". Prueba en navegador (2026-11-07): con
 * `HOUR_MINUTE_FORMAT` salían "7:30–9:30", porque el locale de FullCalendar es
 * `es` y en ICU `formatRange` de `es` quita el cero inicial aunque se pida
 * '2-digit' (`format` sí lo deja). Como formateador por función, FullCalendar
 * pasa cada extremo ya en la hora de pared de `timeZone: 'local'`.
 */
export function formatEventTime(info: { start: WallClock; end?: WallClock | null }): string {
  const start = `${pad(info.start.hour)}:${pad(info.start.minute)}`
  return info.end ? `${start}–${pad(info.end.hour)}:${pad(info.end.minute)}` : start
}

export const RECEPTION_CALENDAR_OPTIONS = {
  // FR-006: día, semana (inicial), mes y lista.
  initialView: 'timeGridWeek',
  availableViews: ['timeGridDay', 'timeGridWeek', 'dayGridMonth', 'listWeek'],
  timeZone: 'local',
  // La vista arranca en la jornada, sin obligar a desplazarse desde las 0 h.
  // `scrollTime` solo actúa con scroll interno: con `height: 'auto'` la vista
  // arrancaba en las 00:00. El workspace le pone además una altura mínima.
  scrollTime: '06:00:00',
  height: 'calc(100vh - 260px)',
  slotHeaderFormat: HOUR_MINUTE_FORMAT,
  eventTimeFormat: formatEventTime,
  // Decisión 3: saltos de 15 minutos y franjas que nacen de 1 hora.
  snapDuration: '00:15',
  defaultTimedEventDuration: '01:00',
  // Decisión 3: citas a la misma hora, una al lado de la otra.
  slotEventOverlap: false,
  allDaySlot: false,
  nowIndicator: true,
  dayMaxEvents: 3,
}

/**
 * Spec 017 (T025, research R5): `?date=YYYY-MM-DD` (tarjeta "Citas de
 * recepción de hoy" de Inicio) como `initialDate` de FullCalendar. Una fecha
 * mal formada o inexistente se ignora y el calendario abre en hoy, como desde
 * el menú. La vista inicial (semana) no cambia.
 */
export function initialDateOption(date: string | undefined): { initialDate?: string } {
  if (!date || !/^\d{4}-\d{2}-\d{2}$/.test(date)) return {}
  const [year, month, day] = date.split('-').map(Number) as [number, number, number]
  const parsed = new Date(year, month - 1, day)
  const isReal = parsed.getFullYear() === year && parsed.getMonth() === month - 1 && parsed.getDate() === day
  return isReal ? { initialDate: date } : {}
}

/**
 * Sede del calendario al cambiar las opciones: se conserva la elegida si sigue
 * disponible; si no, la del enlace (`?branch=`, spec 017 aclaración 16) cuando
 * está entre las del usuario; si no, la primera propia (o la primera, para el
 * lado que pide), como antes.
 */
export function pickReceptionBranchId(
  current: number | null,
  branches: ReadonlyArray<{ id: number; isOwn: boolean }>,
  initialBranchId: number | undefined
): number | null {
  if (current != null && branches.some((branch) => branch.id === current)) return current
  if (initialBranchId != null && branches.some((branch) => branch.id === initialBranchId)) return initialBranchId
  return (branches.find((branch) => branch.isOwn) ?? branches[0])?.id ?? null
}
