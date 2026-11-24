'use client'

import { useRouter } from 'next/navigation'
import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { requestWeightDistribution, weightDistributionRejectionOf } from 'app/features/admin/weightDistributionApi'
import { NOT_READY_MESSAGE } from './weightDistributionFormat'

/**
 * Spec 020 (T044/T045, FR-024, Clarification 20, contracts §1b): "Solicitar
 * distribución" para un descargue con base y sin distribución preparada. Es
 * idempotente en el servidor; al terminar abre la matriz. 422 `NOT_READY`:
 * aviso, sin navegar. Solo se monta si el backend dijo que el actor puede
 * (`can_manage` en la bandeja, `can_request` en §7).
 */
export function RequestWeightDistributionButton({ receptionUuid, size = 'sm' }: { receptionUuid: string; size?: 'sm' | 'default' }) {
  const router = useRouter()
  const [isWorking, setIsWorking] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function request() {
    setIsWorking(true)
    setError(null)
    try {
      const distribution = await requestWeightDistribution(receptionUuid)
      router.push(`/admin/weight-distributions/${encodeURIComponent(distribution.uuid)}`)
    } catch (caught) {
      const rejection = weightDistributionRejectionOf(caught)
      setError(
        rejection?.code === 'NOT_READY'
          ? NOT_READY_MESSAGE
          : (rejection?.message ?? (caught instanceof Error ? caught.message : 'No se pudo solicitar la distribución.'))
      )
      setIsWorking(false)
    }
  }

  return (
    <span className="inline-flex flex-col items-start gap-1">
      <Button type="button" variant="outline" size={size} disabled={isWorking} onClick={() => void request()}>
        {isWorking ? 'Solicitando…' : 'Solicitar distribución'}
      </Button>
      {error && (
        <span className="max-w-xs text-xs whitespace-normal text-destructive" role="alert">
          {error}
        </span>
      )}
    </span>
  )
}
