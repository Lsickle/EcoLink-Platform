'use client'

import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { RISK_LEVEL_CLASSES, RISK_LEVEL_LABELS } from 'app/features/admin/riskLevel'
import type { RiskLevel } from 'app/features/admin/types'

// Ayuda del nivel de riesgo de un rol (pedido del usuario, 2026-11-03),
// mismo patrón que `RolePriorityLevelInfo`.
//
// Todo sale del código real: los umbrales son los de
// `RoleController::riskLevel()` (calculado en cada consulta, no guardado) y
// los permisos críticos son los `is_critical` de `PermissionSeeder` (borrar
// y asignar/restablecer credenciales). Si cambian allá, se actualizan aquí.
// El riesgo no bloquea nada: solo avisa (y en "crítico" el detalle pide
// asignar con precaución).
const THRESHOLDS: { level: RiskLevel; rule: string }[] = [
  { level: 'bajo', rule: 'Ningún permiso crítico.' },
  { level: 'medio', rule: '1 o 2 permisos críticos.' },
  { level: 'alto', rule: '3 o 4 permisos críticos.' },
  { level: 'critico', rule: '5 o más permisos críticos.' },
]

// Se exporta aparte del tooltip para poder testear el contenido directamente:
// el popup vive en un portal y solo existe mientras está abierto.
export function RoleRiskLevelLegend() {
  return (
    <>
      <p className="text-xs font-semibold">Cómo se calcula el nivel de riesgo</p>
      <p className="mt-1 text-xs text-muted-foreground">
        Según cuántos permisos críticos activos tiene el rol. Se recalcula solo cada vez que cambian sus permisos.
      </p>

      <dl className="mt-2 flex flex-col gap-1">
        {THRESHOLDS.map((item) => (
          <div key={item.level} className="flex items-center gap-2 text-xs text-muted-foreground">
            <dt className={`rounded-full px-2 py-0.5 font-semibold ${RISK_LEVEL_CLASSES[item.level]}`}>
              {RISK_LEVEL_LABELS[item.level]}
            </dt>
            <dd>{item.rule}</dd>
          </div>
        ))}
      </dl>

      <p className="mt-2 border-t border-border pt-2 text-xs text-muted-foreground">
        <span className="font-medium text-foreground">Permisos críticos:</span> los de mayor impacto, como borrar
        usuarios o roles, asignar roles o permisos y restablecer contraseñas.
      </p>

      <p className="mt-2 text-xs text-muted-foreground">
        <span className="font-medium text-foreground">Alcance:</span> es una alerta para asignar el rol con
        cuidado. No bloquea ninguna acción ni cambia lo que el rol puede hacer. Tampoco depende del nivel jerárquico
        del rol.
      </p>
    </>
  )
}

export function RoleRiskLevelInfo() {
  return (
    <Tooltip>
      <TooltipTrigger
        render={
          <button
            type="button"
            // Abre con hover Y con foco de teclado (Base UI), igual que
            // `WasteStatusFlowInfo`.
            aria-label="Ver cómo se calcula el nivel de riesgo"
            className="inline-flex size-4 items-center justify-center rounded-full bg-blue-500/15 text-[10px] font-bold text-blue-700 dark:text-blue-400"
          >
            ?
          </button>
        }
      />
      <TooltipContent side="bottom" className="block max-w-sm border border-border bg-popover p-3 text-popover-foreground">
        <RoleRiskLevelLegend />
      </TooltipContent>
    </Tooltip>
  )
}
