'use client'

import { useEffect, type ReactNode } from 'react'
import { useRouter } from 'next/navigation'
import { EcoLinkSpinner } from '@/components/ecolink-spinner'
import { legacyLinkListRedirect, type LegacyLinkList } from '@/config/sidebar-visibility'
import { useRequireAuth } from 'app/provider/auth'

/**
 * Decisión del usuario (post spec 007, commit 5a2056a): las tres listas
 * completas de vínculos son solo para el personal de EcoLink. Un no-staff es
 * redirigido a la entrada equivalente de su perspectiva (ver
 * `legacyLinkListRedirect`). Mientras se resuelve la sesión, o mientras
 * redirige, solo se ve el estado de carga: la lista nunca se monta para un
 * no-staff, así que tampoco pide datos ni parpadean sus botones.
 *
 * Solo es navegación; el aislamiento entre organizaciones lo siguen poniendo
 * los endpoints (research R2).
 */
export function StaffOnlyLinkListGate({ list, children }: { list: LegacyLinkList; children: ReactNode }) {
  // Sin permiso: el de la lista lo sigue exigiendo la propia pantalla.
  const { user, isAuthorized } = useRequireAuth()
  const router = useRouter()
  const isPlatformStaff = Boolean(user?.is_platform_staff)
  const redirectTo =
    isAuthorized && !isPlatformStaff ? legacyLinkListRedirect(list, user?.organization_business_roles ?? []) : null

  useEffect(() => {
    if (redirectTo) router.replace(redirectTo)
  }, [redirectTo, router])

  if (!isAuthorized || !isPlatformStaff) return <EcoLinkSpinner />
  return <>{children}</>
}
