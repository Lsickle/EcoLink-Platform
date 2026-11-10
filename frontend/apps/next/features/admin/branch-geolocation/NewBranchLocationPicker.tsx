'use client'

import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { GeoMap } from '@/features/admin/maps/GeoMap'
import { geoErrorMessage } from '@/features/admin/maps/geoMessages'
import { mapConfig } from '@/features/admin/maps/mapConfig'
import { ApiValidationError, searchGeocoding, type GeocodeCandidate, type GeoCoordinates } from 'app/features/admin/api'

/**
 * Spec 012b (US1, FR-002, T059): punto OPCIONAL al crear una sede. "Sugerir
 * punto en el mapa" busca la dirección escrita (`POST /geocoding/search`,
 * solo con botón, nunca al escribir: política de Nominatim) y la persona lo
 * mueve o lo marca a mano. Si no marca nada, la sede se crea igual y el
 * sistema sugiere un punto en segundo plano para confirmarlo después.
 */
export function NewBranchLocationPicker({
  address,
  municipalityId,
  departmentId,
  value,
  onChange,
  disabled = false,
}: {
  address: string
  municipalityId: number | null
  departmentId: number | null
  value: GeoCoordinates | null
  onChange: (point: GeoCoordinates | null) => void
  disabled?: boolean
}) {
  const [open, setOpen] = useState(false)
  const [candidates, setCandidates] = useState<GeocodeCandidate[]>([])
  const [center, setCenter] = useState<GeoCoordinates>(mapConfig.defaultCenter)
  const [notice, setNotice] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [attribution, setAttribution] = useState<string | null>(null)
  const [isSearching, setIsSearching] = useState(false)
  const [latitudeInput, setLatitudeInput] = useState('')
  const [longitudeInput, setLongitudeInput] = useState('')

  const canSuggest = address.trim() !== '' && municipalityId !== null && !disabled

  function setPoint(point: GeoCoordinates | null) {
    onChange(point)
    setLatitudeInput(point ? point.latitude.toFixed(6) : '')
    setLongitudeInput(point ? point.longitude.toFixed(6) : '')
  }

  function handleInputs(latitude: string, longitude: string) {
    setLatitudeInput(latitude)
    setLongitudeInput(longitude)
    const lat = Number(latitude)
    const lng = Number(longitude)
    const valid = latitude.trim() !== '' && longitude.trim() !== '' && Math.abs(lat) <= 90 && Math.abs(lng) <= 180 && Number.isFinite(lat) && Number.isFinite(lng)
    onChange(valid ? { latitude: lat, longitude: lng } : null)
  }

  async function suggest() {
    if (municipalityId === null) return
    setOpen(true)
    setIsSearching(true)
    setError(null)
    setNotice(null)
    try {
      const { data } = await searchGeocoding({ address: address.trim(), municipalityId, departmentId })
      setAttribution(data.attribution ?? null)
      setCandidates(data.candidates)
      if (data.municipality_center) setCenter(data.municipality_center)
      if (data.candidates.length > 0) {
        setPoint({ latitude: data.candidates[0]!.latitude, longitude: data.candidates[0]!.longitude })
        if (data.warnings.length > 0) setNotice(data.warnings.map((warning) => warning.message).join(' '))
      } else {
        setNotice('No se encontró la dirección. Marque el punto a mano en el mapa o escriba la latitud y la longitud.')
      }
    } catch (caught) {
      setError(caught instanceof ApiValidationError ? (caught.firstError('address') ?? caught.message) : geoErrorMessage(caught))
    } finally {
      setIsSearching(false)
    }
  }

  return (
    <div className="flex flex-col gap-3">
      <p className="text-xs text-muted-foreground">
        Opcional. Si no marca el punto, la sede se crea igual y el sistema sugerirá uno para que lo confirme después.
      </p>
      <div className="flex flex-wrap gap-2">
        <Button type="button" variant="outline" size="sm" disabled={!canSuggest || isSearching} onClick={() => void suggest()}>
          Sugerir punto en el mapa
        </Button>
        {!open && (
          <Button type="button" variant="ghost" size="sm" disabled={disabled} onClick={() => setOpen(true)}>
            Marcar el punto a mano
          </Button>
        )}
        {value && (
          <Button type="button" variant="ghost" size="sm" disabled={disabled} onClick={() => setPoint(null)}>
            Quitar el punto
          </Button>
        )}
      </div>
      {!canSuggest && !disabled && <p className="text-xs text-muted-foreground">Escriba la dirección y elija el municipio para sugerir el punto.</p>}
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

      {open && (
        <>
          {candidates.length > 1 && (
            <fieldset className="flex flex-col gap-1 text-sm">
              <legend className="mb-1 font-medium">Coincidencias encontradas</legend>
              {candidates.map((candidate, index) => (
                <label key={`${candidate.latitude},${candidate.longitude},${index}`} className="flex items-center gap-2">
                  <input
                    type="radio"
                    name="new-branch-candidate"
                    checked={value?.latitude === candidate.latitude && value?.longitude === candidate.longitude}
                    onChange={() => setPoint({ latitude: candidate.latitude, longitude: candidate.longitude })}
                  />
                  {candidate.label ?? `${candidate.latitude.toFixed(6)}, ${candidate.longitude.toFixed(6)}`}
                </label>
              ))}
            </fieldset>
          )}
          <GeoMap
            ariaLabel="Ubicación de la nueva sede"
            editablePoint={value}
            onEditablePointChange={setPoint}
            onMapClick={setPoint}
            center={value ? null : center}
            zoom={value ? 16 : 12}
          />
          <p className="text-xs text-muted-foreground">Arrastre el marcador o haga clic en el mapa para mover el punto.</p>
          <div className="flex flex-wrap gap-3">
            <div className="flex flex-col gap-1">
              <Label htmlFor="newBranchLatitude">Latitud</Label>
              <Input
                id="newBranchLatitude"
                type="number"
                step="any"
                min={-90}
                max={90}
                className="w-36"
                disabled={disabled}
                value={latitudeInput}
                onChange={(event) => handleInputs(event.target.value, longitudeInput)}
              />
            </div>
            <div className="flex flex-col gap-1">
              <Label htmlFor="newBranchLongitude">Longitud</Label>
              <Input
                id="newBranchLongitude"
                type="number"
                step="any"
                min={-180}
                max={180}
                className="w-36"
                disabled={disabled}
                value={longitudeInput}
                onChange={(event) => handleInputs(latitudeInput, event.target.value)}
              />
            </div>
          </div>
          {attribution && <p className="text-[11px] text-muted-foreground">{attribution}</p>}
        </>
      )}
    </div>
  )
}
