<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteBulkImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Spec 018 (data-model, research R1, R3, R4, R6, R7): carga masiva de
 * Residuos procesada en segundo plano, una fila por archivo aceptado. Mismo
 * diseño que `GeneratorBulkImport` (spec 001), con tabla propia.
 *
 * `status` avanza QUEUED -> PROCESSING -> COMPLETED | FAILED (finales). El
 * estado, el cursor (`next_row_index`), los contadores, los errores de
 * parseo, el motivo de fallo y las marcas de tiempo solo los escribe el
 * proceso con forceFill o UPDATE condicional: no van en $fillable.
 *
 * La API solo expone `uuid`, nunca `id`.
 */
#[Fillable([
    'uploader_organization_id', 'acting_organization_id', 'created_by',
    'original_filename', 'file_sha256', 'file_size_bytes', 'storage_disk', 'stored_path',
    'request_ip', 'request_user_agent',
])]
class WasteBulkImport extends Model
{
    /** @use HasFactory<WasteBulkImportFactory> */
    use HasFactory, HasUuid;

    public const STATUS_QUEUED = 'QUEUED';

    public const STATUS_PROCESSING = 'PROCESSING';

    public const STATUS_COMPLETED = 'COMPLETED';

    public const STATUS_FAILED = 'FAILED';

    /** @var list<string> */
    public const FINAL_STATUSES = [self::STATUS_COMPLETED, self::STATUS_FAILED];

    /**
     * FR-010 (aclaración 1), SC-006: mismo mensaje del 404 para una carga
     * inexistente y para una que el actor no puede ver. El mismo texto de la
     * spec 001.
     */
    public const NOT_FOUND_MESSAGE = GeneratorBulkImport::NOT_FOUND_MESSAGE;

    /** FR-011: el historial muestra las cargas de los últimos 30 días. */
    public const RECENT_DAYS = 30;

    /** Defaults de la base, para que el modelo recién creado los refleje. */
    protected $attributes = [
        'status' => self::STATUS_QUEUED,
        'next_row_index' => 0,
        'processed_rows' => 0,
        'created_count' => 0,
        'error_count' => 0,
        'parse_errors' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'file_size_bytes' => 'integer',
            'total_rows' => 'integer',
            'total_valid_rows' => 'integer',
            'next_row_index' => 'integer',
            'processed_rows' => 'integer',
            'created_count' => 'integer',
            'error_count' => 'integer',
            'failed_at_row' => 'integer',
            'parse_errors' => 'array',
            'file_purged_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL_STATUSES, true);
    }

    /**
     * @return HasMany<WasteBulkImportItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(WasteBulkImportItem::class)->orderBy('row_index');
    }

    /**
     * Residuos creados: el detalle por residuo del resultado (FR-006).
     *
     * @return HasMany<WasteBulkImportItem, $this>
     */
    public function resultItems(): HasMany
    {
        return $this->hasMany(WasteBulkImportItem::class)
            ->where('outcome', WasteBulkImportItem::OUTCOME_CREATED)
            ->orderBy('excel_row');
    }

    /**
     * Ítems con error de fila, que el resultado mezcla con `parse_errors`.
     *
     * @return HasMany<WasteBulkImportItem, $this>
     */
    public function errorItems(): HasMany
    {
        return $this->hasMany(WasteBulkImportItem::class)
            ->where('outcome', WasteBulkImportItem::OUTCOME_ERROR)
            ->orderBy('excel_row');
    }

    /**
     * FR-010 (aclaración 1, R4): la carga por uuid si el actor la puede ver
     * (`WasteBulkImportPolicy::view()`); si no existe, el uuid está mal
     * formado o no es visible, el mismo 404.
     */
    public static function findVisibleOrFail(User $actor, string $uuid): self
    {
        $import = Str::isUuid($uuid) ? self::query()->where('uuid', $uuid)->first() : null;

        if ($import === null || ! Gate::forUser($actor)->allows('view', $import)) {
            abort(404, self::NOT_FOUND_MESSAGE);
        }

        return $import;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function actingOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'acting_organization_id');
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function uploaderOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'uploader_organization_id');
    }

    /**
     * FR-011: cargas de los últimos 30 días.
     *
     * @param  Builder<WasteBulkImport>  $query
     */
    public function scopeRecent(Builder $query): void
    {
        $query->where('created_at', '>=', now()->subDays(self::RECENT_DAYS));
    }
}
