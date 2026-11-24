import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { WeightDistributionsInboxScreen } from '@/features/admin/weight-distributions/WeightDistributionsInboxScreen'
import { distributionUrlTab } from '@/features/admin/weight-distributions/weightDistributionFormat'

// Spec 020 (T044, US4, FR-020): bandeja de distribución de pesos de descargue.
export const metadata: Metadata = { title: 'Distribución de pesos' }

// `?tab=`: una pestaña desconocida se ignora y la pantalla usa "Por distribuir".
export default async function AdminWeightDistributionsPage({
  searchParams,
}: {
  searchParams: Promise<{ tab?: string | string[] }>
}) {
  const { tab } = await searchParams

  return (
    <>
      <SetPageTitle title="Distribución de pesos" />
      <WeightDistributionsInboxScreen initialTab={distributionUrlTab(tab)} />
    </>
  )
}
