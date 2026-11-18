import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { LocationReviewScreen } from '@/features/admin/branch-geolocation/LocationReviewScreen'

export const metadata: Metadata = { title: 'Sedes por confirmar' }

// Spec 012b (US6-2, T114): sedes sin ubicación confirmada, propias y de clientes.
// Spec 017 (aclaración 25): `?scope=own|schedulable` desde las tarjetas de sedes
// de Inicio; sin parámetro, la pestaña se decide por permisos como antes.
export default async function AdminBranchLocationReviewPage({
  searchParams,
}: {
  searchParams: Promise<{ scope?: string | string[] }>
}) {
  const { scope } = await searchParams

  return (
    <>
      <SetPageTitle title="Sedes por confirmar" />
      <LocationReviewScreen initialScope={scope === 'own' || scope === 'schedulable' ? scope : undefined} />
    </>
  )
}
