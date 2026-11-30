<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use App\Notifications\Contracts\InboxNotification;
use App\Services\Notifications\InboxNotifier;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;

/**
 * Avisar a una ORGANIZACIÓN, no a un usuario concreto: resuelve los usuarios
 * activos con el permiso indicado y, si ninguno tiene un correo alcanzable,
 * cae al correo de la organización.
 *
 * El respaldo existe porque un Generador recién autoprovisionado por Carga
 * Masiva nace con un correo placeholder sintético
 * (`{username}@sin-correo.invalid`) que siempre rebota. Desde la spec 001
 * (FR-012) la carga masiva ya no genera ese correo: el administrador nace
 * invitado con el correo de la organización; el respaldo sigue sirviendo a
 * los usuarios creados antes. El `email` de la organización es obligatorio al crearla justamente
 * para poder servir de respaldo.
 *
 * AVISO: `GeneratorGestorRelationshipController`/
 * `GeneratorSubgestorRelationshipController` tienen su PROPIA copia de esta
 * lógica, anterior (2026-08-13) y con un respaldo más estrecho: solo caen al
 * correo de la organización si había usuarios y TODOS eran inalcanzables --
 * si no hay ninguno, no envían nada. Aquí el respaldo cubre también ese caso,
 * que es el que importa cuando el destinatario no tiene todavía usuarios con
 * el permiso. No se retrofitan esos dos controllers desde aquí para no
 * cambiarles el comportamiento de forma silenciosa; unificarlos es un cambio
 * aparte.
 *
 * Spec 022 (research R2, FR-007): si la notificación es también de bandeja
 * (`InboxNotification`), la reciben TODOS los usuarios activos con el
 * permiso, incluidos los de correo placeholder; el respaldo al correo de la
 * organización no tiene equivalente en la bandeja. `$inbox = false` lo
 * omite cuando el punto de envío ya entregó la bandeja a otros destinatarios
 * (p. ej. `ConciliationAgreed` al proponente). Un fallo de la bandeja nunca
 * afecta el correo (FR-004).
 */
class OrganizationNotifier
{
    public static function notify(int $organizationId, string $permissionCode, Notification $notification, bool $inbox = true): void
    {
        self::notifyAny($organizationId, [$permissionCode], $notification, $inbox);
    }

    /**
     * Spec 029 (I2; avisos repetidos): como `notify()`, a quienes tienen
     * ALGUNO de los permisos, una sola vez por usuario: un correo y una
     * entrega de bandeja (con el primer permiso de la lista que tiene).
     * Al correo de la organización solo si ninguno es alcanzable.
     *
     * @param  list<string>  $permissionCodes
     */
    public static function notifyAny(int $organizationId, array $permissionCodes, Notification $notification, bool $inbox = true): void
    {
        $permissionCodes = array_values(array_unique($permissionCodes));

        if ($inbox && $notification instanceof InboxNotification) {
            if (count($permissionCodes) === 1) {
                InboxNotifier::deliverToOrganization($organizationId, $permissionCodes[0], $notification);
            } else {
                InboxNotifier::deliverToOrganizationAny($organizationId, $permissionCodes, $notification);
            }
        }

        $recipients = collect($permissionCodes)
            ->flatMap(fn (string $permissionCode) => User::activeUsersInOrganizationWithPermission($organizationId, $permissionCode))
            ->unique('id')
            ->reject(fn (User $user) => UserProvisioningService::hasPlaceholderEmail($user))
            ->values();

        if ($recipients->isNotEmpty()) {
            NotificationFacade::send($recipients, $notification);

            return;
        }

        $organization = Organization::query()->find($organizationId);

        // Sin correo de organización (dato legado, anterior a que fuera
        // obligatorio) no se envía nada: no hay a dónde.
        if ($organization?->email !== null) {
            NotificationFacade::route('mail', $organization->email)->notify($notification);
        }
    }
}
