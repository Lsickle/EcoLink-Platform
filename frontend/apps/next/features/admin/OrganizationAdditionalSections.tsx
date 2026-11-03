'use client'

import type { ReactNode } from 'react'
import { Accordion, AccordionContent, AccordionItem } from '@/components/ui/accordion'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { AdminCountry, AdminOrganizationStatusOption, RiskLevel } from 'app/features/admin/api'
import { COMPANY_SIZES, CURRENCIES, RISK_LEVELS, TIMEZONES } from 'app/features/admin/organizationCatalogs'
import { RISK_LEVEL_LABELS } from 'app/features/admin/riskLevel'
import {
  displayDate,
  FieldError,
  SectionTrigger,
  sectionSummary as summary,
  textareaClassName,
} from './formSections'

export { displayDate, isoDate } from './formSections'

// Secciones de la "Información adicional" de una organización, COMPARTIDAS por
// el formulario de creación (CreateOrganizationForm.tsx) y el de edición del
// detalle (OrganizationDetailScreen.tsx) -- decisión del usuario, 2026-11-02:
// la misma estructura en ambos, y un solo lugar donde agregar un campo (antes
// cada pantalla repetía los suyos y se desalinearon: el detalle no tenía
// "Cliente Desde").
//
// Acordeón (varias secciones abiertas a la vez) en vez de una tarjeta por
// sección: cada franja muestra su título y un resumen de lo que contiene, así
// se ve qué hay sin abrir nada. Las secciones con errores las abre el
// formulario dueño con `sectionsWithErrors()`.

export type OrganizationAdditionalValues = {
  tradeName: string
  companySize: string
  employeeCount: string
  phone: string
  billingEmail: string
  supportEmail: string
  website: string
  customerSince: string
  contractExpirationDate: string
  riskLevel: RiskLevel | null
  organizationStatusId: number | null
  economicActivityCode: string
  economicActivityName: string
  environmentalAuthority: string
  environmentalRegistration: string
  countryCode: string
  timezone: string
  currencyCode: string
  storageQuotaGb: string
  customFieldsEnabled: boolean
  observations: string
}

export type OrganizationAdditionalErrors = Partial<
  Record<'billingEmail' | 'supportEmail' | 'organizationStatusId' | 'timezone' | 'countryCode' | 'currencyCode', string>
>

export type OrganizationSection = 'identificacion' | 'contacto' | 'comercial' | 'actividad' | 'regional' | 'otros'

const SECTION_ERROR_FIELDS: Record<OrganizationSection, (keyof OrganizationAdditionalErrors)[]> = {
  identificacion: [],
  contacto: ['billingEmail', 'supportEmail'],
  comercial: ['organizationStatusId'],
  actividad: [],
  regional: ['timezone', 'countryCode', 'currencyCode'],
  otros: [],
}

/** Secciones que contienen al menos un campo con error -- para abrirlas. */
export function sectionsWithErrors(errors: OrganizationAdditionalErrors): OrganizationSection[] {
  return (Object.keys(SECTION_ERROR_FIELDS) as OrganizationSection[]).filter((section) =>
    SECTION_ERROR_FIELDS[section].some((field) => errors[field])
  )
}

