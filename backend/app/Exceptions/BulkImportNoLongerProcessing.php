<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * B1 (revisión de seguridad de la spec 018, 2026-11-21): la carga masiva dejó
 * de estar en PROCESSING (p. ej. `failed()` de otro intento la pasó a FAILED)
 * mientras un bloque solapado seguía escribiendo. Revierte la fila o el grupo
 * en curso y corta el bloque, sin registrarlo como error de fila.
 */
final class BulkImportNoLongerProcessing extends RuntimeException {}
