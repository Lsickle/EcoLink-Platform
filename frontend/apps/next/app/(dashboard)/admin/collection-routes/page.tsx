import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { CollectionRouteBoardScreen } from '@/features/admin/collection-routes/CollectionRouteBoardScreen'

export const metadata: Metadata = { title: 'Planificador de recorridos' }

// Spec 012 (US2, research R10): `/admin/collection-routes?date=YYYY-MM-DD`.
// Spec 017 (T015, research R5): `&panel=pending` lleva al panel de pendientes.
export default async function AdminCollectionRoutesPage({
  searchParams,
}: {
  searchParams: Promise<{ date?: string | string[]; panel?: string | string[] }>
}) {
  const { date, panel } = await searchParams

  return (
    <>
      <SetPageTitle title="Planificador de recorridos" />
      <CollectionRouteBoardScreen
        initialDate={typeof date === 'string' ? date : undefined}
        initialPanel={panel === 'pending' ? 'pending' : undefined}
      />
    </>
  )
}
