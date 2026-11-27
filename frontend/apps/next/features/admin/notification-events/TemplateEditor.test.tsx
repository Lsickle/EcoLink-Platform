import { fireEvent, render, screen, within } from '@testing-library/react'
import { describe, expect, test, vi } from 'vitest'
import { TemplateEditor, templateEditorErrors } from './TemplateEditor'
import { eventDetail } from './notificationEventTestFixtures'

const { variables, limits } = eventDetail()

function renderEditor(props: Partial<Parameters<typeof TemplateEditor>[0]> = {}) {
  const onChange = vi.fn()
  render(
    <TemplateEditor
      title="Solicitud enviada"
      body="{request_number} de {generator_name}"
      onChange={onChange}
      variables={variables}
      limits={limits}
      {...props}
    />
  )
  return { onChange }
}

// Spec 023 (T011, US1 escenarios 1, 2 y 5, FR-005, FR-006).
describe('TemplateEditor', () => {
  test('spec 023 FR-005 título y cuerpo con contador de largo según limits', () => {
    renderEditor()

    expect(screen.getByLabelText(/^Título/)).toHaveValue('Solicitud enviada')
    expect(screen.getByLabelText(/^Cuerpo/)).toHaveValue('{request_number} de {generator_name}')
    expect(screen.getByText('17 / 200')).toBeInTheDocument()
    expect(screen.getByText('36 / 500')).toBeInTheDocument()
  })

  test('escribir llama onChange con el texto completo', () => {
    const { onChange } = renderEditor()

    fireEvent.change(screen.getByLabelText(/^Título/), { target: { value: 'Nuevo título' } })
    expect(onChange).toHaveBeenLastCalledWith({ title: 'Nuevo título', body: '{request_number} de {generator_name}' })

    fireEvent.change(screen.getByLabelText(/^Cuerpo/), { target: { value: 'Otro cuerpo' } })
    expect(onChange).toHaveBeenLastCalledWith({ title: 'Solicitud enviada', body: 'Otro cuerpo' })
  })

  test('spec 023 FR-005 vacío o más largo que el límite se marca como inválido', () => {
    renderEditor({ title: '   ', body: 'x'.repeat(501) })

    expect(screen.getByLabelText(/^Título/)).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText('El título es obligatorio.')).toBeInTheDocument()
    expect(screen.getByLabelText(/^Cuerpo/)).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText('El cuerpo supera los 500 caracteres.')).toBeInTheDocument()
  })

  test('spec 023 FR-006 una variable que el aviso no ofrece se indica cuál', () => {
    renderEditor({ title: 'Placa {placa}', body: '{request_number} {nota}' })

    expect(screen.getByText('Variables que este aviso no ofrece: {placa}.')).toBeInTheDocument()
    expect(screen.getByText('Variables que este aviso no ofrece: {nota}.')).toBeInTheDocument()
  })

  test('spec 023 FR-006 llaves sueltas se marcan', () => {
    renderEditor({ body: 'Hola {request_number' })

    expect(screen.getByText(/llaves sueltas/i)).toBeInTheDocument()
  })

  test('los errores del servidor por campo se muestran', () => {
    renderEditor({ serverErrors: { title: 'El título es demasiado largo.' } })

    expect(screen.getByText('El título es demasiado largo.')).toBeInTheDocument()
    expect(screen.getByLabelText(/^Título/)).toHaveAttribute('aria-invalid', 'true')
  })

  test('spec 023 FR-006 lista de variables con descripción y ejemplo', () => {
    renderEditor()

    const list = screen.getByRole('list', { name: 'Variables disponibles' })
    const items = within(list).getAllByRole('listitem')
    expect(items).toHaveLength(2)
    expect(items[0]).toHaveTextContent('{request_number}')
    expect(items[0]).toHaveTextContent('Número de la solicitud')
    expect(items[0]).toHaveTextContent('SR-23-ABC123')
  })

  test('insertar una variable la pone en la posición del cursor del último campo enfocado', () => {
    const { onChange } = renderEditor({ title: 'Hola mundo', body: 'Cuerpo' })

    const title = screen.getByLabelText(/^Título/) as HTMLInputElement
    fireEvent.focus(title)
    title.setSelectionRange(5, 5)
    fireEvent.click(screen.getByRole('button', { name: 'Insertar {request_number}' }))

    expect(onChange).toHaveBeenLastCalledWith({ title: 'Hola {request_number}mundo', body: 'Cuerpo' })
  })

  test('sin campo enfocado, inserta al final del cuerpo', () => {
    const { onChange } = renderEditor({ title: 'Hola', body: 'Cuerpo ' })

    fireEvent.click(screen.getByRole('button', { name: 'Insertar {generator_name}' }))

    expect(onChange).toHaveBeenLastCalledWith({ title: 'Hola', body: 'Cuerpo {generator_name}' })
  })

  test('reemplaza la selección del cuerpo', () => {
    const { onChange } = renderEditor({ title: 'Hola', body: 'De XXX' })

    const body = screen.getByLabelText(/^Cuerpo/) as HTMLTextAreaElement
    fireEvent.focus(body)
    body.setSelectionRange(3, 6)
    fireEvent.click(screen.getByRole('button', { name: 'Insertar {generator_name}' }))

    expect(onChange).toHaveBeenLastCalledWith({ title: 'Hola', body: 'De {generator_name}' })
  })

  test('deshabilitado: campos y botones de insertar no se pueden usar', () => {
    renderEditor({ disabled: true })

    expect(screen.getByLabelText(/^Título/)).toBeDisabled()
    expect(screen.getByLabelText(/^Cuerpo/)).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Insertar {request_number}' })).toBeDisabled()
  })

  test('templateEditorErrors resume los problemas por campo', () => {
    const names = variables.map((variable) => variable.name)
    expect(templateEditorErrors({ title: 'Ok', body: '{request_number}' }, names, limits)).toEqual({})
    expect(templateEditorErrors({ title: '', body: '{x}' }, names, limits)).toEqual({
      title: 'El título es obligatorio.',
      body: 'Variables que este aviso no ofrece: {x}.',
    })
  })

  test('spec 023 FR-005 ayuda fija: no se permiten direcciones web, correos ni dominios', () => {
    renderEditor()
    expect(screen.getByText('No se permiten direcciones web, correos ni dominios.')).toBeInTheDocument()
  })

  test('spec 023 FR-005 una dirección web en el texto se marca en el campo', () => {
    renderEditor({ body: 'Más en www.ejemplo.com' })

    expect(screen.getByLabelText(/^Cuerpo/)).toHaveAttribute('aria-invalid', 'true')
    expect(screen.getByText('El cuerpo no puede incluir direcciones web, correos ni dominios.')).toBeInTheDocument()
  })

  test('códigos y números con puntos no se marcan', () => {
    renderEditor({ title: 'CER-2026-000001 de 1.250 kg', body: 'Generador Andes S.A.S.' })

    expect(screen.getByLabelText(/^Título/)).not.toHaveAttribute('aria-invalid')
    expect(screen.getByLabelText(/^Cuerpo/)).not.toHaveAttribute('aria-invalid')
  })

  // Revisión de código 023: el backend cuenta puntos de código (mb_strlen), no unidades UTF-16.
  test('el contador y el límite cuentan emojis como un carácter', () => {
    renderEditor({ title: '🚛♻️ Ruta', body: '😀'.repeat(500) })

    // '🚛♻️ Ruta' = 🚛, ♻, U+FE0F, espacio, R, u, t, a = 8 puntos de código (value.length daría 9).
    expect(screen.getByText('8 / 200')).toBeInTheDocument()
    expect(screen.getByText('500 / 500')).toBeInTheDocument()
    expect(screen.getByLabelText(/^Cuerpo/)).not.toHaveAttribute('aria-invalid')
  })

  test('templateEditorErrors usa puntos de código para el límite', () => {
    expect(templateEditorErrors({ title: 'Ok', body: '😀'.repeat(500) }, [], limits)).toEqual({})
    expect(templateEditorErrors({ title: 'Ok', body: '😀'.repeat(501) }, [], limits)).toEqual({ body: 'El cuerpo supera los 500 caracteres.' })
  })
})
