import { fireEvent, render, screen, within } from '@testing-library/react'
import { afterAll, beforeAll, describe, expect, test, vi } from 'vitest'
import { buildAnnouncements, CollectionRouteStopList, SCREEN_READER_INSTRUCTIONS, StartPointRow } from './CollectionRouteStopList'
import type { EditorPickupStop, EditorStop, EditorUnloadStop } from './useCollectionRouteEditor'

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

  test('instrucciones de teclado (se conservan)', () => {
    expect(SCREEN_READER_INSTRUCTIONS.draggable).toMatch(/espacio o Enter/)
  })
})

// Spec 012b (US6, US3-2, T116): la parada cuya sede no tiene ubicación
// confirmada se marca, con enlace a "Sedes por confirmar".
describe('marca de sede sin confirmar', () => {
  function stop(location: { status: 'NONE' | 'PENDING' | 'CONFIRMED'; latitude: number | null; longitude: number | null }): EditorStop {
    return {
      key: 'pickup-1',
      stop_type: 'PICKUP',
      stop_id: 1,
      transport_schedule_id: 1,
      service_request: { id: 1, request_code: 'SOL-1', flow_type: 'DIRECT', is_exclusive_service: false },
      gestor_organization_id: null,
      generator: null,
      branch: { id: 9, name: 'Sede Chía', location },
      pickup_window_start: null,
      pickup_window_end: null,
      leg_km: null,
      execution_status: null,
      not_collected_reason: null,
      items: [],
    }
  }

  function renderList(stops: EditorStop[]) {
    render(
      <CollectionRouteStopList
        stops={stops}
        loads={{}}
        assignment={{}}
        cumulativeKm={{}}
        capacity={{ kg: null, m3: null }}
        editable={false}
        routeDate="2026-11-12"
        stopErrors={{}}
        onMove={vi.fn()}
        onRemove={vi.fn()}
        onUpdate={vi.fn()}
      />
    )
  }

  test.each([
    ['NONE', 'Sin ubicación'],
    ['PENDING', 'Ubicación por confirmar'],
  ] as const)('%s se marca y enlaza al listado', (status, label) => {
    renderList([stop({ status, latitude: null, longitude: null })])
    const row = screen.getAllByRole('listitem')[0]!
    expect(within(row).getByText(label)).toBeInTheDocument()
    expect(within(row).getByRole('link', { name: 'Sedes por confirmar' })).toHaveAttribute('href', '/admin/branches/location-review')
  })

  test('confirmada no se marca', () => {
    renderList([stop({ status: 'CONFIRMED', latitude: 4.8, longitude: -74.0 })])
    expect(screen.queryByRole('link', { name: 'Sedes por confirmar' })).not.toBeInTheDocument()
  })
})

describe('anuncios de @dnd-kit en español (instrucciones)', () => {
  test('instrucciones de teclado', () => {
    expect(SCREEN_READER_INSTRUCTIONS.draggable).toMatch(/espacio o Enter/)
    expect(SCREEN_READER_INSTRUCTIONS.draggable).toMatch(/Escape para cancelar/)
  })
})

