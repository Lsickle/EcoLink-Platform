<?php

namespace App\Services\HomeSummary;

use App\Models\User;

/**
 * Spec 017 (research R1/R3, data-model "Tarjeta de resumen"): una tarjeta de
 * pendientes de Inicio. Declara su visibilidad (permiso del ítem del menú al
 * que lleva, módulo, audiencia y perspectiva de negocio) y calcula su número
 * con el MISMO alcance que el listado destino (R2, SC-002).
 *
 * Nunca devuelve nombres, documentos ni datos de terceros: solo números y
 * estados (FR-013).
 */
abstract class HomeSummaryCard
{
    /** Solo organizaciones cliente (nunca el personal de EcoLink, aclaración 1). */
    public const AUDIENCE_TENANT = 'tenant';

    /** Solo el personal de EcoLink (pendientes de plataforma, FR-015). */
    public const AUDIENCE_STAFF = 'staff';

    /** Código del grupo de las tarjetas de plataforma (no es un módulo del menú). */
    public const MODULE_PLATFORM = 'PLATAFORMA';

    /** Identificador estable, único en la respuesta. */
    abstract public function key(): string;

    /** Código del módulo del menú (`sidebar_modules.code`) o PLATAFORMA. */
    abstract public function module(): string;

    abstract public function label(): string;

    /**
     * Permisos del ítem del menú destino, en OR (como el sidebar). Lista
     * vacía: sin exigencia de permiso (p. ej. solo staff).
     *
     * @return list<string>
     */
    abstract public function permissions(): array;

    /**
     * Permisos que el usuario debe tener TODOS, además de uno de
     * {@see self::permissions()}. Lo usan las tarjetas de aprobar: el ítem del
     * menú solo pide ver la lista, pero la tarjeta "por aprobar" es para
     * quien puede decidir (spec 017, aclaración 18, US2-1).
     *
     * @return list<string>
     */
    public function requiredPermissions(): array
    {
        return [];
    }

    /** {@see self::AUDIENCE_TENANT} o {@see self::AUDIENCE_STAFF}. */
    abstract public function audience(): string;

    /**
     * Perspectiva de negocio (`business_roles.code`, en OR) que debe tener
     * activa la organización del usuario; NULL = sin exigencia.
     *
     * @return list<string>|null
     */
    public function businessRoles(): ?array
    {
        return null;
    }

    /** `$today` es la fecha calendario en la zona de la organización (Y-m-d). */
    abstract public function count(User $user, string $today): int;

    /**
     * Desglose opcional (FR-007). La suma de `count` debe ser igual a
     * {@see self::count()}; los que estén en cero se omiten en la respuesta.
     * `href` opcional (spec 019 FR-023): enlace propio de ese contador; sin
     * él, el contador es solo texto y lleva el enlace de la tarjeta.
     *
     * @return list<array{key: string, label: string, count: int, href?: string}>
     */
    public function breakdown(User $user, string $today): array
    {
        return [];
    }

    /** Ruta interna de la vista destino con su filtro (empieza por `/admin/`). */
    abstract public function href(User $user, string $today): string;

    /**
     * Número y desglose en una sola pasada. Las tarjetas con desglose lo
     * sobreescriben para no consultar dos veces.
     *
     * @return array{count: int, breakdown: list<array{key: string, label: string, count: int, href?: string}>}
     */
    public function measure(User $user, string $today): array
    {
        return ['count' => $this->count($user, $today), 'breakdown' => $this->breakdown($user, $today)];
    }
}
