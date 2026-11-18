import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { singleSearchParam } from '@/features/admin/listUrlFilters'
import { UnloadRequestsListScreen } from '@/features/admin/unload-requests/UnloadRequestsListScreen'

export const metadata: Metadata = { title: 'Solicitudes de Descargue' }

// Spec 017 (T022, aclaración 6): `?awaiting=me` y `?status=` desde las tarjetas
// de Inicio. Solo `awaiting=me` tiene efecto; `status` acepta cualquier código.
// Aclaraciones 14–15: `?own=1` (solo las propias del Generador).
export default async function AdminUnloadRequestsPage({
  searchParams,
}: {
  searchParams: Promise<{ awaiting?: string | string[]; status?: string | string[]; own?: string | string[] }>
}) {
  const { awaiting, status, own } = await searchParams
  return (
    <>
      <SetPageTitle title="Solicitudes de Descargue" />
      <UnloadRequestsListScreen
        initialAwaiting={awaiting === 'me' ? 'me' : undefined}
        initialStatus={singleSearchParam(status)}
        initialOwn={own === '1'}
      />
    </>
  )
}