// Spec 014 (T051, US1, US4, US5, FR-024, FR-027): marcas de paso por parada.
describe('marcas de paso por parada (spec 014)', () => {
  const originalTz = process.env.TZ
  beforeAll(() => {
    // FR-027: la hora se muestra en Bogotá aunque el dispositivo esté en otra zona.
    process.env.TZ = 'Asia/Tokyo'
  })
  afterAll(() => {
    if (originalTz === undefined) delete process.env.TZ
    else process.env.TZ = originalTz
  })

  const checkpoint = (overrides: Record<string, unknown> = {}) => ({
    id: 92,
    recorded_at: '2026-11-12T15:42:00Z',
    recorded_by: { id: 7, name: 'Andrea Rojas' },
    source: 'USER',
    can_void: false,
    ...overrides,
  })

  function pickup(overrides: Partial<EditorPickupStop> = {}): EditorPickupStop {
    return {
      key: 'pickup-1',
      stop_type: 'PICKUP',
      stop_id: 901,
      transport_schedule_id: 1,
      service_request: { id: 1, request_code: 'SOL-1', flow_type: 'DIRECT', is_exclusive_service: false },
      gestor_organization_id: null,
      generator: { id: 77, legal_name: 'Clínica Norte' },
      branch: null,
      pickup_window_start: '2026-11-12T15:00:00Z',
      pickup_window_end: '2026-11-12T16:00:00Z',
      leg_km: null,
      execution_status: 'PENDING',
      not_collected_reason: null,
      items: [
        { transport_schedule_item_id: 7001, waste_service_request_item_id: 3001, waste: { id: 9, name: 'Biosanitarios', code: null }, scheduled_quantity: 120, container_quantity: null, measurement_unit: { code: 'KG' }, estimated_weight_kg: 120, estimated_volume_m3: null, actual_quantity: null, actual_weight_kg: null, actual_volume_m3: null },
      ],
      checkpoints: { arrival: null, departure: null, dwell_seconds: null, voided: [] },
      permissions: { can_arrive: true, can_depart: false, can_add_additional_waste: false },
      ...overrides,
    }
  }

  function renderList(stops: EditorStop[], props: Partial<React.ComponentProps<typeof CollectionRouteStopList>> = {}) {
    const handlers = { onArrive: vi.fn(), onDepart: vi.fn(), onCollect: vi.fn(), onNotCollected: vi.fn(), onVoidCheckpoint: vi.fn(), onAddAdditionalWaste: vi.fn(), onWithdrawAdditionalWaste: vi.fn() }
    render(
      <CollectionRouteStopList
        stops={stops}
        loads={{}}
        assignment={{}}
        cumulativeKm={{}}
        capacity={{ kg: null, m3: null }}
        editable={false}
        routeDate="2026-11-12"
        stopErrors={{}}
        onMove={vi.fn()}
        onRemove={vi.fn()}
        onUpdate={vi.fn()}
        executing
        {...handlers}
        {...props}
      />
    )
    return { row: screen.getAllByRole('listitem').find((item) => item.hasAttribute('data-stop-key'))!, handlers }
  }

  test('sin llegada: "Registrar llegada" y el resultado deshabilitado', () => {
    const { row, handlers } = renderList([pickup()])
    expect(within(row).getByRole('button', { name: 'Marcar recogido' })).toBeDisabled()
    expect(within(row).getByRole('button', { name: 'Marcar no recogido' })).toBeDisabled()
    expect(within(row).getByText('Registre la llegada para marcar el resultado.')).toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: 'Registrar salida' })).not.toBeInTheDocument()
    fireEvent.click(within(row).getByRole('button', { name: 'Registrar llegada' }))
    expect(handlers.onArrive).toHaveBeenCalled()
  })

  test('con llegada: habilita Recogido / No recogido; muestra hora programada, llegada y quién, en hora de Bogotá', () => {
    const { row } = renderList([
      pickup({ checkpoints: { arrival: checkpoint(), departure: null, dwell_seconds: null, voided: [] }, permissions: { can_arrive: false, can_depart: false, can_add_additional_waste: false } }),
    ])
    expect(within(row).getByRole('button', { name: 'Marcar recogido' })).toBeEnabled()
    expect(within(row).queryByRole('button', { name: 'Registrar llegada' })).not.toBeInTheDocument()
    expect(within(row).getByText('Programada: 10:00 – 11:00')).toBeInTheDocument()
    expect(within(row).getByText('Llegada: 10:42 · Andrea Rojas')).toBeInTheDocument()
    expect(within(row).getByText('Salida: —')).toBeInTheDocument()
  })

  test('"Registrar salida" solo con resultado (can_depart) y tiempo en el punto', () => {
    const { row, handlers } = renderList([
      pickup({
        execution_status: 'NOT_COLLECTED',
        checkpoints: { arrival: checkpoint(), departure: null, dwell_seconds: null, voided: [] },
        permissions: { can_arrive: false, can_depart: true, can_add_additional_waste: false },
      }),
    ])
    fireEvent.click(within(row).getByRole('button', { name: 'Registrar salida' }))
    expect(handlers.onDepart).toHaveBeenCalled()
  })

  test('salida registrada: tiempo en el punto y "completada al desplegar" si source = BACKFILL', () => {
    const { row } = renderList([
      pickup({
        execution_status: 'COLLECTED',
        checkpoints: {
          arrival: checkpoint({ source: 'BACKFILL', recorded_by: null }),
          departure: checkpoint({ id: 93, recorded_at: '2026-11-12T16:03:00Z' }),
          dwell_seconds: 1260,
          voided: [],
        },
        permissions: { can_arrive: false, can_depart: false, can_add_additional_waste: false },
      }),
    ])
    expect(within(row).getByText('Llegada: 10:42 · completada al desplegar')).toBeInTheDocument()
    expect(within(row).getByText('Salida: 11:03 · Andrea Rojas')).toBeInTheDocument()
    expect(within(row).getByText('Tiempo en el punto: 21 min')).toBeInTheDocument()
  })

  test('historial de anuladas tachado con motivo, y "Anular" solo con can_void (US4)', () => {
    const { row, handlers } = renderList([
      pickup({
        checkpoints: {
          arrival: checkpoint({ id: 95, can_void: true }),
          departure: null,
          dwell_seconds: null,
          voided: [{ id: 88, checkpoint_type: 'ARRIVAL', recorded_at: '2026-11-12T15:30:00Z', recorded_by: { id: 7, name: 'Andrea Rojas' }, voided_at: '2026-11-12T15:35:00Z', voided_by: { id: 3, name: 'Logística Uno' }, void_reason: 'Pulsé antes de llegar.' }],
        },
        permissions: { can_arrive: false, can_depart: false, can_add_additional_waste: false },
      }),
    ])
    const voided = within(row).getByTestId('voided-checkpoint-88')
    expect(voided.querySelector('del')).toHaveTextContent('Llegada 10:30 · Andrea Rojas')
    expect(voided).toHaveTextContent('Anulada por Logística Uno el 12/11/2026, 10:35. Motivo: Pulsé antes de llegar.')
    fireEvent.click(within(row).getByRole('button', { name: 'Anular llegada' }))
    expect(handlers.onVoidCheckpoint).toHaveBeenCalledWith(expect.objectContaining({ stop_id: 901 }), 'ARRIVAL', expect.objectContaining({ id: 95 }))
  })

  test('sin can_void no ofrece "Anular"', () => {
    const { row } = renderList([pickup({ checkpoints: { arrival: checkpoint(), departure: null, dwell_seconds: null, voided: [] } })])
    expect(within(row).queryByRole('button', { name: /^Anular/ })).not.toBeInTheDocument()
  })

  test('residuo adicional: botón con can_add_additional_waste, marca en el ítem y "Retirar" (US5)', () => {
    const base = pickup()
    const { row, handlers } = renderList([
      pickup({
        permissions: { can_arrive: true, can_depart: false, can_add_additional_waste: true },
        items: [...base.items, { ...base.items[0]!, transport_schedule_item_id: 7002, waste_service_request_item_id: 3005, waste: { id: 11, name: 'Aceites usados', code: null }, added_on_site: true }],
      }),
    ])
    expect(within(row).getByText('Incluido en sitio a solicitud del Generador')).toBeInTheDocument()
    fireEvent.click(within(row).getByRole('button', { name: 'Agregar residuo adicional' }))
    expect(handlers.onAddAdditionalWaste).toHaveBeenCalled()
    fireEvent.click(within(row).getByRole('button', { name: 'Retirar Aceites usados' }))
    expect(handlers.onWithdrawAdditionalWaste).toHaveBeenCalledWith(expect.objectContaining({ stop_id: 901 }), expect.objectContaining({ waste_service_request_item_id: 3005 }))
  })

  test('sin can_add_additional_waste no se ofrece agregar ni retirar', () => {
    const base = pickup()
    const { row } = renderList([pickup({ items: [{ ...base.items[0]!, added_on_site: true }] })])
    expect(within(row).getByText('Incluido en sitio a solicitud del Generador')).toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: 'Agregar residuo adicional' })).not.toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: /^Retirar/ })).not.toBeInTheDocument()
  })
})

