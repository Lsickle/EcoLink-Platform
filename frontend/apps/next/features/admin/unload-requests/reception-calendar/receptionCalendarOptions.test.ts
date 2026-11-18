import { describe, expect, test } from 'vitest'
import { RECEPTION_CALENDAR_OPTIONS, formatEventTime, initialDateOption, pickReceptionBranchId } from './receptionCalendarOptions'

// Prueba en navegador (2026-11-07): la semana arrancaba en las 0 h y el eje
// decía "0, 1, 2…". FullCalendar no se renderiza en Vitest: se prueban las
// opciones que recibe `EventCalendar`.
describe('RECEPTION_CALENDAR_OPTIONS', () => {
  test('la vista arranca a las 06:00', () => {
    expect(RECEPTION_CALENDAR_OPTIONS.scrollTime).toBe('06:00:00')
  })

  test('el eje y las horas de los eventos van en 24 h con minutos ("06:00")', () => {
    const format = { hour: '2-digit', minute: '2-digit', hour12: false }
    expect(RECEPTION_CALENDAR_OPTIONS.slotHeaderFormat).toEqual(format)
    // Lo que produce ese formato en es-CO.
    expect(new Intl.DateTimeFormat('es-CO', format as Intl.DateTimeFormatOptions).format(new Date(2030, 0, 1, 6, 0))).toBe(
      '06:00'
    )
  })

  // Prueba en navegador (2026-11-07): los eventos decían "7:30–9:30". El locale
  // de FullCalendar es `es`, y en ICU `formatRange` de `es` quita el cero
  // inicial aunque se pida '2-digit'. Se formatea cada extremo a mano.
  test('las horas de los eventos llevan cero inicial, como el eje ("07:30–09:30")', () => {
    expect(RECEPTION_CALENDAR_OPTIONS.eventTimeFormat).toBe(formatEventTime)
    expect(formatEventTime({ start: { hour: 7, minute: 30 }, end: { hour: 9, minute: 30 } })).toBe('07:30–09:30')
    expect(formatEventTime({ start: { hour: 19, minute: 0 }, end: { hour: 0, minute: 15 } })).toBe('19:00–00:15')
    expect(formatEventTime({ start: { hour: 6, minute: 5 }, end: null })).toBe('06:05')
  })

  // `scrollTime` solo tiene efecto con scroll interno: con `height: 'auto'` la
  // vista arrancaba en las 00:00.
  test('el calendario tiene una altura fija con scroll interno, para que abra en las 06:00', () => {
    expect(RECEPTION_CALENDAR_OPTIONS.height).toBe('calc(100vh - 260px)')
    expect(RECEPTION_CALENDAR_OPTIONS.height).not.toBe('auto')
  })

  test('semana como vista inicial, saltos de 15 minutos y franjas de 1 hora por defecto (FR-006, FR-009)', () => {
    expect(RECEPTION_CALENDAR_OPTIONS).toMatchObject({
      initialView: 'timeGridWeek',
      availableViews: ['timeGridDay', 'timeGridWeek', 'dayGridMonth', 'listWeek'],
      timeZone: 'local',
      snapDuration: '00:15',
      defaultTimedEventDuration: '01:00',
      slotEventOverlap: false,
      allDaySlot: false,
    })
  })
})

// Spec 017 (T025, research R5): la tarjeta "Citas de recepción de hoy" de
// Inicio enlaza con `?date=YYYY-MM-DD`; el calendario abre en esa fecha.
describe('initialDateOption (spec 017 T025)', () => {
  test('una fecha válida pasa como initialDate de FullCalendar', () => {
    expect(initialDateOption('2026-11-17')).toEqual({ initialDate: '2026-11-17' })
  })

  test('sin fecha, o con una mal formada o inexistente, el calendario abre en hoy', () => {
    expect(initialDateOption(undefined)).toEqual({})
    expect(initialDateOption('17/11/2026')).toEqual({})
    expect(initialDateOption('2026-13-40')).toEqual({})
  })
})

// Spec 017 (aclaración 16): "Citas de hoy" enlaza con `?branch={id}`; el
// calendario abre en esa planta si el usuario la tiene entre sus plantas.
describe('pickReceptionBranchId (spec 017)', () => {
  const branches = [
    { id: 1, isOwn: false },
    { id: 2, isOwn: true },
    { id: 3, isOwn: true },
  ]

  test('sin selección, abre en la planta del enlace si está entre las del usuario', () => {
    expect(pickReceptionBranchId(null, branches, 3)).toBe(3)
  })

  // Aclaración 23: el enlace puede ser una planta de otra organización que el
  // calendario le deja elegir (destinataria o transportadora).
  test('acepta una planta de otra organización si está en la lista del calendario', () => {
    expect(pickReceptionBranchId(null, branches, 1)).toBe(1)
  })

  test('si la planta del enlace no está, comportamiento actual: la primera propia', () => {
    expect(pickReceptionBranchId(null, branches, 99)).toBe(2)
    expect(pickReceptionBranchId(null, branches, undefined)).toBe(2)
  })

  test('una selección vigente se conserva (el enlace solo decide al abrir)', () => {
    expect(pickReceptionBranchId(1, branches, 3)).toBe(1)
  })

  test('sin plantas propias, la primera; sin plantas, ninguna', () => {
    expect(pickReceptionBranchId(null, [{ id: 5, isOwn: false }], undefined)).toBe(5)
    expect(pickReceptionBranchId(null, [], 3)).toBeNull()
  })
})
