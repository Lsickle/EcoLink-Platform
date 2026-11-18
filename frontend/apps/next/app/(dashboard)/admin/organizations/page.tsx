import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { OrganizationsListScreen } from '@/features/admin/OrganizationsListScreen'

export const metadata: Metadata = { title: 'Organizaciones' }

// Spec 017 (T031, research R5): `?status=PRO&active=0` desde la tarjeta
// "Organizaciones por revisar" de Inicio. Solo `active=0` tiene efecto
// (contracts/api.md); los valores repetidos se ignoran.
export default async function AdminOrganizationsPage({
  searchParams,
}: {
  searchParams: Promise<{ status?: string | string[]; active?: string | string[] }>
}) {
  const { status, active } = await searchParams

  return (
    <>
      <SetPageTitle title="Organizaciones" />
      <OrganizationsListScreen initialStatus={typeof status === 'string' && status !== '' ? status : undefined} initialInactiveOnly={active === '0'} />
    </>
  )
}
