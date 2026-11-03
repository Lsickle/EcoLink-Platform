'use client'

import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { priorityLevelOptions } from 'app/features/admin/schemas'

// Ayuda del nivel jerárquico de un rol (`roles.priority_level`, pedido del
// usuario 2026-11-03), mismo patrón que `OrganizationalAreaLevelInfo`.
//
// Ninguna spec define qué significa cada nivel (RoleSeeder: "sin escala de
// priority_level confirmada por el negocio"): las descripciones usan el
// sentido habitual de una jerarquía y son ajustables. El ALCANCE sí sale del
// código real: `priority_level` solo se valida, ordena y muestra; ninguna
// Policy ni middleware lo consulta. El riesgo del rol es otro dato, calculado
// en `RoleController` según los permisos críticos asignados.
const HINTS: Record<(typeof priorityLevelOptions)[number]['value'], string> = {
  1: 'Máxima responsabilidad: roles de dirección de la organización, como el Administrador.',
  2: 'Responde por un proceso o unidad completa.',
  3: 'Organiza el trabajo de un equipo o frente operativo.',
  4: 'Verifica y acompaña la ejecución del trabajo diario.',
  5: 'Ejecuta las tareas del día a día.',
}

// Se exporta aparte del tooltip para poder testear el contenido directamente:
// el popup vive en un portal y solo existe mientras está abierto.
export function RolePriorityLevelLegend() {
  return (
    <>
      <p className="text-xs font-semibold">Nivel jerárquico del rol, de mayor (1) a menor (5)</p>

      <dl className="mt-2 flex flex-col gap-1">
        {priorityLevelOptions.map((option) => (
          <div key={option.value} className="text-xs text-muted-foreground">
            <dt className="inline font-medium text-foreground">{`${option.value}. ${option.label}`}</dt>
            <span aria-hidden="true">: </span>
            <dd className="inline">{HINTS[option.value]}</dd>
          </div>
        ))}
      </dl>

      <p className="mt-2 border-t border-border pt-2 text-xs text-muted-foreground">
        <span className="font-medium text-foreground">Alcance:</span> el nivel solo clasifica y ordena los roles.
        No da ni quita permisos: lo que puede hacer un usuario lo deciden únicamente los permisos asignados a su rol.
        Tampoco limita quién puede asignar o editar el rol.
      </p>

      <p className="mt-2 text-xs text-muted-foreground">
        No es lo mismo que el <span className="font-medium text-foreground">Nivel de Riesgo</span>, que se calcula
        según cuántos permisos críticos tiene el rol. Y no está ligado al nivel de las áreas organizacionales, aunque
        compartan nombres.
      </p>
    </>
  )
}

export function RolePriorityLevelInfo() {
  return (
    <Tooltip>
      <TooltipTrigger
        render={
          <button
            type="button"
            // Abre con hover Y con foco de teclado (Base UI), igual que
            // `WasteStatusFlowInfo`.
            aria-label="Ver qué significa el nivel del rol"
            className="inline-flex size-4 items-center justify-center rounded-full bg-blue-500/15 text-[10px] font-bold text-blue-700 dark:text-blue-400"
          >
            ?
          </button>
        }
      />
      <TooltipContent side="bottom" className="block max-w-sm border border-border bg-popover p-3 text-popover-foreground">
        <RolePriorityLevelLegend />
      </TooltipContent>
    </Tooltip>
  )
}
