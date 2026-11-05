<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Database\Factories\WasteTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

// esquema-bd: waste_types (catálogo global "Tipo de Residuo", L-41 -- ver
// database/seeders/WasteTypeSeeder.php). Sin tenant_organization_id: solo
// ADMINISTRADOR gestiona el catálogo.
#[Fillable([
    'code', 'name', 'description', 'is_system', 'is_active',
])]
class WasteType extends Model
{
    /** @use HasFactory<WasteTypeFactory> */
    use HasFactory, HasUuid, SoftDeletes;

    /**
     * Id memoizado del tipo `PREAPPROVED` (/code-review de la spec 004,
     * 2026-11-04): `Waste::isPreapprovedReference()` lo consulta en cada
     * autorización. `??=` no guarda un `null` (si el tipo todavía no existe
     * se vuelve a consultar), y se invalida al guardar o borrar cualquier
     * tipo. No se usa `once()`: memoizaría también el `null`.
     */
    private static ?int $preapprovedTypeId = null;

    protected static function booted(): void
    {
        static::saved(fn () => static::flushPreapprovedTypeId());
        static::deleted(fn () => static::flushPreapprovedTypeId());
    }

    public static function preapprovedTypeId(): ?int
    {
        return static::$preapprovedTypeId ??= static::query()->where('code', 'PREAPPROVED')->value('id');
    }

    public static function flushPreapprovedTypeId(): void
    {
        static::$preapprovedTypeId = null;
    }

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
