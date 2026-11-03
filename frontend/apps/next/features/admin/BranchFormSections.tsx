'use client'

import { Accordion, AccordionContent, AccordionItem } from '@/components/ui/accordion'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { AdminCountry, AdminDepartment, AdminLocality, AdminMunicipality } from 'app/features/admin/api'
import { displayDate, FieldError, SectionTrigger, sectionSummary, textareaClassName } from './formSections'

// Secciones del formulario de Sucursal, COMPARTIDAS por la creación
// (CreateBranchForm.tsx) y la edición del detalle (BranchDetailScreen.tsx) --
// mismos principios que Organizaciones (decisión del usuario, 2026-11-02): a
// la vista lo obligatorio ("Datos básicos" y "Ubicación"), lo opcional en un
// acordeón cuyas franjas resumen su contenido. Un solo lugar por campo: antes
// cada pantalla repetía los suyos.

// ---- Ubicación (obligatoria: país, departamento, municipio, localidad si el
// municipio tiene, y dirección -- decisión del usuario, 2026-11-02) ----

export type BranchLocationValues = {
  countryId: number | null
  departmentId: number | null
  municipalityId: number | null
  localityId: number | null
  address: string
}

export type BranchLocationErrors = Partial<Record<keyof BranchLocationValues, string>>

// Punto 8 del lote de correcciones -- reordenamiento CLIENT-SIDE (no toca el
// orden alfabético que devuelve `DepartmentController::index()`, ese endpoint
// lo reutiliza también el catálogo de Departamentos): "BOGOTÁ D.C." primero,
// "CUNDINAMARCA" segundo, el resto en el orden ya devuelto por el backend.
export function sortDepartmentsBogotaFirst(departments: AdminDepartment[]): AdminDepartment[] {
  const priority = (name: string) => {
    if (name === 'BOGOTÁ D.C.') return 0
    if (name === 'CUNDINAMARCA') return 1
    return 2
  }
  return [...departments].sort((a, b) => priority(a.name) - priority(b.name))
}

/** Errores de la ubicación obligatoria, con los mismos mensajes que `createBranchSchema`. */
export function branchLocationErrors(values: BranchLocationValues, localities: AdminLocality[]): BranchLocationErrors {
  const errors: BranchLocationErrors = {}
  if (!values.countryId) errors.countryId = 'Selecciona un país.'
  if (!values.departmentId) errors.departmentId = 'Selecciona un departamento.'
  if (!values.municipalityId) errors.municipalityId = 'Selecciona un municipio.'
  if (localities.length > 0 && !values.localityId) errors.localityId = 'Selecciona una localidad.'
  if (!values.address.trim()) errors.address = 'Ingresa una dirección.'
  return errors
}

