import type { ReactNode } from 'react'
import { AccordionTrigger } from '@/components/ui/accordion'
import { Label } from '@/components/ui/label'

// Piezas comunes de los formularios organizados en secciones (decisión del
// usuario, 2026-11-02): obligatorios a la vista y lo opcional en un acordeón
// cuyas franjas resumen su contenido. Las usan las secciones de Organización
// (OrganizationAdditionalSections.tsx) y de Sucursal (BranchFormSections.tsx).

export function isoDate(date: Date): string {
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${date.getFullYear()}-${month}-${day}`
}

export function displayDate(iso: string): string {
  const [year, month, day] = iso.slice(0, 10).split('-')
  return `${day}/${month}/${year}`
}

/** Resumen de una sección para su franja del acordeón; "Sin datos" si está vacía. */
export function sectionSummary(parts: (string | null | false | undefined)[]): string {
  const text = parts.filter(Boolean).join(' · ')
  return text || 'Sin datos'
}

export function SectionTrigger({ title, description }: { title: string; description: string }) {
  return (
    <AccordionTrigger>
      <span className="flex flex-col gap-0.5">
        <span>{title}</span>
        <span className="text-xs font-normal text-muted-foreground">{description}</span>
      </span>
    </AccordionTrigger>
  )
}

export function OptionalLabel({ htmlFor, children }: { htmlFor: string; children: ReactNode }) {
  return (
    <Label htmlFor={htmlFor}>
      {children} <span className="text-muted-foreground">(opcional)</span>
    </Label>
  )
}

export function FieldError({ message }: { message?: string }) {
  if (!message) return null
  return (
    <p className="text-xs text-destructive" role="alert">
      {message}
    </p>
  )
}

export const textareaClassName =
  'min-h-20 rounded-lg border border-input bg-transparent px-2.5 py-1.5 text-sm outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50'
