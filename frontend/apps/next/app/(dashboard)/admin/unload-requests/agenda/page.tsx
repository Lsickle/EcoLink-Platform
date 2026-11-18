import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { singleSearchParam } from '@/features/admin/listUrlFilters'
import { ReceptionCalendarScreen } from '@/features/admin/unload-requests/reception-calendar/ReceptionCalendarScreen'

// Spec 010 (decisión 4, FR-006): el calendario reemplaza la "Agenda de
// Recepciones"; la ruta se conserva.
export const metadata: Metadata = { title: 'Calendario de Recepciones' }

// Spec 017 (T025, research R5): `?date=YYYY-MM-DD` desde "Citas de recepción
// de hoy"; la pantalla ignora una fecha inválida. Aclaración 16: `?branch={id}`
// abre en esa planta si es una de las del usuario.
export default async function AdminReceptionCalendarPage({
  searchParams,
}: {
  searchParams: Promise<{ date?: string | string[]; branch?: string | string[] }>
}) {
  const { date, branch } = await searchParams
  const branchParam = singleSearchParam(branch)
  const initialBranchId = branchParam && /^\d+$/.test(branchParam) ? Number(branchParam) : undefined

  return (
    <>
      <SetPageTitle title="Calendario de Recepciones" />
      <ReceptionCalendarScreen initialDate={singleSearchParam(date)} initialBranchId={initialBranchId} />
    </>
  )
}