export function OrganizationAdditionalSections({
  values,
  onChange,
  errors = {},
  countries,
  organizationStatuses,
  statusesLoading = false,
  openSections,
  onOpenSectionsChange,
  parentOrganizationField,
  otherFields,
  otherSummary,
}: {
  values: OrganizationAdditionalValues
  onChange: (patch: Partial<OrganizationAdditionalValues>) => void
  errors?: OrganizationAdditionalErrors
  countries: AdminCountry[]
  organizationStatuses: AdminOrganizationStatusOption[]
  statusesLoading?: boolean
  openSections: OrganizationSection[]
  onOpenSectionsChange: (sections: OrganizationSection[]) => void
  /** Selector de organización matriz: cada pantalla usa el suyo (creación vs. edición). */
  parentOrganizationField: ReactNode
  /** Campos extra de "Otros" que solo existen en una de las pantallas. */
  otherFields?: ReactNode
  /** Resumen de esos campos extra, para la franja de "Otros". */
  otherSummary?: string | null
}) {
  const statusName = organizationStatuses.find((status) => status.id === values.organizationStatusId)?.name
  const countryName = countries.find((country) => country.iso_code === values.countryCode)?.name ?? values.countryCode

  return (
    <Accordion multiple value={openSections} onValueChange={(value) => onOpenSectionsChange(value as OrganizationSection[])}>
      <AccordionItem value="identificacion">
        <SectionTrigger
          title="Identificación comercial"
          description={summary([
            values.tradeName,
            values.companySize,
            values.employeeCount && `${values.employeeCount} empleados`,
          ])}
        />
        <AccordionContent className="flex flex-col gap-4 pt-2">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="tradeName">Nombre Comercial</Label>
              <Input id="tradeName" value={values.tradeName} onChange={(event) => onChange({ tradeName: event.target.value })} />
            </div>
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="companySize">Tamaño de la Empresa</Label>
              <Select
                items={COMPANY_SIZES.map((v) => ({ value: v, label: v }))}
                value={values.companySize || null}
                onValueChange={(v) => onChange({ companySize: (v as string) ?? '' })}
              >
                <SelectTrigger id="companySize">
                  <SelectValue placeholder="Selecciona un tamaño" />
                </SelectTrigger>
                <SelectContent>
                  {COMPANY_SIZES.map((option) => (
                    <SelectItem key={option} value={option}>
                      {option}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="employeeCount">Número de Empleados</Label>
              <Input
                id="employeeCount"
                type="number"
                min={0}
                value={values.employeeCount}
                onChange={(event) => onChange({ employeeCount: event.target.value })}
              />
            </div>
          </div>
        </AccordionContent>
      </AccordionItem>

      <AccordionItem value="contacto">
        <SectionTrigger
          title="Contacto"
          description={summary([values.phone, values.website, values.billingEmail, values.supportEmail])}
        />
        <AccordionContent className="flex flex-col gap-4 pt-2">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="phone">Teléfono</Label>
              <Input id="phone" type="tel" value={values.phone} onChange={(event) => onChange({ phone: event.target.value })} />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="website">Sitio Web</Label>
              <Input id="website" value={values.website} onChange={(event) => onChange({ website: event.target.value })} />
            </div>
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="billingEmail">Correo de Facturación</Label>
              <Input
                id="billingEmail"
                type="email"
                value={values.billingEmail}
                onChange={(event) => onChange({ billingEmail: event.target.value })}
                aria-invalid={Boolean(errors.billingEmail)}
              />
              <FieldError message={errors.billingEmail} />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="supportEmail">Correo de Soporte</Label>
              <Input
                id="supportEmail"
                type="email"
                value={values.supportEmail}
                onChange={(event) => onChange({ supportEmail: event.target.value })}
                aria-invalid={Boolean(errors.supportEmail)}
              />
              <FieldError message={errors.supportEmail} />
            </div>
          </div>
        </AccordionContent>
      </AccordionItem>

      <AccordionItem value="comercial">
        <SectionTrigger
          title="Comercial"
          description={summary([
            statusName,
            values.customerSince && `Cliente desde ${displayDate(values.customerSince)}`,
            values.contractExpirationDate && `Contrato hasta ${displayDate(values.contractExpirationDate)}`,
            values.riskLevel && `Riesgo ${RISK_LEVEL_LABELS[values.riskLevel]}`,
          ])}
        />
        <AccordionContent className="flex flex-col gap-4 pt-2">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="organizationStatusId" required>Estado</Label>
              <Select
                items={organizationStatuses.map((s) => ({ value: String(s.id), label: s.name }))}
                value={values.organizationStatusId !== null ? String(values.organizationStatusId) : null}
                disabled={statusesLoading || organizationStatuses.length === 0}
                onValueChange={(v) => onChange({ organizationStatusId: v !== null ? Number(v) : null })}
              >
                <SelectTrigger id="organizationStatusId" aria-required="true" aria-invalid={Boolean(errors.organizationStatusId)}>
                  <SelectValue placeholder={statusesLoading ? 'Cargando…' : 'Selecciona un estado'} />
                </SelectTrigger>
                <SelectContent>
                  {organizationStatuses.map((option) => (
                    <SelectItem key={option.id} value={String(option.id)}>
                      {option.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <FieldError message={errors.organizationStatusId} />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="riskLevel">Nivel de Riesgo</Label>
              <Select
                items={[
                  { value: 'none', label: 'Sin especificar' },
                  ...RISK_LEVELS.map((v) => ({ value: v, label: RISK_LEVEL_LABELS[v] })),
                ]}
                value={values.riskLevel ?? 'none'}
                onValueChange={(v) => onChange({ riskLevel: v === 'none' ? null : (v as RiskLevel) })}
              >
                <SelectTrigger id="riskLevel">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="none">Sin especificar</SelectItem>
                  {RISK_LEVELS.map((option) => (
                    <SelectItem key={option} value={option}>
                      {RISK_LEVEL_LABELS[option]}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="customerSince">Cliente Desde</Label>
              <Input
                id="customerSince"
                type="date"
                value={values.customerSince}
                onChange={(event) => onChange({ customerSince: event.target.value })}
              />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="contractExpirationDate">Vencimiento de Contrato</Label>
              <Input
                id="contractExpirationDate"
                type="date"
                value={values.contractExpirationDate}
                onChange={(event) => onChange({ contractExpirationDate: event.target.value })}
              />
            </div>
          </div>
          {parentOrganizationField}
        </AccordionContent>
      </AccordionItem>

      <AccordionItem value="actividad">
        <SectionTrigger
          title="Actividad económica y ambiental"
          description={summary([
            [values.economicActivityCode, values.economicActivityName].filter(Boolean).join(' '),
            values.environmentalAuthority,
            values.environmentalRegistration,
          ])}
        />
        <AccordionContent className="flex flex-col gap-4 pt-2">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="economicActivityCode">Código de Actividad Económica</Label>
              <Input
                id="economicActivityCode"
                value={values.economicActivityCode}
                onChange={(event) => onChange({ economicActivityCode: event.target.value })}
              />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="economicActivityName">Actividad Económica</Label>
              <Input
                id="economicActivityName"
                value={values.economicActivityName}
                onChange={(event) => onChange({ economicActivityName: event.target.value })}
              />
            </div>
          </div>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="environmentalAuthority">Autoridad Ambiental</Label>
              <Input
                id="environmentalAuthority"
                value={values.environmentalAuthority}
                onChange={(event) => onChange({ environmentalAuthority: event.target.value })}
              />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="environmentalRegistration">Registro Ambiental</Label>
              <Input
                id="environmentalRegistration"
                value={values.environmentalRegistration}
                onChange={(event) => onChange({ environmentalRegistration: event.target.value })}
              />
            </div>
          </div>
        </AccordionContent>
      </AccordionItem>

      <AccordionItem value="regional">
        <SectionTrigger
          title="Configuración regional"
          description={summary([
            countryName,
            values.timezone,
            values.currencyCode,
            values.storageQuotaGb && `${values.storageQuotaGb} GB`,
          ])}
        />
        <AccordionContent className="flex flex-col gap-4 pt-2">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="countryCode" required>País</Label>
              <Select
                items={countries.map((c) => ({ value: c.iso_code, label: c.name }))}
                value={values.countryCode || null}
                onValueChange={(v) => onChange({ countryCode: (v as string) ?? '' })}
              >
                <SelectTrigger id="countryCode" aria-required="true" aria-invalid={Boolean(errors.countryCode)}>
                  <SelectValue placeholder="Selecciona un país" />
                </SelectTrigger>
                <SelectContent>
                  {countries.map((country) => (
                    <SelectItem key={country.id} value={country.iso_code}>
                      {country.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <FieldError message={errors.countryCode} />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="timezone" required>Zona Horaria</Label>
              <Select
                items={TIMEZONES.map((v) => ({ value: v, label: v }))}
                value={values.timezone}
                onValueChange={(v) => onChange({ timezone: v as string })}
              >
                <SelectTrigger id="timezone" aria-required="true" aria-invalid={Boolean(errors.timezone)}>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {TIMEZONES.map((option) => (
                    <SelectItem key={option} value={option}>
                      {option}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <FieldError message={errors.timezone} />
            </div>
            <div className="flex flex-col gap-1.5">
              <Label htmlFor="currencyCode" required>Moneda</Label>
              <Select
                items={CURRENCIES.map((v) => ({ value: v, label: v }))}
                value={values.currencyCode}
                onValueChange={(v) => onChange({ currencyCode: v as string })}
              >
                <SelectTrigger id="currencyCode" aria-required="true" aria-invalid={Boolean(errors.currencyCode)}>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {CURRENCIES.map((option) => (
                    <SelectItem key={option} value={option}>
                      {option}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <FieldError message={errors.currencyCode} />
            </div>
          </div>
          <div className="flex flex-col gap-1.5 sm:w-1/2">
            <Label htmlFor="storageQuotaGb">Cuota de Almacenamiento (GB)</Label>
            <Input
              id="storageQuotaGb"
              type="number"
              min={0}
              value={values.storageQuotaGb}
              onChange={(event) => onChange({ storageQuotaGb: event.target.value })}
            />
          </div>
        </AccordionContent>
      </AccordionItem>

      <AccordionItem value="otros">
        <SectionTrigger
          title="Otros"
          description={summary([
            otherSummary,
            values.customFieldsEnabled ? 'Campos personalizados habilitados' : 'Campos personalizados deshabilitados',
            values.observations && 'Con observaciones',
          ])}
        />
        <AccordionContent className="flex flex-col gap-4 pt-2">
          <div className="flex flex-col gap-2">
            {otherFields}
            <div className="flex items-center gap-2">
              <Checkbox
                id="customFieldsEnabled"
                checked={values.customFieldsEnabled}
                onCheckedChange={(checked) => onChange({ customFieldsEnabled: checked === true })}
              />
              <Label htmlFor="customFieldsEnabled" className="font-normal">
                Campos personalizados habilitados
              </Label>
            </div>
          </div>
          <div className="flex flex-col gap-1.5">
            <Label htmlFor="observations">Observaciones</Label>
            <textarea
              id="observations"
              className={textareaClassName}
              value={values.observations}
              onChange={(event) => onChange({ observations: event.target.value })}
            />
          </div>
        </AccordionContent>
      </AccordionItem>
    </Accordion>
  )
}
