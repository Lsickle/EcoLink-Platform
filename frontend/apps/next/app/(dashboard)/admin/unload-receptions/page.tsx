import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { UnloadReceptionsListScreen } from '@/features/admin/unload-receptions/UnloadReceptionsListScreen'
import { unloadReceptionUrlStatus } from '@/features/admin/unload-receptions/receptionUrlStatus'

// Spec 015 (T032, US2): recepciones de la planta que opera en EcoLink.
export const metadata: Metadata = { title: 'Recepciones por registrar' }

// Spec 017 (T025, research R5): `?status=` desde "Recepciones por registrar";
// solo los estados del filtro, cualquier otro se ignora.
export default async function AdminUnloadReceptionsPage({
  searchParams,
}: {
  searchParams: Promise<{ status?: string | string[] }>
}) {
  const { status } = await searchParams

  return (
    <>
      <SetPageTitle title="Recepciones por registrar" />
      <UnloadReceptionsListScreen initialStatus={unloadReceptionUrlStatus(status)} />
    </>
  )
}
