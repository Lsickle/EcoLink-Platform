import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { singleSearchParam } from '@/features/admin/listUrlFilters'
import { ServiceRequestsListScreen } from '@/features/admin/service-requests/ServiceRequestsListScreen'

export const metadata: Metadata = { title: 'Solicitudes de Cargue' }

// Spec 017 (T022, aclaración 6): `?awaiting=me` y `?status=` desde las tarjetas
// de Inicio. Solo `awaiting=me` tiene efecto; `status` acepta cualquier código.
// Aclaraciones 14–15: `?own=1` (solo las propias del Generador).
export default async function AdminServiceRequestsPage({
  searchParams,
}: {
  searchParams: Promise<{ awaiting?: string | string[]; status?: string | string[]; own?: string | string[] }>
}) {
  const { awaiting, status, own } = await searchParams
  return (
    <>
      <SetPageTitle title="Solicitudes de Cargue" />
      <ServiceRequestsListScreen
        initialAwaiting={awaiting === 'me' ? 'me' : undefined}
        initialStatus={singleSearchParam(status)}
        initialOwn={own === '1'}
      />
    </>
  )
}
