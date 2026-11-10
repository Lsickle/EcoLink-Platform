<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use App\Services\Geo\Data\GeoPoint;
use Database\Factories\BranchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd: branches (Sede). El DDL de esquema-bd documenta una FK
// `location_id -> locations` que no se replica aquí -- `locations` nunca
// existió (D-P01, reemplazada por `addresses` polimórfica); en su lugar se
// usan FKs geográficas directas y opcionales (country/department/
// municipality/locality), decisión confirmada en el plan de este lote.
//
// `environmental_license`/`license_expiration_date` es un solo campo
// genérico, no separado por tipo de licencia: la etiqueta se relabela en
// el frontend según el business_role de la organización dueña (Reg. RESPEL
// si Generador, Lic. Transporte si Transportador) -- no hay necesidad de
// columnas separadas por tipo.
// `created_by`/`updated_by` en el Fillable a propósito -- mismo criterio que
// `Organization`/`Role`: siempre se fijan server-side desde
// `$request->user()->id` en BranchController, nunca como input del cliente.
// `is_primary` NO está en el Fillable a propósito: solo lo escribe
// `BranchPrimaryService`, que mantiene la regla de una principal por
// organización.
//
// Spec 012b (FR-001 a FR-006, research R6.1): las columnas de ubicación
// (`latitude`, `longitude`, `location_*`, `suggested_*`) tampoco van en el
// Fillable, mismo criterio: solo las escribe `BranchGeolocationService`
// (sugerir, confirmar, volver a por confirmar) con `forceFill()` sobre una
// lista blanca. Así `PUT /branches/{id}` nunca las acepta (FR-006).
#[Fillable([
    'organization_id', 'branch_type_id', 'code', 'name', 'status',
    'country_id', 'department_id', 'municipality_id', 'locality_id',
    'address', 'phone', 'email', 'environmental_license',
    'license_expiration_date', 'operational_capacity_kg',
    'operational_capacity_liters', 'operational_capacity_m3', 'observations',
    'is_active', 'created_by', 'updated_by',
])]
class Branch extends Model
{
    /** @use HasFactory<BranchFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    /** Spec 012b (data-model "Estados de la ubicación"). */
    public const LOCATION_NONE = 'NONE';

    public const LOCATION_PENDING = 'PENDING';

    public const LOCATION_CONFIRMED = 'CONFIRMED';

    public const SOURCE_SUGGESTED = 'SUGGESTED';

    public const SOURCE_MANUAL = 'MANUAL';

    public const SUGGESTION_FOUND = 'FOUND';

    public const SUGGESTION_NOT_FOUND = 'NOT_FOUND';

    public const SUGGESTION_FAILED = 'FAILED';

    /**
     * Spec 012b (FR-024, D9/D10, research R7): las coordenadas NUNCA salen por
     * la serialización genérica (`toArray()`), que usan vistas de otras
     * organizaciones (p. ej. la planta enmascarada del Generador). Cada
     * presenter que puede mostrarlas agrega `location` explícitamente.
     *
     * @var list<string>
     */
    protected $hidden = [
        'latitude', 'longitude', 'location_status', 'location_source', 'location_confirmed_by',
        'location_confirmed_by_organization_id', 'location_confirmed_at', 'suggested_latitude',
        'suggested_longitude', 'location_suggested_at', 'location_suggestion_status',
        'location_suggestion_provider', 'location_suggestion_precision', 'location_version',
    ];

