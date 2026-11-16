<?php

namespace App\Policies;

use App\Models\ManifestLoad;
use App\Models\User;

/**
 * Revisión de código spec 014 (hallazgo 6): lo que la autorización de un
 * manifiesto pregunta del actor -- permisos, alcance por asignación
 * (`seesOnlyAssigned`, ficha asignada al recorrido o a la programación
 * suelta), tripulación, Logística y si el manifiesto es un reemplazo o
 * admite la firma remota del transportador (spec 016, aclaración 5) --
 * calculado una sola vez por petición. `ManifestLoadPresenter` crea uno y lo
 * pasa a `ManifestLoadPolicy`, `ManifestLoad::captureModeFor()` y
 * `ManifestLoadSignatureService::carrierSignerPreview()`; sin él, cada
 * llamada crea el suyo (mismo resultado que antes).
 *
 * Solo memoriza dentro de un mismo objeto: no se guarda entre peticiones ni
 * se comparte entre actores o manifiestos (`for()` lo descarta si no
 * coinciden).
 */
final class ManifestLoadActorContext
{
    /** @var array<string, bool> */
    private array $memo = [];

    public function __construct(
        public readonly User $actor,
        public readonly ManifestLoad $manifest,
    ) {}

    /** El contexto dado si es del mismo actor y manifiesto; si no, uno nuevo. */
    public static function for(User $actor, ManifestLoad $manifest, ?self $context = null): self
    {
        return $context !== null && $context->actor->is($actor) && $context->manifest->is($manifest)
            ? $context
            : new self($actor, $manifest);
    }

    public function hasPermission(string $code): bool
    {
        return $this->remember("permission:{$code}", fn () => $this->actor->hasPermission($code));
    }

    /** `CollectionRoutePolicy::seesOnlyAssigned()`. */
    public function seesOnlyAssigned(): bool
    {
        return $this->remember('sees_only_assigned', fn () => CollectionRoutePolicy::seesOnlyAssigned($this->actor));
    }

    /** Ficha del actor asignada al recorrido o a la programación suelta del manifiesto. No mira permisos. */
    public function isAssigned(): bool
    {
        return $this->remember('assigned', fn () => ManifestLoadPolicy::isAssignedToManifest($this->actor, $this->manifest));
    }

    /** `ManifestLoadPolicy::withinAssignment()`. */
    public function withinAssignment(): bool
    {
        return ! $this->seesOnlyAssigned() || $this->isAssigned();
    }

    /**
     * Spec 016 (aclaración 7, R7): lectura -- `withinAssignment()` o, para
     * quien ve solo lo asignado, un manifiesto que firmó como transportador
     * (`ManifestLoadPolicy::signedAsPastCrew()`). No sirve para firmar.
     */
    public function withinReadScope(): bool
    {
        return $this->withinAssignment()
            || $this->remember('signed_as_past_crew', fn () => ManifestLoadPolicy::signedAsPastCrew($this->actor, $this->manifest));
    }

    /** `ManifestLoadPolicy::isCrewOf()`. */
    public function isCrew(): bool
    {
        return $this->hasPermission('transport_routes.read_assigned') && $this->isAssigned();
    }

    /** `ManifestLoadPolicy::isCarrierManager()`. */
    public function isCarrierManager(): bool
    {
        return $this->remember('carrier_manager', fn () => ManifestLoadPolicy::isCarrierManager($this->actor));
    }

    /** `ManifestLoad::isReplacement()`. */
    public function isReplacement(): bool
    {
        return $this->remember('replacement', fn () => $this->manifest->isReplacement());
    }

    /** Spec 016 (aclaración 5, R6): `ManifestLoad::allowsRemoteCarrierSignature()`. */
    public function allowsRemoteCarrierSignature(): bool
    {
        return $this->remember('remote_carrier_signature', fn () => $this->isReplacement() || $this->manifest->generatedBeforeReassignmentSegment());
    }

    /**
     * @param  callable(): bool  $compute
     */
    private function remember(string $key, callable $compute): bool
    {
        return $this->memo[$key] ??= $compute();
    }
}
