'use client'

import { useId, useRef } from 'react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { cn } from '@/lib/utils'
import {
  FORBIDDEN_CONTROL_MESSAGE,
  FORBIDDEN_LINK_MESSAGE,
  forbiddenTextReason,
  templateTextIssues,
  type NotificationTemplateVariable,
  type NotificationText,
} from 'app/features/admin/notificationEventsTypes'

type Field = keyof NotificationText

const FIELD_LABEL: Record<Field, { name: string; article: string }> = {
  title: { name: 'título', article: 'El' },
  body: { name: 'cuerpo', article: 'El' },
}

/** Largo en puntos de código, como el backend (`mb_strlen`): un emoji cuenta 1. */
export function charCount(value: string): number {
  return Array.from(value).length
}

export type TemplateEditorErrors = Partial<Record<Field, string>>

/** Spec 023 FR-005/FR-006: primer problema de cada campo (vacío, largo, variables, llaves). */
export function templateEditorErrors(
  text: NotificationText,
  variableNames: readonly string[],
  limits: NotificationTemplateLimits
): TemplateEditorErrors {
  const errors: TemplateEditorErrors = {}
  for (const field of ['title', 'body'] as const) {
    const value = text[field]
    const { article, name } = FIELD_LABEL[field]
    if (value.trim() === '') {
      errors[field] = `${article} ${name} es obligatorio.`
      continue
    }
    if (charCount(value) > limits[field]) {
      errors[field] = `${article} ${name} supera los ${limits[field]} caracteres.`
      continue
    }
    const issues = templateTextIssues(value, variableNames)
    if (issues.unknown.length > 0) {
      errors[field] = `Variables que este aviso no ofrece: ${issues.unknown.map((variable) => `{${variable}}`).join(', ')}.`
      continue
    }
    if (issues.malformed) {
      errors[field] = 'Hay llaves sueltas o vacías: las variables se escriben {asi}, con su nombre entre llaves.'
      continue
    }
    // Revisión de seguridad (contracts §3–§5, reglas de texto): aviso local; el servidor decide.
    const forbidden = forbiddenTextReason(value)
    if (forbidden === FORBIDDEN_LINK_MESSAGE) errors[field] = `${article} ${name} no puede incluir direcciones web, correos ni dominios.`
    else if (forbidden === FORBIDDEN_CONTROL_MESSAGE) errors[field] = `${article} ${name} tiene caracteres de control o de dirección no permitidos.`
  }
  return errors
}

type NotificationTemplateLimits = { title: number; body: number }

type TemplateEditorProps = {
  title: string
  body: string
  onChange: (text: NotificationText) => void
  variables: NotificationTemplateVariable[]
  limits: NotificationTemplateLimits
  disabled?: boolean
  /** Errores por campo del 422 del servidor (`errors.title`, `errors.body`). */
  serverErrors?: TemplateEditorErrors
}

/**
 * Spec 023 (T011, US1, FR-005, FR-006): título y cuerpo de la notificación en
 * la bandeja, en texto plano, con contador de largo (`limits`), validación
 * local de `{variables}` y la lista de variables del aviso (descripción y
 * ejemplo). "Insertar" pone `{nombre}` donde estaba el cursor del último
 * campo enfocado (por defecto, al final del cuerpo) y reemplaza la selección.
 */
