import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { singleSearchParam } from '@/features/admin/listUrlFilters'
import { EvaluationRequestsPanel } from '@/features/admin/waste/EvaluationRequestsPanel'
import { TreatmentApprovalsListScreen } from '@/features/admin/waste/TreatmentApprovalsListScreen'

export const metadata: Metadata = { title: 'Evaluaciones de Residuos' }

// Spec 006 (research R7): la sección "Solicitudes de evaluación" va arriba,
// porque es el paso previo a una evaluación (aún sin tratamiento asignado).
// Spec 017 (T022, aclaración 6): `?awaiting=me` desde la tarjeta "Evaluaciones
// por responder" de Inicio; `?technical_status=` y `?perspective=owner` desde
// "Evaluaciones en espera" del Generador.
export default async function AdminTreatmentApprovalsPage({
  searchParams,
}: {
  searchParams: Promise<{ awaiting?: string | string[]; technical_status?: string | string[]; perspective?: string | string[] }>
}) {
  const { awaiting, technical_status: technicalStatus, perspective } = await searchParams
  return (
    <>
      <SetPageTitle title="Evaluaciones de Residuos" />
      <div className="flex flex-col gap-6">
        <EvaluationRequestsPanel />
        <TreatmentApprovalsListScreen
          initialAwaiting={awaiting === 'me' ? 'me' : undefined}
          initialTechnicalStatus={singleSearchParam(technicalStatus)}
          initialPerspective={perspective === 'owner' ? 'owner' : undefined}
        />
      </div>
    </>
  )
}
