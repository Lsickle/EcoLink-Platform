import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { CarrierUnloadFollowUpScreen } from '@/features/admin/unload-receptions/CarrierUnloadFollowUpScreen'

// Spec 015 (T035, US4, FR-013, FR-014b): seguimiento de Logística del transportador.
export const metadata: Metadata = { title: 'Descargues por resolver' }

// Spec 017 (T016, aclaración 8): `?since=30d` desde la tarjeta de Inicio; solo
// se acepta ese valor (el backend responde 422 a cualquier otro).
export default async function AdminCarrierUnloadFollowUpPage({
  searchParams,
}: {
  searchParams: Promise<{ since?: string | string[] }>
}) {
  const { since } = await searchParams

  return (
    <>
      <SetPageTitle title="Descargues por resolver" />
      <CarrierUnloadFollowUpScreen initialSince={since === '30d' ? '30d' : undefined} />
    </>
  )
}
