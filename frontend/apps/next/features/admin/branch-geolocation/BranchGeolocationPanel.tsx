'use client'

import { useCallback, useEffect, useRef, useState } from 'react'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { GeoMap } from '@/features/admin/maps/GeoMap'
import { mapConfig } from '@/features/admin/maps/mapConfig'
import { confirmRateLimitMessage, geoErrorMessage } from '@/features/admin/maps/geoMessages'
import {
  ApiValidationError,
  ConflictError,
  RateLimitError,
  confirmBranchGeolocation,
  fetchBranchGeolocation,
  locationWarningsOf,
  suggestBranchGeolocation,
  type BranchGeolocation,
  type GeocodeCandidate,
  type GeoCoordinates,
  type GeoLocationWarning,
} from 'app/features/admin/api'
import { formatDate } from 'app/features/admin/formatDate'

export const OWNER_BLOCKED_MESSAGE = 'La ubicación la confirmó la organización dueña de la sede; solo ella puede cambiarla.'

/**
 * M1 (revisión de seguridad 2026-11-10): quién confirmó. A otra programadora
 * no le llega `organization` (revelaría qué otra organización atiende al
 * mismo Generador): solo `by_owner`. La persona y la organización se muestran
 * solo si vienen.
 */
export function confirmedByLabel(confirmed: NonNullable<BranchGeolocation['confirmed']>): string {
  const personName = confirmed.by?.name ?? null
  const organizationName = confirmed.organization?.legal_name ?? null
  if (confirmed.by_owner) {
    const names = [personName, organizationName].filter(Boolean).join(', ')
    return `Confirmada por el dueño de la sede${names ? ` (${names})` : ''}`
  }
  if (organizationName) return `Confirmada por ${personName ? `${personName} (${organizationName})` : organizationName}`
  return 'Confirmada por otra organización'
}

function statusLabel(geo: BranchGeolocation): string {
  if (geo.location.status === 'CONFIRMED') return geo.source === 'SUGGESTED' ? 'Confirmada · sugerida' : 'Confirmada · marcada a mano'
  if (geo.location.status === 'PENDING') return 'Por confirmar'
  return 'Sin ubicación'
}

function initialPoint(geo: BranchGeolocation): GeoCoordinates | null {
  if (geo.location.status === 'CONFIRMED' && geo.location.latitude !== null && geo.location.longitude !== null) {
    return { latitude: geo.location.latitude, longitude: geo.location.longitude }
  }
  if (geo.suggested?.status === 'FOUND' && geo.suggested.latitude !== null && geo.suggested.longitude !== null) {
    return { latitude: geo.suggested.latitude, longitude: geo.suggested.longitude }
  }
  return null
}

/**
 * Hallazgo navegador 012b (F): aviso cuando el buscador solo ubicó el
 * municipio o el barrio. Sin `precision` (o ADDRESS/STREET) no hay aviso.
 */
export function approximatePrecisionMessage(precision: string | null | undefined): string | null {
  if (precision === 'MUNICIPALITY') return 'Ubicación aproximada: solo se encontró el municipio. Mueva el marcador al lugar exacto antes de confirmar.'
  if (precision === 'NEIGHBOURHOOD') return 'Ubicación aproximada: solo se encontró el barrio. Mueva el marcador al lugar exacto antes de confirmar.'
  return null
}

/**
 * Hallazgo navegador 012b (E), US1-1: al abrir, sin ubicación ni sugerencia
 * guardada (ni un intento previo NOT_FOUND/FAILED), se pide la sugerencia.
 */
function needsAutoSuggest(geo: BranchGeolocation): boolean {
  if (!geo.can_suggest || !geo.can_confirm || geo.blocked_reason !== null) return false
  if (geo.location.status === 'CONFIRMED') return false
  if (geo.location.latitude !== null || geo.location.longitude !== null) return false
  return !geo.suggested || (geo.suggested.status === null && geo.suggested.suggested_at === null)
}

function formatCoordinate(value: number): string {
  return value.toFixed(6)
}

