import { describe, expect, test } from 'vitest'
import { buildAnnouncements, SCREEN_READER_INSTRUCTIONS } from './CollectionRouteStopList'

// D7 / research R10: los anuncios del arrastre para lector de pantalla van en español.
describe('anuncios de @dnd-kit en español', () => {
  const positions: Record<string, number> = { a: 1, b: 2, c: 3 }
  const announcements = buildAnnouncements((id) => ({ label: `recolección ${String(id)}`, position: positions[String(id)] ?? 0, total: 3 }))
  const active = { id: 'a' } as never
  const over = { id: 'c' } as never

  test('tomar, mover, soltar y cancelar', () => {
    expect(announcements.onDragStart({ active })).toBe('Se tomó la parada recolección a, en la posición 1 de 3.')
    expect(announcements.onDragOver({ active, over })).toBe('La parada recolección a se movió a la posición 3 de 3.')
    expect(announcements.onDragOver({ active, over: null })).toBe('La parada recolección a ya no está sobre una posición válida.')
    expect(announcements.onDragEnd({ active, over })).toBe('Se soltó la parada recolección a en la posición 3 de 3.')
    expect(announcements.onDragCancel({ active, over: null })).toBe(
      'Se canceló el movimiento. La parada recolección a volvió a la posición 1 de 3.'
    )
  })

  test('al tomar la parada no anuncia un movimiento sobre sí misma', () => {
    // onDragOver se dispara sobre la misma parada justo después de tomarla:
    // no debe pisar el "Se tomó…" con "se movió a la posición 1".
    expect(announcements.onDragOver({ active, over: { id: 'a' } as never })).toBeUndefined()
  })

  test('instrucciones de teclado', () => {
    expect(SCREEN_READER_INSTRUCTIONS.draggable).toMatch(/espacio o Enter/)
    expect(SCREEN_READER_INSTRUCTIONS.draggable).toMatch(/Escape para cancelar/)
  })
})
