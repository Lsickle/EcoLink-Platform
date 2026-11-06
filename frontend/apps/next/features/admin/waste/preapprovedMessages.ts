// Textos del uso de un tratamiento preaprobado (spec 004, FR-017b/FR-017c).
// Describen el comportamiento real del backend (`usePreapprovedMatch()` y
// `WasteController::submit()`): la aprobación técnica se hereda. Spec 008
// (FR-006, T013): la herencia crea una evaluación directa, sin Subgestor, así
// que el residuo queda Aprobado; ya no existe la aprobación final. Ninguno
// debe decir que el Gestor tiene que confirmar la solicitud.

// Sugerencia usada con el residuo en Borrador: solo deja elegido el
// tratamiento; la herencia ocurre al declarar (200 `{ waste, inherited: false }`).
export const PREAPPROVED_CHOSEN_MESSAGE =
  'Tratamiento elegido. Al declarar, el residuo heredará la aprobación técnica y quedará Aprobado, listo para usarse en Solicitudes de Servicio.'

// Sugerencia usada con el residuo ya declarado (DEC/REV): hereda en el momento
// (201 `{ treatment_approval, inherited: true }`).
export const PREAPPROVED_INHERITED_MESSAGE =
  'La aprobación técnica quedó heredada del tratamiento preaprobado y el residuo quedó Aprobado: ya puede usarse en Solicitudes de Servicio.'
