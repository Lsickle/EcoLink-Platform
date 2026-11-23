import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { ConciliationsInboxScreen } from '@/features/admin/conciliations/ConciliationsInboxScreen'
import { conciliationUrlTab } from '@/features/admin/conciliations/conciliationFormat'

// Spec 019 (T025, US2, FR-020, research R11): bandeja de conciliación de pesos.
export const metadata: Metadata = { title: 'Conciliación de pesos' }

// `?tab=` desde la tarjeta "Conciliaciones de peso" de Inicio (R9); una
// pestaña desconocida se ignora y la pantalla usa la de por defecto.
export default async function AdminConciliationsPage({
  searchParams,
}: {
  searchParams: Promise<{ tab?: string | string[] }>
}) {
  const { tab } = await searchParams

  return (
    <>
      <SetPageTitle title="Conciliación de pesos" />
      <ConciliationsInboxScreen initialTab={conciliationUrlTab(tab)} />
    </>
  )
}