    /**
     * Spec 012b (FR-004, B2): firma de los campos que forman la consulta al
     * buscador (dirección, municipio, departamento). Su cambio devuelve la
     * sede a "por confirmar"; la localidad no entra en la consulta, así que
     * cambiarla sola no la invalida (revisión 2026-11-10).
     */
    public function addressSignature(): string
    {
        return sha1(json_encode([trim((string) $this->address), $this->municipality_id, $this->department_id]));
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_primary' => 'boolean',
            'license_expiration_date' => 'date',
            'operational_capacity_kg' => 'decimal:2',
            'operational_capacity_liters' => 'decimal:2',
            'operational_capacity_m3' => 'decimal:2',
            'latitude' => 'float',
            'longitude' => 'float',
            'suggested_latitude' => 'float',
            'suggested_longitude' => 'float',
            'location_confirmed_at' => 'datetime',
            'location_suggested_at' => 'datetime',
            'location_version' => 'integer',
        ];
    }

    /** Spec 012b (FR-003): solo una coordenada confirmada cuenta para km y optimización. */
    public function hasConfirmedLocation(): bool
    {
        return $this->location_status === self::LOCATION_CONFIRMED && $this->latitude !== null && $this->longitude !== null;
    }

    /** Spec 012b (FR-003, P1): el punto confirmado, o null (una `PENDING` con punto anterior NO cuenta). */
    public function confirmedPoint(): ?GeoPoint
    {
        return $this->hasConfirmedLocation() ? new GeoPoint((float) $this->latitude, (float) $this->longitude) : null;
    }

    /** Spec 012b (FR-006): la confirmó la organización dueña (prevalece). */
    public function isLocationConfirmedByOwner(): bool
    {
        return $this->location_status === self::LOCATION_CONFIRMED
            && $this->location_confirmed_by_organization_id !== null
            && (int) $this->location_confirmed_by_organization_id === (int) $this->organization_id;
    }

    /**
     * Objeto `location` estándar de la API (contracts/api.md): lat/lng solo
     * con `CONFIRMED`; nunca `suggested_*` ni datos de confirmación.
     *
     * @return array{status: string, latitude: float|null, longitude: float|null}
     */
    public function locationPayload(): array
    {
        $confirmed = $this->hasConfirmedLocation();

        return [
            'status' => $this->location_status ?? self::LOCATION_NONE,
            'latitude' => $confirmed ? (float) $this->latitude : null,
            'longitude' => $confirmed ? (float) $this->longitude : null,
        ];
    }

    /** Spec 012b (US6): Solicitudes de Cargue de la sede (conteo en "Sedes por confirmar"). */
    public function serviceRequests(): HasMany
    {
        return $this->hasMany(WasteServiceRequest::class);
    }

    /** Spec 012b (FR-001): quién confirmó la ubicación. */
    public function locationConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'location_confirmed_by');
    }

    public function locationConfirmedByOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'location_confirmed_by_organization_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function branchType(): BelongsTo
    {
        return $this->belongsTo(BranchType::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function municipality(): BelongsTo
    {
        return $this->belongsTo(Municipality::class);
    }

    public function locality(): BelongsTo
    {
        return $this->belongsTo(Locality::class);
    }

    /**
     * esquema-bd: users.branch_id -- usuarios asignados operativamente a
     * esta sede (tab "Usuarios" de Branch, BranchController::users()).
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * esquema-bd: branches.created_by/updated_by (auditoría estándar) --
     * mismo patrón que Organization::createdBy()/updatedBy().
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * esquema-bd: organization_contacts (D-P02 / L-08) -- contactos
     * acotados a ESTA sede concreta (`branch_id`), solo los vínculos
     * activos (`is_active=true`, mismo criterio de revocación que
     * `OrganizationBusinessRole`/`role_permissions`).
     */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Person::class, 'organization_contacts', 'branch_id', 'contact_id')
            ->using(OrganizationContact::class)
            ->withPivot(['id', 'organization_id', 'position_title', 'relationship_type', 'is_primary', 'start_date', 'is_active'])
            ->wherePivot('is_active', true);
    }

    /**
     * Spec 005 (FR-001): residuos de la organización que NO se generan en
     * esta sede. La ausencia de fila = el residuo aplica aquí.
     */
    public function excludedWastes(): BelongsToMany
    {
        return $this->belongsToMany(Waste::class, 'branch_waste_exclusions')
            ->withPivot(['id', 'organization_id', 'created_by'])
            ->withTimestamps();
    }

    /**
     * Eje de aislamiento tenant-vs-platform-staff (mismo criterio y misma
     * firma que `Role::isAccessibleBy()`/`Organization::hasCapability()`
     * doc): una sede SIEMPRE pertenece a una organización concreta, sin el
     * caso "NULL = global" que sí aplica a `Role`/`Permission`.
     */
    public function isAccessibleBy(User $actor): bool
    {
        return $actor->isPlatformStaff() || $this->organization_id === $actor->tenant_organization_id;
    }
}