describe('punto de inicio (spec 014, FR-001)', () => {
  test('Confirmado: "Registrar salida" con la hora programada', () => {
    const onDepart = vi.fn()
    render(<StartPointRow branchName="Base Fontibón" plannedAt="2026-11-12T12:00:00Z" departure={null} canDepart onDepart={onDepart} />)
    const row = screen.getByRole('group', { name: 'Punto de inicio' })
    expect(within(row).getByText('Base Fontibón')).toBeInTheDocument()
    expect(within(row).getByText('Programada: 07:00')).toBeInTheDocument()
    fireEvent.click(within(row).getByRole('button', { name: 'Registrar salida' }))
    expect(onDepart).toHaveBeenCalled()
  })

  test('con la salida registrada muestra hora y quién, y "Anular salida" solo con can_void', () => {
    const onVoid = vi.fn()
    render(
      <StartPointRow
        branchName="Base Fontibón"
        plannedAt="2026-11-12T12:00:00Z"
        departure={{ id: 91, recorded_at: '2026-11-12T12:05:00Z', recorded_by: { id: 7, name: 'Andrea Rojas' }, source: 'USER', can_void: true }}
        canDepart={false}
        onVoid={onVoid}
      />
    )
    const row = screen.getByRole('group', { name: 'Punto de inicio' })
    expect(within(row).getByText('Salida: 07:05 · Andrea Rojas')).toBeInTheDocument()
    expect(within(row).queryByRole('button', { name: 'Registrar salida' })).not.toBeInTheDocument()
    fireEvent.click(within(row).getByRole('button', { name: 'Anular salida' }))
    expect(onVoid).toHaveBeenCalled()
  })
})

