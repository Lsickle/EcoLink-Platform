'use client'

import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'

// Ayuda del encabezado "Tratamiento" del listado de preaprobados (pedido del
// usuario, 2026-11-03), mismo patrón que `RoleRiskLevelInfo`.
//
// Todo sale del código real; si cambia allá, se actualiza aquí:
// - `PreapprovedWasteController::store()`: el tratamiento de sede debe ser de
//   la misma organización (RN-191) y la evaluación nace aprobada técnicamente;
//   el eje comercial no se auto-aprueba (se resuelve fuera de la plataforma).
// - `WasteTreatmentApprovalController::preapprovedMatches()`: se sugiere a un
//   residuo que comparte al menos una corriente Y/A o un código UN.
// - `usePreapprovedMatch()` + `WasteController::submit()` (spec 004,
//   FR-017b/FR-017c): el residuo hereda la aprobación técnica del preaprobado
//   y queda Clasificado (al declarar si estaba en Borrador, en el momento si ya
//   estaba declarado). Falta la aprobación final; el Gestor no confirma nada.
const CONDITIONS: { title: string; text: string }[] = [
  {
    title: 'Sede',
    text: 'Es un tratamiento de una sede de la misma organización Gestor que ofrece el residuo preaprobado.',
  },
  {
    title: 'Aprobación',
    text: 'Queda aprobado técnicamente desde que se crea el residuo preaprobado. Lo comercial se acuerda fuera de la plataforma.',
  },
  {
    title: 'Cuándo se sugiere',
    text: 'Se le propone a un Generador cuando su residuo comparte al menos una corriente Y/A o un código UN con este residuo preaprobado.',
  },
  {
    title: 'Al usarlo',
    text: 'El residuo del Generador hereda la aprobación técnica de este tratamiento (al declararlo, o en el momento si ya estaba declarado) y queda Clasificado. Falta la aprobación final.',
  },
]

// Se exporta aparte del tooltip para poder testear el contenido directamente:
// el popup vive en un portal y solo existe mientras está abierto.
export function PreapprovedTreatmentLegend() {
  return (
    <>
      <p className="text-xs font-semibold">Condiciones de un tratamiento preaprobado</p>
      <dl className="mt-2 flex flex-col gap-2">
        {CONDITIONS.map((item) => (
          <div key={item.title} className="flex flex-col gap-0.5 text-xs text-muted-foreground">
            <dt className="font-medium text-foreground">{item.title}</dt>
            <dd>{item.text}</dd>
          </div>
        ))}
      </dl>
    </>
  )
}

export function PreapprovedTreatmentInfo() {
  return (
    <Tooltip>
      <TooltipTrigger
        render={
          <button
            type="button"
            // Abre con hover Y con foco de teclado (Base UI), igual que
            // `WasteStatusFlowInfo`.
            aria-label="Ver las condiciones de un tratamiento preaprobado"
            className="inline-flex size-4 items-center justify-center rounded-full bg-blue-500/15 text-[10px] font-bold text-blue-700 dark:text-blue-400"
          >
            ?
          </button>
        }
      />
      <TooltipContent side="bottom" className="block max-w-sm border border-border bg-popover p-3 text-popover-foreground">
        <PreapprovedTreatmentLegend />
      </TooltipContent>
    </Tooltip>
  )
}
