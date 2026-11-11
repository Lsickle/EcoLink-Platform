<?php

namespace App\Notifications;

use RuntimeException;

/**
 * Spec 013 (R5.4): los bytes del PDF en el disco no coinciden con
 * `files.file_hash_sha256`. El correo no sale; el destinatario ya quedó
 * FAILED con `INTEGRITY_MISMATCH`.
 */
class ManifestLoadIntegrityMismatch extends RuntimeException {}