/**
 * Spec 012b (US1, FR-001 a FR-007, FR-006 opción B, P1, T057): ubicación de
 * una sede. El sistema sugiere un punto al pulsar "Sugerir punto" y, una
 * sola vez al abrir, si la sede no tiene ubicación ni sugerencia guardada
 * (US1-1; política de Nominatim: nunca al escribir) y una persona lo confirma, lo
 * mueve en el mapa o lo marca a mano. La latitud y la longitud también se
 * pueden escribir (alternativa con teclado y si el mapa no está disponible).
 *
 *   - quién confirmó: la persona solo para la dueña; a la programadora solo
 *     la organización (Ley 1581);
 *   - `blocked_reason` (la dueña confirmó): la programadora solo lee;
 *   - advertencias FR-007 en un diálogo y reenvío con `acknowledge_warnings`;
 *   - 503 del buscador: mensaje y se sigue pudiendo marcar a mano.
 */
export function BranchGeolocationPanel({
  branchId,
  onConfirmed,
}: {
  branchId: number
  onConfirmed?: (geolocation: BranchGeolocation) => void
}) {
  const [geo, setGeo] = useState<BranchGeolocation | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [draft, setDraft] = useState<GeoCoordinates | null>(null)
  const [latitudeInput, setLatitudeInput] = useState('')
  const [longitudeInput, setLongitudeInput] = useState('')
  const [candidates, setCandidates] = useState<GeocodeCandidate[]>([])
  const [selectedCandidate, setSelectedCandidate] = useState<number | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [warnings, setWarnings] = useState<GeoLocationWarning[]>([])
  const [isWorking, setIsWorking] = useState(false)
  const [center, setCenter] = useState<GeoCoordinates | null>(null)
  // Precisión del punto mostrado cuando viene del buscador; se borra al moverlo.
  const [pointPrecision, setPointPrecision] = useState<string | null>(null)
  const autoSuggestedFor = useRef<number | null>(null)
  const suggestRef = useRef<(() => Promise<void>) | null>(null)

  const applyPoint = useCallback((point: GeoCoordinates | null) => {
    setDraft(point)
    setLatitudeInput(point ? formatCoordinate(point.latitude) : '')
    setLongitudeInput(point ? formatCoordinate(point.longitude) : '')
  }, [])

  const applyGeo = useCallback(
    (next: BranchGeolocation) => {
      setGeo(next)
      applyPoint(initialPoint(next))
      setPointPrecision(next.location.status === 'CONFIRMED' ? null : (next.suggested?.precision ?? null))
      setCenter(next.municipality_center ?? mapConfig.defaultCenter)
    },
    [applyPoint]
  )

  const load = useCallback(async () => {
    try {
      const { data } = await fetchBranchGeolocation(branchId)
      applyGeo(data)
      setLoadError(null)
    } catch (caught) {
      setLoadError(geoErrorMessage(caught))
    }
  }, [branchId, applyGeo])

  useEffect(() => {
    void load()
  }, [load])

  // Va antes del efecto de autosugerencia: los efectos corren en orden de
  // declaración y `suggestRef` debe estar al día cuando ese efecto lo lea.
  useEffect(() => {
    suggestRef.current = suggest
  })

  // E: una sola vez por sede (no en cada render ni tras recargar).
  useEffect(() => {
    if (!geo || autoSuggestedFor.current === geo.branch_id || !needsAutoSuggest(geo)) return
    autoSuggestedFor.current = geo.branch_id
    void suggestRef.current?.()
  }, [geo])

  if (loadError && !geo) {
    return (
      <p className="text-sm text-destructive" role="alert">
        {loadError}
      </p>
    )
  }
  if (!geo) return <p className="text-sm text-muted-foreground">Cargando la ubicación…</p>

  const current = geo
  const canEdit = current.can_confirm && current.blocked_reason === null

  // Punto movido por la persona (arrastre, clic o a mano): ya no es el del buscador.
  function movePoint(point: GeoCoordinates | null) {
    applyPoint(point)
    setPointPrecision(null)
  }

  function handleInputs(latitude: string, longitude: string) {
    setPointPrecision(null)
    setLatitudeInput(latitude)
    setLongitudeInput(longitude)
    const lat = Number(latitude)
    const lng = Number(longitude)
    const valid = latitude.trim() !== '' && longitude.trim() !== '' && Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180
    setDraft(valid ? { latitude: lat, longitude: lng } : null)
  }

  async function suggest() {
    setIsWorking(true)
    setError(null)
    setNotice(null)
    try {
      const { data } = await suggestBranchGeolocation(current.branch_id, { expectedLocationVersion: current.location_version })
      setGeo({ ...current, suggested: data.suggested, location_version: data.location_version, location: current.location.status === 'CONFIRMED' ? current.location : data.location })
      setCandidates(data.candidates)
      if (data.candidates.length > 0) {
        setSelectedCandidate(0)
        applyPoint({ latitude: data.candidates[0]!.latitude, longitude: data.candidates[0]!.longitude })
        setPointPrecision(data.candidates[0]!.precision ?? data.suggested?.precision ?? null)
        if (data.warnings.length > 0) setNotice(data.warnings.map((warning) => warning.message).join(' '))
      } else {
        setSelectedCandidate(null)
        setPointPrecision(null)
        setCenter(current.municipality_center ?? mapConfig.defaultCenter)
        setNotice('No se encontró la dirección. Marque el punto a mano en el mapa o escriba la latitud y la longitud.')
      }
    } catch (caught) {
      if (caught instanceof ConflictError && caught.code === 'LOCATION_CONFIRMED_BY_OWNER') {
        setError(OWNER_BLOCKED_MESSAGE)
        void load()
      } else if (caught instanceof ConflictError) {
        setError('La ubicación de la sede cambió mientras la revisaba. Se recargó; intente de nuevo.')
        void load()
      } else if (caught instanceof ApiValidationError) {
        setError(caught.firstError('address') ?? caught.message)
      } else {
        setError(geoErrorMessage(caught))
      }
    } finally {
      setIsWorking(false)
    }
  }

  async function confirm(acknowledgeWarnings: boolean) {
    if (!draft) return
    setIsWorking(true)
    setError(null)
    setNotice(null)
    try {
      const { data } = await confirmBranchGeolocation(current.branch_id, {
        expectedLocationVersion: current.location_version,
        latitude: draft.latitude,
        longitude: draft.longitude,
        acknowledgeWarnings,
      })
      setWarnings([])
      setCandidates([])
      applyGeo(data)
      setNotice('Ubicación confirmada.')
      onConfirmed?.(data)
    } catch (caught) {
      const found = locationWarningsOf(caught)
      if (found.length > 0) {
        setWarnings(found)
      } else if (caught instanceof ConflictError && caught.code === 'LOCATION_CONFIRMED_BY_OWNER') {
        setWarnings([])
        setError(OWNER_BLOCKED_MESSAGE)
        void load()
      } else if (caught instanceof ConflictError) {
        setWarnings([])
        setError('La ubicación de la sede cambió mientras la revisaba. Se recargó; revise el punto y confirme de nuevo.')
        void load()
      } else if (caught instanceof ApiValidationError) {
        setWarnings([])
        setError(caught.firstError('latitude') ?? caught.firstError('longitude') ?? caught.message)
      } else if (caught instanceof RateLimitError) {
        // M3: 429 de `branch-location-confirm`; el punto marcado se conserva.
        setWarnings([])
        setError(confirmRateLimitMessage(caught))
      } else {
        setWarnings([])
        setError(geoErrorMessage(caught))
      }
    } finally {
      setIsWorking(false)
    }
  }

  const confirmedBy = current.confirmed
  const approximateMessage = draft && current.location.status !== 'CONFIRMED' ? approximatePrecisionMessage(pointPrecision) : null
  const previous = current.is_previous_location && current.location.latitude !== null && current.location.longitude !== null

  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-2">
        <Badge variant={current.location.status === 'CONFIRMED' ? 'default' : current.location.status === 'PENDING' ? 'secondary' : 'outline'}>
          {statusLabel(current)}
        </Badge>
        {current.address && (
          <span className="text-sm text-muted-foreground">
            {current.address}
            {current.municipality ? ` · ${current.municipality.name}` : ''}
          </span>
        )}
      </div>

      {confirmedBy?.at && current.location.status === 'CONFIRMED' && (
        <p className="text-xs text-muted-foreground">
          {confirmedByLabel(confirmedBy)} el {formatDate(confirmedBy.at)}.
        </p>
      )}
      {previous && (
        <p className="text-xs text-amber-700 dark:text-amber-400">
          Ubicación anterior, no vigente: {formatCoordinate(current.location.latitude!)}, {formatCoordinate(current.location.longitude!)}. La dirección
          cambió; confirme el punto otra vez.
        </p>
      )}
      {current.blocked_reason === 'LOCATION_CONFIRMED_BY_OWNER' && (
        <p className="text-sm text-muted-foreground" role="note">
          {OWNER_BLOCKED_MESSAGE}
        </p>
      )}

      {notice && (
        <p role="status" className="text-sm">
          {notice}
        </p>
      )}
      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}

      {canEdit && candidates.length > 1 && (
        <fieldset className="flex flex-col gap-1 text-sm">
          <legend className="mb-1 font-medium">Coincidencias encontradas</legend>
          {candidates.map((candidate, index) => (
            <label key={`${candidate.latitude},${candidate.longitude},${index}`} className="flex items-center gap-2">
              <input
                type="radio"
                name={`candidate-${current.branch_id}`}
                checked={selectedCandidate === index}
                onChange={() => {
                  setSelectedCandidate(index)
                  applyPoint({ latitude: candidate.latitude, longitude: candidate.longitude })
                  setPointPrecision(candidate.precision ?? null)
                }}
              />
              {candidate.label ?? `${formatCoordinate(candidate.latitude)}, ${formatCoordinate(candidate.longitude)}`}
            </label>
          ))}
        </fieldset>
      )}

      <GeoMap
        ariaLabel="Ubicación de la sede"
        editablePoint={draft}
        onEditablePointChange={canEdit ? movePoint : undefined}
        onMapClick={canEdit ? movePoint : undefined}
        center={draft ? null : center}
        zoom={draft ? 16 : 12}
      />
      {approximateMessage && (
        <p role="note" className="rounded-md border border-amber-500/60 bg-amber-50 p-2 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
          {approximateMessage}
        </p>
      )}
      {canEdit && <p className="text-xs text-muted-foreground">Arrastre el marcador o haga clic en el mapa para mover el punto.</p>}

      <div className="flex flex-wrap items-end gap-3">
        <div className="flex flex-col gap-1">
          <Label htmlFor={`geo-lat-${current.branch_id}`}>Latitud</Label>
          <Input
            id={`geo-lat-${current.branch_id}`}
            type="number"
            step="any"
            min={-90}
            max={90}
            className="w-36"
            disabled={!canEdit || isWorking}
            value={latitudeInput}
            onChange={(event) => handleInputs(event.target.value, longitudeInput)}
          />
        </div>
        <div className="flex flex-col gap-1">
          <Label htmlFor={`geo-lng-${current.branch_id}`}>Longitud</Label>
          <Input
            id={`geo-lng-${current.branch_id}`}
            type="number"
            step="any"
            min={-180}
            max={180}
            className="w-36"
            disabled={!canEdit || isWorking}
            value={longitudeInput}
            onChange={(event) => handleInputs(latitudeInput, event.target.value)}
          />
        </div>
        {canEdit && current.can_suggest && (
          <Button type="button" variant="outline" disabled={isWorking} onClick={() => void suggest()}>
            Sugerir punto
          </Button>
        )}
        {canEdit && (
          <Button type="button" disabled={isWorking || !draft} onClick={() => void confirm(false)}>
            Confirmar ubicación
          </Button>
        )}
      </div>

      {current.attribution && <p className="text-[11px] text-muted-foreground">{current.attribution}</p>}

      <Dialog open={warnings.length > 0} onOpenChange={(open) => !open && setWarnings([])}>
        <DialogContent className="sm:max-w-md">
          <DialogHeader>
            <DialogTitle>Revise la ubicación</DialogTitle>
            <DialogDescription>Antes de confirmar este punto, tenga en cuenta:</DialogDescription>
          </DialogHeader>
          <ul className="ml-4 list-disc text-sm">
            {warnings.map((warning) => (
              <li key={warning.code}>{warning.message}</li>
            ))}
          </ul>
          <DialogFooter>
            <Button variant="outline" onClick={() => setWarnings([])}>
              Volver a revisar
            </Button>
            <Button disabled={isWorking} onClick={() => void confirm(true)}>
              Confirmar de todos modos
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}
