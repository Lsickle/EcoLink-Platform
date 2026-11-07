import type { Metadata } from 'next'
import { SetPageTitle } from '@/components/page-title'
import { UnloadRequestForm } from '@/features/admin/unload-requests/UnloadRequestForm'

export const metadata: Metadata = { title: 'Nueva solicitud de descargue' }

// Spec 009, US1 (T031). El guard `unload_requests.create` lo aplica el
// formulario con `useRequireAuth`, igual que el resto de pantallas admin.
export default function AdminNewUnloadRequestPage() {
  return (
    <>
      <SetPageTitle title="Nueva solicitud de descargue" />
      <UnloadRequestForm />
    </>
  )
}
