'use client'

import type { ReactNode } from 'react'
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { RISK_LEVEL_CLASSES, RISK_LEVEL_LABELS } from 'app/features/admin/riskLevel'
import type { RiskLevel } from 'app/features/admin/types'

// Ayudas de las columnas "Nivel" y "Crítico" del listado de permisos (pedido
// del usuario, 2026-11-03), mismo patrón que `RoleRiskLevelInfo`.
//
// Todo sale del código real; si cambia allá, se actualiza aquí:
// - Nivel: `permissions.priority_level`, asignado código por código en
//   `PermissionSeeder::PRIORITY_LEVELS` (1-4, mostrado por
//   `permissionPriorityLevel()`). No hay pantalla para editarlo y ninguna
//   autorización lo consulta; la Matriz de Permisos toma el más alto del
//   módulo.
// - Crítico: `permissions.is_critical` (5 permisos en `PermissionSeeder`),
//   lo único que cuenta en el nivel de riesgo de un rol
//   (`RoleController::riskLevel()`). Independiente del nivel: p. ej.
//   `roles.assign` es crítico con nivel 3 (alto).
const LEVELS: { level: RiskLevel; rule: string }[] = [
  { level: 'bajo', rule: 'Consultar (permisos de lectura).' },
  { level: 'medio', rule: 'Crear, modificar, activar o inactivar, gestionar catálogos, firmar o cancelar.' },
  { level: 'alto', rule: 'Asignar roles o permisos y restablecer contraseñas.' },
  { level: 'critico', rule: 'Eliminar usuarios o roles.' },
]

// Se exportan aparte del tooltip para poder testear el contenido
// directamente: el popup vive en un portal y solo existe mientras está abierto.
export function PermissionLevelLegend() {
  return (
    <>
      <p className="text-xs font-semibold">Nivel del permiso, de menor a mayor impacto</p>
      <p className="mt-1 text-xs text-muted-foreground">
        Cada permiso trae su nivel fijo según lo que permite hacer; no se edita desde la aplicación.
      </p>

      <dl className="mt-2 flex flex-col gap-1">
        {LEVELS.map((item) => (
          <div key={item.level} className="flex items-center gap-2 text-xs text-muted-foreground">
            <dt className={`shrink-0 rounded-full px-2 py-0.5 font-semibold ${RISK_LEVEL_CLASSES[item.level]}`}>
              {RISK_LEVEL_LABELS[item.level]}
            </dt>
            <dd>{item.rule}</dd>
          </div>
        ))}
      </dl>

      <p className="mt-2 border-t border-border pt-2 text-xs text-muted-foreground">
        <span className="font-medium text-foreground">Alcance:</span> sirve para ver de un vistazo el impacto del
        permiso. No da ni quita acceso a nadie. En la Matriz de Permisos, el riesgo de cada módulo es el nivel más alto
        entre sus permisos.
      </p>

      <p className="mt-2 text-xs text-muted-foreground">
        No es lo mismo que la <span className="font-medium text-foreground">columna Crítico</span>: un permiso puede ser
        crítico y tener nivel alto.
      </p>
    </>
  )
}

export function PermissionCriticalLegend() {
  return (
    <>
      <p className="text-xs font-semibold">Permiso crítico</p>
      <p className="mt-1 text-xs text-muted-foreground">
        Marca los permisos de mayor impacto: eliminar usuarios o roles, asignar roles o permisos y restablecer
        contraseñas.
      </p>

      <p className="mt-2 border-t border-border pt-2 text-xs text-muted-foreground">
        <span className="font-medium text-foreground">Para qué sirve:</span> es lo único que cuenta para el nivel de
        riesgo de los roles. Cuantos más permisos críticos tiene un rol, más alto su riesgo.
      </p>

      <p className="mt-2 text-xs text-muted-foreground">
        <span className="font-medium text-foreground">Alcance:</span> es independiente del Nivel del permiso y solo
        sirve de alerta. No bloquea ninguna acción.
      </p>
    </>
  )
}

// Exportado para reutilizar el mismo "?" en otras pantallas (spec 005, US6).
export function InfoTooltip({ label, children }: { label: string; children: ReactNode }) {
  return (
    <Tooltip>
      <TooltipTrigger
        render={
          <button
            type="button"
            // Abre con hover Y con foco de teclado (Base UI), igual que
            // `WasteStatusFlowInfo`.
            aria-label={label}
            className="inline-flex size-4 items-center justify-center rounded-full bg-blue-500/15 text-[10px] font-bold text-blue-700 dark:text-blue-400"
          >
            ?
          </button>
        }
      />
      <TooltipContent side="bottom" className="block max-w-sm border border-border bg-popover p-3 text-popover-foreground">
        {children}
      </TooltipContent>
    </Tooltip>
  )
}

export function PermissionLevelInfo() {
  return (
    <InfoTooltip label="Ver qué significa el nivel del permiso">
      <PermissionLevelLegend />
    </InfoTooltip>
  )
}

export function PermissionCriticalInfo() {
  return (
    <InfoTooltip label="Ver qué significa que un permiso sea crítico">
      <PermissionCriticalLegend />
    </InfoTooltip>
  )
}
