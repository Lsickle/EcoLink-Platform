// ---- Spec 021 (T037, contracts/api.md §9, FR-023–FR-025): verificación
// pública del QR del certificado.
//
// SIN sesión: `credentials: 'omit'` (ni cookie de sesión ni XSRF), sin el
// ciclo `/sanctum/csrf-cookie` de `apiFetch` -- es un GET público, fuera de
// `auth:sanctum`, que cualquiera abre desde el QR. No se manda la cookie aunque
// quien escanea tenga sesión en EcoLink: la respuesta debe ser la misma para
// todos (y así el limitador `certificate-verify` cuenta por IP, no por usuario).
//
// 404 (token inexistente, mal formado o borrador; cuerpo idéntico
// `{"message":"No se encontró el certificado."}`, sin cookies) ->
// `CertificateNotFoundError` con el mensaje propio de la pantalla (no se
// depende del cuerpo); 429 -> `RateLimitError`.
import { RateLimitError, apiUrl } from '../../lib/api-client'

/** Spec 029 (contracts §5): ya no existe `EXPIRED`. */
export type PublicCertificateStatus = 'VALID' | 'REVOKED' | 'REPLACED'

export type PublicCertificateItem = {
  waste_name: string
  quantity_kg: string
  treated_from: string | null
  treated_until: string | null
}

/** §9 200: datos mínimos (sin NIT, direcciones, contactos ni nombres de personas). */
export type PublicCertificateVerification = {
  certificate_code: string
  status: PublicCertificateStatus
  issued_at: string
  /** Spec 029 (Clarification 10): emisión `dd/mm/aaaa hh:mm` en hora de Bogotá. */
  issued_at_label?: string
  generator_name: string
  gestor_name: string
  items: PublicCertificateItem[]
  /** Solo en REPLACED: URL pública de la versión emitida vigente. */
  replaced_by_url: string | null
}

export class CertificateNotFoundError extends Error {
  constructor(message = 'No encontramos un certificado con este código de verificación.') {
    super(message)
    this.name = 'CertificateNotFoundError'
  }
}

const DEFAULT_RETRY_AFTER_SECONDS = 60

export async function verifyCertificate(token: string): Promise<PublicCertificateVerification> {
  const trimmed = token.trim()
  if (trimmed === '') throw new CertificateNotFoundError()

  const response = await fetch(apiUrl(`/api/public/certificates/verify/${encodeURIComponent(trimmed)}`), {
    method: 'GET',
    credentials: 'omit',
    headers: { Accept: 'application/json' },
  })

  if (response.status === 404) throw new CertificateNotFoundError()

  if (response.status === 429) {
    const retryAfter = Number.parseInt(response.headers.get('Retry-After') ?? '', 10)
    throw new RateLimitError(Number.isFinite(retryAfter) ? retryAfter : DEFAULT_RETRY_AFTER_SECONDS)
  }

  const body = await response.json().catch(() => null)

  if (!response.ok || !body) {
    throw new Error('No pudimos verificar el certificado en este momento. Intenta de nuevo más tarde.')
  }

  // §9: objeto plano (`PublicCertificateResource::$wrap = null`); se tolera
  // también `data` por si cambia el envoltorio.
  return (body.data ?? body) as PublicCertificateVerification
}
