<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Spec 001 (research R10.6): el ítem de un grupo de la carga masiva ya estaba
 * registrado al confirmar su transacción. Revierte lo del grupo para que la
 * carga lo trate como "ya procesado" y lo salte.
 *
 * Spec 018 (research R1): la carga de Residuos la usa igual por fila.
 */
final class GroupAlreadyRecorded extends RuntimeException {}
