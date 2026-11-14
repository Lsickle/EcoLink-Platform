import { Badge } from '@/components/ui/badge'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import type { ManifestLoadLine, ManifestLoadSnapshot } from 'app/features/admin/api'
import { collectedAtLabel, formatCanonicalQuantity, formatDateTime, lineClassification } from './manifestFormat'

function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-0.5">
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd className="text-sm">{children}</dd>
    </div>
  )
}

/**
 * Tabla de residuos del manifiesto (instantánea firmada): residuo,
 * clasificación (corriente Y/A y peligrosidad), cantidad y unidad.
 */
export function ManifestLinesTable({ lines }: { lines: ManifestLoadLine[] }) {
  return (
    // Spec 013 (prueba en navegador, 390 px): la tabla hace scroll en su propio
    // contenedor y nunca ensancha el diálogo.
    <div data-testid="manifest-lines-scroll" className="max-w-full min-w-0 overflow-x-auto rounded-xl ring-1 ring-foreground/10">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>Residuo</TableHead>
            <TableHead>Clasificación</TableHead>
            <TableHead>Cantidad</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {lines.length === 0 && (
            <TableRow>
              <TableCell colSpan={3} className="text-center text-muted-foreground">
                Sin residuos.
              </TableCell>
            </TableRow>
          )}
          {lines.map((line, index) => (
            <TableRow key={line.line_number ?? index}>
              <TableCell>
                <div className="font-medium">{line.waste?.name ?? '—'}</div>
                {line.waste?.code && <div className="text-xs text-muted-foreground">{line.waste.code}</div>}
                {/* Spec 014 (US5, FR-033). */}
                {line.added_on_site && (
                  <Badge variant="outline" className="mt-1 border-sky-600 text-sky-800 dark:text-sky-300">
                    Incluido en sitio a solicitud del Generador
                  </Badge>
                )}
              </TableCell>
              <TableCell className="text-muted-foreground">{lineClassification(line)}</TableCell>
              <TableCell>{`${formatCanonicalQuantity(line.quantity)} ${line.unit ?? ''}`.trim()}</TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  )
}

/**
 * Spec 013 (FR-002, FR-009, P1): vista previa de lo que se va a firmar, a
 * partir de `preview` (la instantánea). Si no trae planta (flujo no directo,
 * o el presenter la ocultó), dice lo mismo que el PDF: "asignada por el
 * transportador". Nunca reconstruye lo que el backend no mandó.
 */
export function ManifestPreview({ snapshot, isReplacement = false }: { snapshot: ManifestLoadSnapshot; isReplacement?: boolean }) {
  const driver = snapshot.driver
  const driverDocument = [driver.document_type, driver.document_number].filter(Boolean).join(' ')
  return (
    <section aria-label={`Vista previa del manifiesto ${snapshot.manifest_number}`} className="flex max-w-full min-w-0 flex-col gap-3 break-words">
      <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <Field label="Generador">{snapshot.generator.legal_name ?? '—'}</Field>
        <Field label="Sede">
          {snapshot.branch.name ?? '—'}
          {snapshot.branch.address_line ? ` · ${snapshot.branch.address_line}` : ''}
        </Field>
        <Field label="Transportador">{snapshot.carrier.legal_name ?? '—'}</Field>
        <Field label="Placa">{snapshot.vehicle.plate_number ?? '—'}</Field>
        <Field label="Conductor">
          {driver.full_name ?? '—'}
          {driverDocument ? ` · ${driverDocument}` : ''}
        </Field>
        {/* Spec 014 (FR-012): lo mismo que dirá el PDF v3. */}
        <Field label="Hora de llegada al punto">{formatDateTime(snapshot.arrived_at)}</Field>
        <Field label={collectedAtLabel(isReplacement)}>{formatDateTime(snapshot.collected_at)}</Field>
      </dl>
      <p className="text-sm">
        {snapshot.destination_plant ? (
          <>
            <span className="text-muted-foreground">Planta de destino: </span>
            <span>
              {snapshot.destination_plant.name}
              {snapshot.destination_plant.address ? ` · ${snapshot.destination_plant.address}` : ''}
            </span>
          </>
        ) : (
          'Planta de destino: asignada por el transportador'
        )}
      </p>
      <ManifestLinesTable lines={snapshot.lines} />
    </section>
  )
}