export function TemplateEditor({ title, body, onChange, variables, limits, disabled = false, serverErrors = {} }: TemplateEditorProps) {
  const id = useId()
  const titleRef = useRef<HTMLInputElement>(null)
  const bodyRef = useRef<HTMLTextAreaElement>(null)
  const lastField = useRef<Field>('body')
  const text: NotificationText = { title, body }
  const localErrors = templateEditorErrors(
    text,
    variables.map((variable) => variable.name),
    limits
  )

  function insert(name: string) {
    const field = lastField.current
    const element = field === 'title' ? titleRef.current : bodyRef.current
    const current = text[field]
    const token = `{${name}}`
    const focused = element !== null && element.dataset.touched === 'true'
    const start = focused ? (element.selectionStart ?? current.length) : current.length
    const end = focused ? (element.selectionEnd ?? start) : current.length
    const next = current.slice(0, start) + token + current.slice(end)
    onChange({ ...text, [field]: next })
    const caret = start + token.length
    // Devuelve el foco al campo con el cursor tras la variable insertada.
    requestAnimationFrame(() => {
      if (!element) return
      element.focus()
      element.setSelectionRange(caret, caret)
    })
  }

  function markFocus(field: Field) {
    lastField.current = field
    const element = field === 'title' ? titleRef.current : bodyRef.current
    if (element) element.dataset.touched = 'true'
  }

  function fieldBlock(field: Field) {
    const value = text[field]
    const error = serverErrors[field] ?? localErrors[field]
    const inputId = `${id}-${field}`
    const counterId = `${inputId}-counter`
    const errorId = `${inputId}-error`
    const count = charCount(value)
    const over = count > limits[field]
    const common = {
      id: inputId,
      value,
      disabled,
      required: true,
      'aria-invalid': error ? true : undefined,
      'aria-describedby': error ? `${counterId} ${errorId}` : counterId,
      onFocus: () => markFocus(field),
    }
    return (
      <div className="flex flex-col gap-1.5">
        <div className="flex items-baseline justify-between gap-2">
          <Label htmlFor={inputId} required>
            {field === 'title' ? 'Título' : 'Cuerpo'}
          </Label>
          <span id={counterId} className={cn('text-xs tabular-nums', over ? 'font-medium text-destructive' : 'text-muted-foreground')}>
            {`${count} / ${limits[field]}`}
          </span>
        </div>
        {field === 'title' ? (
          <Input ref={titleRef} {...common} onChange={(event) => onChange({ ...text, title: event.target.value })} />
        ) : (
          <Textarea ref={bodyRef} rows={4} {...common} onChange={(event) => onChange({ ...text, body: event.target.value })} />
        )}
        {error && (
          <p id={errorId} className="text-sm text-destructive">
            {error}
          </p>
        )}
      </div>
    )
  }

  return (
    <div className="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(16rem,22rem)]">
      <div className="flex flex-col gap-4">
        {fieldBlock('title')}
        {fieldBlock('body')}
        <div className="flex flex-col gap-0.5 text-xs text-muted-foreground">
          <p>Texto plano. Las variables se escriben entre llaves y se reemplazan al enviar el aviso.</p>
          <p>{FORBIDDEN_LINK_MESSAGE}</p>
        </div>
      </div>
      <div className="flex flex-col gap-2">
        <h3 id={`${id}-variables`} className="text-sm font-medium">
          Variables disponibles
        </h3>
        {variables.length === 0 ? (
          <p className="text-sm text-muted-foreground">Este aviso no ofrece variables.</p>
        ) : (
          <ul aria-labelledby={`${id}-variables`} className="divide-y rounded-lg border">
            {variables.map((variable) => (
              <li key={variable.name} className="flex items-start justify-between gap-2 px-3 py-2">
                <div className="flex min-w-0 flex-col gap-0.5">
                  <code className="text-xs font-medium break-all">{`{${variable.name}}`}</code>
                  <span className="text-sm">{variable.description}</span>
                  <span className="text-xs text-muted-foreground">
                    Ejemplo: <span className="break-words">{variable.example}</span>
                  </span>
                </div>
                <Button
                  type="button"
                  variant="outline"
                  size="xs"
                  disabled={disabled}
                  aria-label={`Insertar {${variable.name}}`}
                  // Evita que el botón robe el foco antes de leer la posición del cursor.
                  onMouseDown={(event) => event.preventDefault()}
                  onClick={() => insert(variable.name)}
                >
                  Insertar
                </Button>
              </li>
            ))}
          </ul>
        )}
      </div>
    </div>
  )
}
