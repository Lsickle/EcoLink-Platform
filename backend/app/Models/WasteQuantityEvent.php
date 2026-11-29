<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 028 (data-model `waste_quantity_events`; research R5; FR-023): un
 * cambio de una cantidad del resumen de un residuo de solicitud o de un lote
 * recibido, con el valor anterior y el nuevo, el proceso que lo causó (o la
 * corrección manual con su motivo), quién y cuándo. Solo inserción (trigger);
 * lo escribe `WasteQuantityLedger`.
 */
class WasteQuantityEvent extends Model
{
    public const UPDATED_AT = null;

    public const SUBJECT_REQUEST_ITEM = 'REQUEST_ITEM';

    public const SUBJECT_RECEIVED_LOT = 'RECEIVED_LOT';

    public const STAGE_INITIAL = 'INITIAL';

    public const STAGE_LOADED = 'LOADED';

    public const STAGE_UNLOADED = 'UNLOADED';

    public const STAGE_CONCILIATED = 'CONCILIATED';

    public const STAGE_DISTRIBUTED = 'DISTRIBUTED';

    public const STAGE_TREATED = 'TREATED';

    public const STAGE_CERTIFIED = 'CERTIFIED';

    public const STAGE_DELIVERED = 'DELIVERED';

    /** Etapa => columna del resumen. */
    public const STAGE_COLUMNS = [
        self::STAGE_INITIAL => 'initial_kg',
        self::STAGE_LOADED => 'loaded_kg',
        self::STAGE_UNLOADED => 'unloaded_kg',
        self::STAGE_CONCILIATED => 'conciliated_kg',
        self::STAGE_DISTRIBUTED => 'distributed_kg',
        self::STAGE_TREATED => 'treated_kg',
        self::STAGE_CERTIFIED => 'certified_kg',
        self::STAGE_DELIVERED => 'delivered_kg',
    ];

    public const SOURCE_SERVICE_REQUEST = 'SERVICE_REQUEST';

    public const SOURCE_COLLECTION = 'COLLECTION';

    public const SOURCE_RECEPTION_CLOSE = 'RECEPTION_CLOSE';

    public const SOURCE_CONCILIATION = 'CONCILIATION';

    public const SOURCE_DISTRIBUTION_CONFIRM = 'DISTRIBUTION_CONFIRM';

    public const SOURCE_DISTRIBUTION_ANNUL = 'DISTRIBUTION_ANNUL';

    public const SOURCE_TREATMENT = 'TREATMENT';

    public const SOURCE_BALANCE_CLOSURE = 'BALANCE_CLOSURE';

    public const SOURCE_CERTIFICATE_ISSUE = 'CERTIFICATE_ISSUE';

    public const SOURCE_CERTIFICATE_REVOKE = 'CERTIFICATE_REVOKE';

    public const SOURCE_HANDLING_CHANGE = 'HANDLING_CHANGE';

    public const SOURCE_MANUAL = 'MANUAL';

    public const SOURCE_BACKFILL = 'BACKFILL';

    /** Spec 027 (FR-012, research R4): entrega a otro gestor desde el almacenamiento. */
    public const SOURCE_STORAGE = 'STORAGE';

    protected function casts(): array
    {
        return [
            'old_kg' => 'decimal:3',
            'new_kg' => 'decimal:3',
            'source_ref' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
