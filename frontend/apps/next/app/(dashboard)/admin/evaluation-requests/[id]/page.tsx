import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { EvaluationRequestDetailScreen } from '@/features/admin/waste/EvaluationRequestDetailScreen'

// Spec 006, US2: detalle de una solicitud de evaluación (el Gestor asigna tratamiento).
export const metadata: Metadata = { title: 'Solicitud de Evaluación' }

export default async function AdminEvaluationRequestDetailPage({
  params,
}: {
  params: Promise<{ id: string }>
}) {
  const { id } = await params

  return (
    <>
      <SetPageTitle title="Solicitud de Evaluación" />
      <EvaluationRequestDetailScreen evaluationRequestId={id} />
    </>
  )
}
