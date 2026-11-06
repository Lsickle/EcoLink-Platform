import type { Metadata } from 'next'
import { notFound } from 'next/navigation'
import { SetPageTitle } from '@/components/page-title'
import { LinkedOrganizationsScreen } from '@/features/admin/linked-organizations/LinkedOrganizationsScreen'
import type { LinkedOrganizationCounterparty } from 'app/features/admin/types'

// Spec 007 (research R5): una sola ruta para las tres perspectivas de
// vínculos de una organización no-EcoLink.
const TITLES: Record<LinkedOrganizationCounterparty, string> = {
  gestores: 'Gestores',
  generadores: 'Generadores',
  subgestores: 'Subgestores',
}

function isCounterparty(value: string): value is LinkedOrganizationCounterparty {
  return Object.prototype.hasOwnProperty.call(TITLES, value)
}

type PageProps = { params: Promise<{ counterparty: string }> }

export async function generateMetadata({ params }: PageProps): Promise<Metadata> {
  const { counterparty } = await params
  return { title: isCounterparty(counterparty) ? TITLES[counterparty] : 'Vínculos' }
}

export default async function LinkedOrganizationsPage({ params }: PageProps) {
  const { counterparty } = await params
  if (!isCounterparty(counterparty)) notFound()

  return (
    <>
      <SetPageTitle title={TITLES[counterparty]} />
      <LinkedOrganizationsScreen counterparty={counterparty} />
    </>
  )
}
