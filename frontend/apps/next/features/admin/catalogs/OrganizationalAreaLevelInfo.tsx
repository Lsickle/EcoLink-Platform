'use client'

import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import type { OrganizationalAreaLevel } from 'app/features/admin/types'

// Ayuda de los niveles jerárquicos de un área (pedido del usuario,
// 2026-11-03): "Dirección/Gerencia/Coordinación" no se explicaban solos ni
// decían su alcance. Mismo patrón que `WasteStatusFlowInfo`.
//
// Ninguna spec define los niveles: las descripciones usan el sentido habitual
// de un organigrama y son ajustables. El ALCANCE sí sale del código real
// (`OrganizationalAreaController`): `level` es un enum fijo que no participa
// en permisos ni se compara con el nivel del área padre.
const LEVELS: { level: OrganizationalAreaLevel; hint: string }[] = [
  {
    level: 'Dirección',
    hint: 'Primer nivel del organigrama. Responde por un frente completo de la organización (por ejemplo, Dirección Operativa).',
  },
  {
    level: 'Gerencia',
    hint: 'Segundo nivel. Responde por un proceso o unidad dentro de una Dirección (por ejemplo, Gerencia de Logística).',
  },
  {
    level: 'Coordinación',
    hint: 'Tercer nivel. Organiza el trabajo diario de un equipo dentro de una Gerencia (por ejemplo, Coordinación de Recolección).',
  },
]

// Se exporta aparte del tooltip para poder testear el contenido directamente:
// el popup vive en un portal y solo existe mientras está abierto.
export function OrganizationalAreaLevelLegend() {
  return (
    <>
      <p className="text-xs font-semibold">Niveles jerárquicos, de mayor a menor</p>

      <dl className="mt-2 flex flex-col gap-1">
        {LEVELS.map((item) => (
          <div key={item.level} className="text-xs text-muted-foreground">
            <dt className="inline font-medium text-foreground">{item.level}</dt>
            <span aria-hidden="true">: </span>
            <dd className="inline">{item.hint}</dd>
          </div>
        ))}
      </dl>

      <p className="mt-2 border-t border-border pt-2 text-xs text-muted-foreground">
        <span className="font-medium text-foreground">Alcance:</span> el nivel solo ubica el área en el organigrama.
        No da ni quita permisos a las personas del área. De quién depende el área lo indica el{' '}
        <span className="font-medium text-foreground">área padre</span>, y el sistema no compara su nivel con el de
        esa área.
      </p>
    </>
  )
}

export function OrganizationalAreaLevelInfo() {
  return (
    <Tooltip>
      <TooltipTrigger
        render={
          <button
            type="button"
            // Abre con hover Y con foco de teclado (Base UI), igual que
            // `WasteStatusFlowInfo`.
            aria-label="Ver qué significa cada nivel"
            className="inline-flex size-4 items-center justify-center rounded-full bg-blue-500/15 text-[10px] font-bold text-blue-700 dark:text-blue-400"
          >
            ?
          </button>
        }
      />
      <TooltipContent side="bottom" className="block max-w-sm border border-border bg-popover p-3 text-popover-foreground">
        <OrganizationalAreaLevelLegend />
      </TooltipContent>
    </Tooltip>
  )
}
