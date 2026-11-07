import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { ReceptionCalendarScreen } from '@/features/admin/unload-requests/reception-calendar/ReceptionCalendarScreen'

// Spec 010 (decisión 4, FR-006): el calendario reemplaza la "Agenda de
// Recepciones"; la ruta se conserva.
export const metadata: Metadata = { title: 'Calendario de Recepciones' }

export default function AdminReceptionCalendarPage() {
  return (
    <>
      <SetPageTitle title="Calendario de Recepciones" />
      <ReceptionCalendarScreen />
    </>
  )
}
