import { describe, expect, test } from 'vitest'
import { ApiValidationError, ConflictError, ForbiddenError, RateLimitError } from 'app/lib/api-client'
import { formatPercent, formatQty, inventoryErrorText, lotDetail, lotName, parseQuantity, quantityInputValue } from './inventoryFormat'

describe('inventoryFormat (spec 027)', () => {
  test('cantidades y porcentajes en formato colombiano', () => {
    expect(formatQty('1245.000')).toBe('1.245')
    expect(formatQty('300.500')).toBe('300,5')
    expect(formatPercent('30.00')).toBe('30 %')
    expect(formatPercent('95.50')).toBe('95,5 %')
    expect(quantityInputValue('1245.500')).toBe('1.245,5')
  })

  test('parseQuantity: punto de miles, coma decimal, mayor que 0 y con tope', () => {
    expect(parseQuantity('1.245,5')).toEqual({ value: 1245.5 })
    expect(parseQuantity('300')).toEqual({ value: 300 })
    expect(parseQuantity('0')).toEqual({ error: 'La cantidad debe ser mayor que 0.' })
    expect(parseQuantity('20.5')).toEqual({ error: 'Escribe la cantidad con punto de miles y coma decimal (p. ej. 1.245 o 300,5), con hasta 3 decimales.' })
    expect(parseQuantity('500', 300, 'kg por ubicar')).toEqual({ error: 'Como máximo 300 kg por ubicar.' })
    expect(parseQuantity('1.000.000.000')).toEqual({ error: 'La cantidad no puede pasar de 999.999.999.' })
  })

  test('nombre y detalle del residuo recibido: agrupado o por residuo (spec 028)', () => {
    const grouped = { uuid: 'l1', lot_uuid: 'l1', kind: 'GROUPED' as const, name: 'Incineración agrupada', generator: null, service_request: null, waste: null, generators_count: 3, wastes_count: 5, weighed_at: null, received_at: null, treatment: { id: 3, name: 'Incineración' } }
    expect(lotName(grouped)).toBe('Incineración agrupada')
    expect(lotDetail(grouped)).toBe('Agrupado · 3 generadores · 5 residuos')
    const perWaste = { ...grouped, kind: 'PER_WASTE' as const, name: null, generators_count: null, wastes_count: null, generator: { id: 1, name: 'Industrias Andinas' }, service_request: { id: 2, code: 'SR-1' }, waste: { id: 3, name: 'Aceite usado', code: 'RES-1' } }
    expect(lotName(perWaste)).toBe('Aceite usado')
    expect(lotDetail(perWaste)).toBe('Industrias Andinas · SR-1 · RES-1')
  })

  test('mensajes de los rechazos del contrato', () => {
    const reject = (body: Record<string, unknown>, message = 'Servidor.') => new ApiValidationError('x', { quantity_kg: [message] }, body)
    expect(inventoryErrorText(reject({ code: 'CAPACITY_EXCEEDED', free: '100.000', unit: 'L' }))).toBe('El espacio no tiene cupo suficiente: quedan 100 L.')
    expect(inventoryErrorText(reject({ code: 'UNPLACED_EXCEEDED', unplaced_kg: '200.000' }))).toBe('Solo quedan 200 kg por ubicar.')
    expect(inventoryErrorText(reject({ code: 'QUANTITY_EXCEEDS_STORED', stored_kg: '300.000' }))).toBe('En este espacio solo hay 300 kg de ese residuo.')
    expect(inventoryErrorText(reject({ code: 'QUANTITY_EXCEEDS_STORED', stored_l: '90.000' }))).toBe('En este espacio solo hay 90 L de ese residuo.')
    expect(inventoryErrorText(reject({ code: 'WRONG_BRANCH' }))).toBe('El destino es de otra sede: el almacenamiento y el tratamiento deben ser de la misma sede.')
    expect(inventoryErrorText(reject({ code: 'BRANCH_INACTIVE' }))).toBe('La sede está inactiva: solo se permiten salidas (tratar, entregar o registrar merma).')
    expect(inventoryErrorText(reject({ code: 'QUANTITY_EXCEEDS_BALANCE', available_kg: '150.000' }))).toBe('El residuo admite como máximo 150 kg en ese tratamiento.')
    expect(inventoryErrorText(reject({ code: 'MIXING_NOT_ALLOWED' }, 'No se pueden mezclar.'))).toBe('No se pueden mezclar.')
    expect(inventoryErrorText(new ConflictError('Cambió.', { code: 'EXECUTION_CHANGED' }))).toBe('El tratamiento cambió mientras tanto. Elija de nuevo.')
    expect(inventoryErrorText(new RateLimitError(30))).toBe('Demasiados movimientos seguidos: espere 30 segundos e inténtelo de nuevo.')
    expect(inventoryErrorText(new ForbiddenError('No.'))).toBe('No tiene permiso para mover residuos en este almacenamiento.')
  })
})
