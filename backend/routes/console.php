<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Hallazgo Baja (especialista-seguridad, 2026-07-13, revisión de
// PasswordRecoveryController): higiene de datos -- purga filas expiradas
// de `password_reset_tokens` (comando nativo de Laravel). Laravel 13 no usa
// app/Console/Kernel.php; la programación vive en este archivo.
Schedule::command('auth:clear-resets')->daily();

// Retención de 90 días para invitation_requests REJECTED (decisión explícita
// del usuario del proyecto, revisión de seguridad del mecanismo de
// invitación, 2026-07-14) -- ver PurgeRejectedInvitationsCommand.
Schedule::command('invitations:purge-rejected')->daily();

// Spec 001 (research R10.4, FR-026): los jobs fallidos guardan el payload de
// la notificación (cifrado, ver UserInvitationNotification); se borran a los
// 7 días (168 h) para no conservar enlaces de invitación más que su vigencia
// por defecto.
Schedule::command('queue:prune-failed --hours=168')->daily();

// Spec 001 (T038, FR-018, SC-005, research R3, R10.8): borra los archivos de
// las cargas masivas a los 30 días, los huérfanos del disco y los temporales
// -- ver PurgeBulkImportFilesCommand.
Schedule::command('bulk-imports:purge-files')->daily();

// Spec 022 (FR-015, research R7): borra las notificaciones de la bandeja
// leídas o archivadas hace más de 30 días -- ver PruneInboxNotifications.
Schedule::command('notifications:prune-inbox')->daily();

// Spec 024 (research R1, FR-002): cierra como fallidos los intentos de correo
// sin confirmación de más de 15 minutos -- ver CloseStaleMailAttempts.
Schedule::command('notifications:close-stale-mail')->everyFifteenMinutes();

// Spec 024 (research R6, FR-006): borra el historial de correos de más de 12
// meses con su evidencia -- ver PruneMailHistory.
Schedule::command('notifications:prune-mail-history')->daily();
