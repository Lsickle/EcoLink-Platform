"use client"

import * as React from "react"

import { cn } from "@/lib/utils"

/**
 * `required` pinta un `*` rojo tras el texto (convención de formularios,
 * decisión del usuario 2026-11-03: obligatorios con `*`, opcionales sin
 * marca). El `*` sale de CSS (`[data-required]::after` en globals.css) para
 * no alterar el texto ni el nombre accesible de la etiqueta; a los lectores
 * de pantalla lo obligatorio les llega por `required`/`aria-required` del
 * control, que debe ir junto con esta marca.
 */
function Label({
  className,
  required,
  ...props
}: React.ComponentProps<"label"> & { required?: boolean }) {
  return (
    <label
      data-slot="label"
      data-required={required || undefined}
      className={cn(
        "flex items-center gap-2 text-sm leading-none font-medium select-none group-data-[disabled=true]:pointer-events-none group-data-[disabled=true]:opacity-50 peer-disabled:cursor-not-allowed peer-disabled:opacity-50",
        className
      )}
      {...props}
    />
  )
}

export { Label }
