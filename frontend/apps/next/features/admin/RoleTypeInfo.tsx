'use client'

import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'

// Ayuda de la columna "Tipo" del listado de roles (pedido del usuario,
// 2026-11-03), mismo patrón que `RolePriorityLevelInfo`.
//
// Todo sale del código real; si cambia allá, se actualiza aquí:
// - Sistema: `RoleSeeder` (is_system, is_editable=false, global:
//   `tenant_organization_id` NULL). `RoleController::update/destroy/
//   activate/deactivate` lo rechazan; `PermissionController::assignToRole/
//   revokeFromRole` solo lo permiten a platform staff.
// - Personalizado: `RoleController::store()` (is_system=false,
//   is_editable=true, `tenant_organization_id` del actor). `destroy()` exige
//   que no tenga usuarios activos.
const TYPES: { type: string; rules: string }[] = [
  {
    type: 'Sistema',
    rules:
      'Viene definido por EcoLink y está disponible para todas las organizaciones. No se puede modificar, activar o inactivar ni eliminar. Sus permisos solo los cambia el equipo de EcoLink. Sí se puede asignar a usuarios.',
  },
  {
    type: 'Personalizado',
    rules:
      'Lo crea una organización con el asistente "Crear Rol". Solo la ve la organización que lo creó. Se puede modificar, activar o inactivar y cambiar sus permisos, y eliminar si no tiene usuarios activos.',
  },
]

// Se exporta aparte del tooltip para poder testear el contenido directamente:
// el popup vive en un portal y solo existe mientras está abierto.
export function RoleTypeLegend() {
  return (
    <>
      <p className="text-xs font-semibold">Tipos de rol</p>

      <dl className="mt-2 flex flex-col gap-2">
        {TYPES.map((item) => (
          <div key={item.type} className="flex flex-col gap-0.5 text-xs text-muted-foreground">
            <dt className="font-medium text-foreground">{item.type}</dt>
            <dd>{item.rules}</dd>
          </div>
        ))}
      </dl>
    </>
  )
}

export function RoleTypeInfo() {
  return (
    <Tooltip>
      <TooltipTrigger
        render={
          <button
            type="button"
            // Abre con hover Y con foco de teclado (Base UI), igual que
            // `WasteStatusFlowInfo`.
            aria-label="Ver la diferencia entre roles de sistema y personalizados"
            className="inline-flex size-4 items-center justify-center rounded-full bg-blue-500/15 text-[10px] font-bold text-blue-700 dark:text-blue-400"
          >
            ?
          </button>
        }
      />
      <TooltipContent side="bottom" className="block max-w-sm border border-border bg-popover p-3 text-popover-foreground">
        <RoleTypeLegend />
      </TooltipContent>
    </Tooltip>
  )
}