export function BranchLocationFields({
  values,
  onChange,
  errors = {},
  countries,
  departments,
  municipalities,
  localities,
}: {
  values: BranchLocationValues
  onChange: (patch: Partial<BranchLocationValues>) => void
  errors?: BranchLocationErrors
  countries: AdminCountry[]
  departments: AdminDepartment[]
  municipalities: AdminMunicipality[]
  localities: AdminLocality[]
}) {
  const sortedDepartments = sortDepartmentsBogotaFirst(departments)

  return (
    <div className="flex flex-col gap-4">
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="countryId" required>País</Label>
          <Select
            items={countries.map((c) => ({ value: String(c.id), label: c.name }))}
            value={values.countryId !== null ? String(values.countryId) : null}
            // Cambiar un nivel vacía los de abajo: no pueden quedar de otro padre.
            onValueChange={(value) =>
              onChange({ countryId: value !== null ? Number(value) : null, departmentId: null, municipalityId: null, localityId: null })
            }
          >
            <SelectTrigger id="countryId" aria-required="true" aria-invalid={Boolean(errors.countryId)}>
              <SelectValue placeholder="Selecciona un país" />
            </SelectTrigger>
            <SelectContent>
              {countries.map((country) => (
                <SelectItem key={country.id} value={String(country.id)}>
                  {country.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <FieldError message={errors.countryId} />
        </div>
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="departmentId" required>Departamento</Label>
          <Select
            items={sortedDepartments.map((d) => ({ value: String(d.id), label: d.name }))}
            value={values.departmentId !== null ? String(values.departmentId) : null}
            disabled={!values.countryId}
            onValueChange={(value) =>
              onChange({ departmentId: value !== null ? Number(value) : null, municipalityId: null, localityId: null })
            }
          >
            <SelectTrigger id="departmentId" aria-required="true" aria-invalid={Boolean(errors.departmentId)}>
              <SelectValue placeholder={values.countryId ? 'Selecciona un departamento' : 'Elige un país'} />
            </SelectTrigger>
            <SelectContent>
              {sortedDepartments.map((department) => (
                <SelectItem key={department.id} value={String(department.id)}>
                  {department.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <FieldError message={errors.departmentId} />
        </div>
      </div>
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <div className="flex flex-col gap-1.5">
          <Label htmlFor="municipalityId" required>Municipio</Label>
          <Select
            items={municipalities.map((m) => ({ value: String(m.id), label: m.name }))}
            value={values.municipalityId !== null ? String(values.municipalityId) : null}
            disabled={!values.departmentId}
            onValueChange={(value) => onChange({ municipalityId: value !== null ? Number(value) : null, localityId: null })}
          >
            <SelectTrigger id="municipalityId" aria-required="true" aria-invalid={Boolean(errors.municipalityId)}>
              <SelectValue placeholder={values.departmentId ? 'Selecciona un municipio' : 'Elige un departamento'} />
            </SelectTrigger>
            <SelectContent>
              {municipalities.map((municipality) => (
                <SelectItem key={municipality.id} value={String(municipality.id)}>
                  {municipality.name}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
          <FieldError message={errors.municipalityId} />
        </div>
        {/* Punto 10 del lote de correcciones -- Localidad SOLO se renderiza
            (visible Y obligatoria) cuando el municipio elegido tiene
            localidades reales (`localities.length > 0`, dato -- en la
            práctica solo Bogotá D.C., ver esquema-bd), no comparación de
            string. */}
        {localities.length > 0 && (
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="localityId" required>Localidad</Label>
            <Select
              items={localities.map((l) => ({ value: String(l.id), label: l.name }))}
              value={values.localityId !== null ? String(values.localityId) : null}
              onValueChange={(value) => onChange({ localityId: value !== null ? Number(value) : null })}
            >
              <SelectTrigger id="localityId" aria-required="true" aria-invalid={Boolean(errors.localityId)}>
                <SelectValue placeholder="Selecciona una localidad" />
              </SelectTrigger>
              <SelectContent>
                {localities.map((locality) => (
                  <SelectItem key={locality.id} value={String(locality.id)}>
                    {locality.name}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            <FieldError message={errors.localityId} />
          </div>
        )}
      </div>
      <div className="flex flex-col gap-1.5">
        <Label htmlFor="address" required>
          Dirección
        </Label>
        <Input
          id="address"
          aria-required="true"
          value={values.address}
          aria-invalid={Boolean(errors.address)}
          onChange={(event) => onChange({ address: event.target.value })}
        />
        <FieldError message={errors.address} />
      </div>
    </div>
  )
}

// ---- Información adicional ----

export type BranchAdditionalValues = {
  code: string
  phone: string
  email: string
  environmentalLicense: string
  licenseExpirationDate: string
  operationalCapacityKg: string
  operationalCapacityLiters: string
  operationalCapacityM3: string
  observations: string
}

export type BranchAdditionalErrors = Partial<Record<'code' | 'email', string>>

export type BranchSection = 'identificacion' | 'licencia' | 'capacidad' | 'observaciones'

/** Secciones que contienen al menos un campo con error -- para abrirlas. */
export function branchSectionsWithErrors(errors: BranchAdditionalErrors): BranchSection[] {
  return errors.code || errors.email ? ['identificacion'] : []
}

export function BranchAdditionalSections({
  values,
  onChange,
  errors = {},
  showsLicenseFields,
  showsCapacityFields,
  openSections,
  onOpenSectionsChange,
}: {
  values: BranchAdditionalValues
  onChange: (patch: Partial<BranchAdditionalValues>) => void
  errors?: BranchAdditionalErrors
  /** Licencia ambiental: solo GESTOR (ver `branchFieldVisibility.ts`). */
  showsLicenseFields: boolean
  /** Capacidad operativa: GESTOR o SUBGESTOR. */
  showsCapacityFields: boolean
  openSections: BranchSection[]
  onOpenSectionsChange: (sections: BranchSection[]) => void
}) {
  return (
    <Accordion multiple value={openSections} onValueChange={(value) => onOpenSectionsChange(value as BranchSection[])}>
      <AccordionItem value="identificacion">
        <SectionTrigger
          title="Identificación y contacto"
          description={sectionSummary([values.code && `Código ${values.code}`, values.phone, values.email])}
        />
        <AccordionContent className="flex flex-col gap-4 pt-2">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="code">Código</Label>
              <Input
                id="code"
                value={values.code}
                onChange={(event) => onChange({ code: event.target.value })}
                aria-invalid={Boolean(errors.code)}
              />
              <FieldError message={errors.code} />
            </div>
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="phone">Teléfono</Label>
              <Input id="phone" value={values.phone} onChange={(event) => onChange({ phone: event.target.value })} />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="email">Correo</Label>
              <Input
                id="email"
                type="email"
                value={values.email}
                onChange={(event) => onChange({ email: event.target.value })}
                aria-invalid={Boolean(errors.email)}
              />
              <FieldError message={errors.email} />
            </div>
          </div>
        </AccordionContent>
      </AccordionItem>

      {/* Licencia y capacidad solo según el rol de negocio de la organización
          dueña (confirmado por el usuario, 2026-08-14) -- ver
          `branchFieldVisibility.ts`. El backend aplica la MISMA regla y
          descarta lo que no corresponda: mostrar un campo que no se va a
          guardar solo confundiría. */}
      {showsLicenseFields && (
        <AccordionItem value="licencia">
          <SectionTrigger
            title="Licencia ambiental"
            description={sectionSummary([
              values.environmentalLicense,
              values.licenseExpirationDate && `Vence ${displayDate(values.licenseExpirationDate)}`,
            ])}
          />
          <AccordionContent className="flex flex-col gap-4 pt-2">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="environmentalLicense">Licencia Ambiental</Label>
                <Input
                  id="environmentalLicense"
                  value={values.environmentalLicense}
                  onChange={(event) => onChange({ environmentalLicense: event.target.value })}
                />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="licenseExpirationDate">Vencimiento de Licencia</Label>
                <Input
                  id="licenseExpirationDate"
                  type="date"
                  value={values.licenseExpirationDate}
                  onChange={(event) => onChange({ licenseExpirationDate: event.target.value })}
                />
              </div>
            </div>
          </AccordionContent>
        </AccordionItem>
      )}

      {showsCapacityFields && (
        <AccordionItem value="capacidad">
          <SectionTrigger
            title="Capacidad operativa"
            description={sectionSummary([
              values.operationalCapacityKg && `${values.operationalCapacityKg} kg`,
              values.operationalCapacityLiters && `${values.operationalCapacityLiters} L`,
              values.operationalCapacityM3 && `${values.operationalCapacityM3} m³`,
            ])}
          />
          {/* Punto 11 del lote de correcciones -- 3 campos independientes por
              unidad (backend: operational_capacity_kg/_liters/_m3), todos
              opcionales, sin relación entre sí. */}
          <AccordionContent className="pt-2">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="operationalCapacityKg">Capacidad Operativa (KG)</Label>
                <Input
                  id="operationalCapacityKg"
                  type="number"
                  min={0}
                  value={values.operationalCapacityKg}
                  onChange={(event) => onChange({ operationalCapacityKg: event.target.value })}
                />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="operationalCapacityLiters">Capacidad Operativa (Litros)</Label>
                <Input
                  id="operationalCapacityLiters"
                  type="number"
                  min={0}
                  value={values.operationalCapacityLiters}
                  onChange={(event) => onChange({ operationalCapacityLiters: event.target.value })}
                />
              </div>
              <div className="flex flex-col gap-1.5">
                <Label htmlFor="operationalCapacityM3">Capacidad Operativa (M³)</Label>
                <Input
                  id="operationalCapacityM3"
                  type="number"
                  min={0}
                  value={values.operationalCapacityM3}
                  onChange={(event) => onChange({ operationalCapacityM3: event.target.value })}
                />
              </div>
            </div>
          </AccordionContent>
        </AccordionItem>
      )}

      <AccordionItem value="observaciones">
        <SectionTrigger title="Observaciones" description={values.observations ? 'Con observaciones' : 'Sin datos'} />
        <AccordionContent className="flex flex-col gap-1.5 pt-2">
          <Label htmlFor="observations">Observaciones</Label>
          <textarea
            id="observations"
            className={textareaClassName}
            value={values.observations}
            onChange={(event) => onChange({ observations: event.target.value })}
          />
        </AccordionContent>
      </AccordionItem>
    </Accordion>
  )
}