// Spec 015 (contracts §1 "Recepción en el detalle del recorrido"): cada
// parada UNLOAD trae `reception` (null = nadie la ha abierto); la lista
// muestra su estado y la conciliación pendiente sin abrir el panel.
describe('estado de la recepción en el descargue (spec 015)', () => {
  function unloadStop(reception: EditorUnloadStop['reception']): EditorStop {
    return {
      key: 'unload-41',
      stop_type: 'UNLOAD',
      stop_id: 41,
      unload_branch: { id: 27, name: 'Planta Mosquera', organization_id: 7 },
      planned_arrival_at: null,
      leg_km: null,
      execution_status: 'PENDING',
      unload_request: null,
      ...(reception !== undefined ? { reception } : {}),
    }
  }

  function renderList(stops: EditorStop[]) {
    render(
      <CollectionRouteStopList
        stops={stops}
        loads={{}}
        assignment={{}}
        cumulativeKm={{}}
        capacity={{ kg: null, m3: null }}
        editable={false}
        routeDate="2026-11-12"
        stopErrors={{}}
        onMove={vi.fn()}
        onRemove={vi.fn()}
        onUpdate={vi.fn()}
      />
    )
  }

  test.each([
    [null, 'Recepción: Sin abrir'],
    [{ id: 5, status: 'OPEN', mode: 'PLATFORM', requires_conciliation: false }, 'Recepción: Por declarar'],
    [{ id: 5, status: 'DECLARED', mode: 'PLATFORM', requires_conciliation: false }, 'Recepción: Declarado'],
    [{ id: 5, status: 'WEIGHED', mode: 'PLATFORM', requires_conciliation: false }, 'Recepción: Pesado, por firmar'],
    [{ id: 5, status: 'CLOSED', mode: 'EXTERNAL', requires_conciliation: false }, 'Recepción: Cerrado'],
  ] as const)('%o se muestra como "%s"', (reception, label) => {
    renderList([unloadStop(reception as EditorUnloadStop['reception'])])
    const row = screen.getAllByRole('listitem')[0]!
    expect(within(row).getByText(label)).toBeInTheDocument()
    expect(within(row).queryByText('Pendiente de conciliación')).not.toBeInTheDocument()
  })

  test('marca "Pendiente de conciliación" si la recepción lo requiere', () => {
    renderList([unloadStop({ id: 5, status: 'CLOSED', mode: 'PLATFORM', requires_conciliation: true })])
    const row = screen.getAllByRole('listitem')[0]!
    expect(within(row).getByText('Recepción: Cerrado')).toBeInTheDocument()
    expect(within(row).getByText('Pendiente de conciliación')).toBeInTheDocument()
  })

  test('sin la clave `reception` (parada nueva del editor) no muestra insignia', () => {
    renderList([unloadStop(undefined)])
    const row = screen.getAllByRole('listitem')[0]!
    expect(within(row).queryByText(/^Recepción:/)).not.toBeInTheDocument()
  })
})

