'use client'

import dynamic from 'next/dynamic'
import { useRequireAuth } from 'app/provider/auth'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'

// FullCalendar manipula el DOM directamente: se carga solo en el cliente,
// igual que la Programación de Recolección (`TransportScheduleCalendarScreen`).
const ReceptionCalendarWorkspace = dynamic(
  () => import('./ReceptionCalendarWorkspace').then((mod) => mod.ReceptionCalendarWorkspace),
  {
    ssr: false,
    loading: () => <EcoLinkSpinner label="Cargando calendario…" />,
  }
)

/**
 * Calendario de Recepciones (spec 010, FR-006, decisión 4): reemplaza la
 * "Agenda de Recepciones". Se entra con `plant_reception_schedules.read`;
 * programar, notificar y quitar exigen además `.manage` y ser del lado que
 * recibe o personal de EcoLink (FR-002), lo que resuelve el workspace.
 *
 * Spec 017 (T025, aclaración 16): `initialDate` e `initialBranchId` vienen de
 * `?date=` y `?branch=` (tarjeta "Citas de hoy" de Inicio).
 */
export function ReceptionCalendarScreen({
  initialDate,
  initialBranchId,
}: { initialDate?: string; initialBranchId?: number } = {}) {
  const { isAuthorized } = useRequireAuth('plant_reception_schedules.read')

  if (!isAuthorized) {
    return <EcoLinkSpinner />
  }

  return <ReceptionCalendarWorkspace initialDate={initialDate} initialBranchId={initialBranchId} />
}
