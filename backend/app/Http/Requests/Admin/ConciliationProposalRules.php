<?php

namespace App\Http\Requests\Admin;

/**
 * Spec 019 (research R5 y R7, data-model §2 y §3, FR-005, FR-007, FR-017):
 * reglas comunes de una propuesta (abrir o contraproponer).
 *
 *   - `quantity_kg`: número ≥ 0 con hasta 3 decimales (NUMERIC(18,3)); el
 *     tope de 9.999.999 kg es el mismo del peso recibido de la spec 015.
 *   - `reason`: texto libre de 1 a 2000 caracteres (D-RCP-03); el middleware
 *     global `TrimStrings` lo recorta, así que solo espacios = vacío.
 *   - `evidence[]`: de 0 a 5 archivos PDF o imagen de hasta 10 MB (la misma
 *     lista y el mismo tamaño que `UNLOAD_RECEIPT`); el tipo se valida por
 *     contenido (`mimes`, fileinfo), no por el nombre.
 */
final class ConciliationProposalRules
{
    public const MAX_EVIDENCE = 5;

    public const MAX_EVIDENCE_KB = 10240;

    public const EVIDENCE_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'quantity_kg' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:9999999'],
            'reason' => ['required', 'string', 'max:2000'],
            'evidence' => ['sometimes', 'array', 'max:'.self::MAX_EVIDENCE],
            'evidence.*' => ['file', 'max:'.self::MAX_EVIDENCE_KB, 'mimes:'.implode(',', self::EVIDENCE_EXTENSIONS)],
        ];
    }
}