// T038b (M4): en un recorrido finalizado el punto de descargue enlaza su
// recepción (panel de solo lectura, que trae el MDE).
describe('"Ver descargue" en un recorrido finalizado (T038b, M4)', () => {
  function unloadStop(reception: EditorUnloadStop['reception'], overrides: Partial<EditorUnloadStop> = {}): EditorStop {
    return {
      key: 'unload-41',
      stop_type: 'UNLOAD',
      stop_id: 41,
      unload_branch: { id: 27, name: 'Planta Mosquera', organization_id: 7 },
      planned_arrival_at: null,
      leg_km: null,
      execution_status: 'UNLOADED',
      unload_request: null,
      reception,
      ...overrides,
    }
  }

  function renderList(stops: EditorStop[], renderUnloadReception = vi.fn(() => <p>panel de recepción</p>)) {
    render(
      <CollectionRouteStopList
        stops={stops}
        loads={{}}
        assignment={{}}
        cumulativeKm={{}}
        capacity={{ kg: null, m3: null }}
        editable={false}
        routeDate="2026-11-12"
        stopErrors={{}}
        onMove={vi.fn()}
        onRemove={vi.fn()}
        onUpdate={vi.fn()}
        renderUnloadReception={renderUnloadReception}
      />
    )
    return { row: screen.getAllByRole('listitem').find((item) => item.hasAttribute('data-stop-key'))!, renderUnloadReception }
  }

  test('con la recepción cerrada abre el panel en solo lectura', () => {
    const { row, renderUnloadReception } = renderList([unloadStop({ id: 5, status: 'CLOSED', mode: 'PLATFORM', requires_conciliation: false })])
    const button = within(row).getByRole('button', { name: 'Ver descargue' })
    fireEvent.click(button)
    expect(screen.getByText('panel de recepción')).toBeInTheDocument()
    expect(renderUnloadReception).toHaveBeenCalledWith(expect.objectContaining({ stop_id: 41 }), { readOnly: true })
    expect(within(row).getByRole('button', { name: 'Ocultar descargue' })).toHaveAttribute('aria-expanded', 'true')
  })

  test('sin recepción no ofrece "Ver descargue"', () => {
    const { row } = renderList([unloadStop(null, { execution_status: 'PENDING' })])
    expect(within(row).queryByRole('button', { name: 'Ver descargue' })).not.toBeInTheDocument()
  })

  test('sin renderUnloadReception (sin permiso de ejecutar) no ofrece "Ver descargue"', () => {
    render(
      <CollectionRouteStopList
        stops={[unloadStop({ id: 5, status: 'CLOSED', mode: 'PLATFORM', requires_conciliation: false })]}
        loads={{}}
        assignment={{}}
        cumulativeKm={{}}
        capacity={{ kg: null, m3: null }}
        editable={false}
        routeDate="2026-11-12"
        stopErrors={{}}
        onMove={vi.fn()}
        onRemove={vi.fn()}
        onUpdate={vi.fn()}
      />
    )
    expect(screen.queryByRole('button', { name: 'Ver descargue' })).not.toBeInTheDocument()
  })
})

