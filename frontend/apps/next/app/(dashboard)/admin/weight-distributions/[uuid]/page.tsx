import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { WeightDistributionScreen } from '@/features/admin/weight-distributions/WeightDistributionScreen'

// Spec 020 (T020/T027, US1/US3): distribución de pesos de un descargue por
// generador/sede. Enlace del aviso por correo (contracts §8).
export const metadata: Metadata = { title: 'Distribución de pesos' }

export default async function AdminWeightDistributionPage({ params }: { params: Promise<{ uuid: string }> }) {
  const { uuid } = await params

  return (
    <>
      <SetPageTitle title="Distribución de pesos" />
      <WeightDistributionScreen uuid={uuid} />
    </>
  )
}
