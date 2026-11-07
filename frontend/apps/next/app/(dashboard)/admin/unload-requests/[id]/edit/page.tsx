import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { UnloadRequestForm } from '@/features/admin/unload-requests/UnloadRequestForm'

export const metadata: Metadata = { title: 'Editar solicitud de descargue' }

// Spec 009, US1 (T031). Guard `unload_requests.update` en el formulario; si la
// solicitud ya no está en Borrador, el formulario no se muestra (FR-018).
export default async function AdminEditUnloadRequestPage({
  params,
}: {
  params: Promise<{ id: string }>
}) {
  const { id } = await params

  return (
    <>
      <SetPageTitle title="Editar solicitud de descargue" />
      <UnloadRequestForm unloadRequestId={id} />
    </>
  )
}