// Spec 016 (vista `past_crew`): quien salió del recorrido no siempre puede
// abrir el manifiesto de una parada; con `can_view: false` solo se ve el código.
describe('enlace al manifiesto de la parada (spec 016, can_view)', () => {
  function collectedPickup(manifest: Record<string, unknown>): EditorPickupStop {
    return {
      key: 'pickup-1',
      stop_type: 'PICKUP',
      stop_id: 901,
      transport_schedule_id: 1,
      service_request: { id: 1, request_code: 'SOL-1', flow_type: 'DIRECT', is_exclusive_service: false },
      gestor_organization_id: null,
      generator: { id: 77, legal_name: 'Clínica Norte' },
      branch: null,
      pickup_window_start: null,
      pickup_window_end: null,
      leg_km: null,
      execution_status: 'COLLECTED',
      not_collected_reason: null,
      items: [],
      manifest_load: { id: 77, manifest_number: 'MAN-2026-000123', status: { code: 'SIGNED', name: 'Firmado' }, signatures_done: 2, ...manifest },
    }
  }

  function renderList(stops: EditorStop[]) {
    render(
      <CollectionRouteStopList
        stops={stops}
        loads={{}}
        assignment={{}}
        cumulativeKm={{}}
        capacity={{ kg: null, m3: null }}
        editable={false}
        routeDate="2026-11-12"
        stopErrors={{}}
        onMove={vi.fn()}
        onRemove={vi.fn()}
        onUpdate={vi.fn()}
      />
    )
  }

  test('sin `can_view` (respuesta anterior) enlaza al manifiesto', () => {
    renderList([collectedPickup({})])
    expect(screen.getByRole('link', { name: 'Manifiesto MAN-2026-000123' })).toHaveAttribute('href', '/admin/manifest-loads/77')
  })

  test('con `can_view: false` muestra el código sin enlace', () => {
    renderList([collectedPickup({ can_view: false })])
    expect(screen.queryByRole('link', { name: /MAN-2026-000123/ })).not.toBeInTheDocument()
    expect(screen.getByText('MAN-2026-000123')).toBeInTheDocument()
  })
})

// Spec 028 (T021, Clarification 21): "Corregir cargada" en la parada de recolección recogida.
describe('Corregir cargada (spec 028 Clarification 21)', () => {
  const collected: EditorPickupStop = {
    key: 'pickup-1',
    stop_type: 'PICKUP',
    stop_id: 901,
    transport_schedule_id: 1,
    service_request: { id: 1, request_code: 'SOL-1', flow_type: 'DIRECT', is_exclusive_service: false },
    gestor_organization_id: null,
    generator: { id: 77, legal_name: 'Clínica Norte' },
    branch: null,
    pickup_window_start: null,
    pickup_window_end: null,
    leg_km: null,
    execution_status: 'COLLECTED',
    not_collected_reason: null,
    items: [
      {
        transport_schedule_item_id: 77,
        waste_service_request_item_id: 177,
        waste: { id: 5, name: 'Aceite usado', code: null },
        scheduled_quantity: 50,
        container_quantity: null,
        measurement_unit: { code: 'KG' },
        estimated_weight_kg: 50,
        estimated_volume_m3: null,
        actual_quantity: 48,
        actual_weight_kg: 48,
        actual_volume_m3: null,
        can_correct_loaded: true,
      },
    ],
    manifest_load: null,
  }

  function renderList(onCorrectLoaded?: (stop: EditorPickupStop) => void, stop: EditorPickupStop = collected) {
    render(
      <CollectionRouteStopList
        stops={[stop]}
        loads={{}}
        assignment={{}}
        cumulativeKm={{}}
        capacity={{ kg: null, m3: null }}
        editable={false}
        routeDate="2026-11-12"
        stopErrors={{}}
        onMove={vi.fn()}
        onRemove={vi.fn()}
        onUpdate={vi.fn()}
        onCorrectLoaded={onCorrectLoaded}
      />
    )
  }

  test('spec 028 con can_correct_loaded en un ítem la parada recogida ofrece "Corregir cargada"', () => {
    const onCorrectLoaded = vi.fn()
    renderList(onCorrectLoaded)
    fireEvent.click(screen.getByRole('button', { name: 'Corregir cargada' }))
    expect(onCorrectLoaded).toHaveBeenCalledWith(collected)
  })

  test('spec 028 sin la acción, o sin recoger, no aparece', () => {
    renderList(undefined)
    expect(screen.queryByRole('button', { name: 'Corregir cargada' })).not.toBeInTheDocument()
  })

  test('spec 028 sin can_correct_loaded en ningún ítem no aparece', () => {
    renderList(vi.fn(), { ...collected, items: collected.items.map((item) => ({ ...item, can_correct_loaded: false })) })
    expect(screen.queryByRole('button', { name: 'Corregir cargada' })).not.toBeInTheDocument()
  })

  test('spec 028 una parada sin recoger no ofrece "Corregir cargada"', () => {
    renderList(vi.fn(), { ...collected, execution_status: 'PENDING' })
    expect(screen.queryByRole('button', { name: 'Corregir cargada' })).not.toBeInTheDocument()
  })
})

