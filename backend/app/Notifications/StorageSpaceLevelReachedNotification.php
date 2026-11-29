<?php

namespace App\Notifications;

use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxMessage;

/**
 * Spec 027 (research R6; FR-021, US8): un espacio de almacenamiento pasó a
 * amarillo o a rojo. Solo bandeja (sin correo; supuesto de la spec). Lleva el
 * espacio, el área, el piso, la sede, el nivel y el porcentaje; ningún dato de
 * generadores. Una clave por cruce (el movimiento que lo causó): si el espacio
 * baja y vuelve a cruzar, es otro aviso.
 *
 * @phpstan-type Details array{space_uuid: string, branch_id: int, movement_uuid: string, space_name: string, area_name: string, floor_name: string, branch_name: string, level: string, percent: string}
 */
final class StorageSpaceLevelReachedNotification implements InboxNotification
{
    public const EVENT = 'storage.space_level_reached';

    public const LEVEL_LABELS = ['YELLOW' => 'amarillo', 'RED' => 'rojo'];

    /** @param  Details  $details */
    public function __construct(public readonly array $details) {}

    public function toInbox(): InboxMessage
    {
        return new InboxMessage(
            eventCode: self::EVENT,
            params: [
                'space_name' => $this->details['space_name'],
                'area_name' => $this->details['area_name'],
                'floor_name' => $this->details['floor_name'],
                'branch_name' => $this->details['branch_name'],
                'level' => self::LEVEL_LABELS[$this->details['level']] ?? $this->details['level'],
                'percent' => $this->details['percent'],
            ],
            entityType: 'STORAGE_SPACE',
            entityUuid: $this->details['space_uuid'],
            href: '/admin/branches/'.$this->details['branch_id'].'/storage-inventory',
            eventKey: self::EVENT.':'.$this->details['space_uuid'].':'.$this->details['level'].':'.$this->details['movement_uuid'],
        );
    }
}
