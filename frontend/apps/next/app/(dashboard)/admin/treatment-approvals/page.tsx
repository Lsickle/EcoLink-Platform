import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { EvaluationRequestsPanel } from '@/features/admin/waste/EvaluationRequestsPanel'
import { TreatmentApprovalsListScreen } from '@/features/admin/waste/TreatmentApprovalsListScreen'

export const metadata: Metadata = { title: 'Evaluaciones de Tratamiento' }

// Spec 006 (research R7): la sección "Solicitudes de evaluación" va arriba,
// porque es el paso previo a una evaluación (aún sin tratamiento asignado).
export default function AdminTreatmentApprovalsPage() {
  return (
    <>
      <SetPageTitle title="Evaluaciones de Tratamiento" />
      <div className="flex flex-col gap-6">
        <EvaluationRequestsPanel />
        <TreatmentApprovalsListScreen />
      </div>
    </>
  )
}
