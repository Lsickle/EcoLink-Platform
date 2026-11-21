<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CorrectInvitedEmailRequest;
use App\Http\Resources\GeneratorBulkImportItemResource;
use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use App\Models\Organization;
use App\Models\User;
use App\Models\UserInvitation;
use App\Notifications\InvitationRevokedNotification;
use App\Services\GeneratorBulkImportService;
use App\Services\TransportPersonnelUserLink;
use App\Services\UserProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Spec 001 (FR-023, aclaración 4, research R10.3; contrato
 * `PUT /api/admin/generators/bulk-imports/{uuid}/items/{row}/invited-email`):
 * corrige el correo de un administrador TODAVÍA PENDIENTE creado por una carga
 * masiva y le reemite la invitación a 30 días, con el contexto del correo
 * (FR-022). No pasa por la guarda de "último administrador": no desactiva a
 * nadie.
 *
 * - 404 si la carga no existe o no es visible para el actor (mismo cuerpo).
 * - 403 si es visible pero el actor no tiene el permiso
 *   (`GeneratorBulkImportPolicy::correctInvitedEmail()`).
 * - 422 si el administrador ya activó su cuenta, o el correo está en uso
 *   (mensaje único de FR-014). El rechazo se audita como
 *   `USER_INVITATION_EMAIL_CORRECTION_REJECTED` (revisión H4).
 * - Si el correo cambió, el anterior recibe `InvitationRevokedNotification`
 *   (aclaración 7).
 */
class GeneratorBulkImportInvitedEmailController extends Controller
{
    use LogsSecurityEvents;

    public const ALREADY_ACTIVE_MESSAGE = 'Este administrador ya activó su cuenta; ya no se puede corregir el correo.';

    public function update(CorrectInvitedEmailRequest $request, string $bulkImportUuid, int $row): JsonResponse
    {
        $actor = $request->user();
        // FR-008 (aclaración 6): misma regla de visibilidad y mismo 404 que el
        // show; una carga ajena responde igual que una inexistente.
        $bulkImport = GeneratorBulkImport::findVisibleOrFail($actor, $bulkImportUuid);

        Gate::authorize('correctInvitedEmail', $bulkImport);

        $newEmail = UserProvisioningService::normalizeEmail($request->validated('email'));
        $registeredBy = (string) Organization::query()->whereKey($bulkImport->acting_organization_id)->value('legal_name');

        // Revisión de seguridad H4: el motivo de un rechazo se anota aquí y se
        // audita FUERA de la transacción (que se revierte al rechazar).
        $rejection = null;

        try {
            [$item, $previousEmail] = DB::transaction(function () use ($bulkImport, $row, $newEmail, $actor, $request, $registeredBy, &$rejection) {
                $item = GeneratorBulkImportItem::query()
                    ->where('generator_bulk_import_id', $bulkImport->id)
                    ->where('first_row', $row)
                    ->where('outcome', GeneratorBulkImportItem::OUTCOME_CREATED)
                    ->whereNotNull('invited_user_id')
                    ->lockForUpdate()
                    ->first();

                if ($item === null) {
                    $this->notFound();
                }

                // Bloqueo del usuario: una aceptación concurrente de la
                // invitación y esta corrección no se cruzan. Orden fijo usuario
                // → invitación, igual que `InvitationController::accept()` y
                // `UserManagementController::deactivate()` (revisión H3).
                $admin = User::query()->with('status')->whereKey($item->invited_user_id)->lockForUpdate()->first();

                if ($admin === null) {
                    $this->notFound();
                }

                if ($admin->status?->code !== 'PENDING_ACTIVATION') {
                    $rejection = ['reason' => 'ALREADY_ACTIVE', 'user_id' => $admin->id, 'organization_id' => $item->organization_id];

                    throw ValidationException::withMessages(['email' => [self::ALREADY_ACTIVE_MESSAGE]]);
                }

                // FR-013 / FR-014: mismo mensaje que la carga. Se excluye al
                // propio administrador (volver a escribir su mismo correo
                // reemite la invitación).
                if (UserProvisioningService::isEmailInUse($newEmail, $admin->id)) {
                    $rejection = ['reason' => 'EMAIL_IN_USE', 'user_id' => $admin->id, 'organization_id' => $item->organization_id];

                    throw ValidationException::withMessages(['email' => [GeneratorBulkImportService::ROW_REJECTED_MESSAGE]]);
                }

                $previousEmail = (string) $admin->email;

                $admin->forceFill(['email' => $newEmail, 'updated_by' => $actor->id])->save();
                $admin->person?->forceFill(['email' => $newEmail])->save();
                $item->forceFill(['invited_email' => $newEmail])->save();

                // FR-023 / FR-025: la invitación vieja se anula y sale una
                // nueva de 30 días al correo corregido (la notificación se
                // encola después del commit).
                UserInvitation::deletePendingFor($admin);
                UserInvitation::issueFor($admin, $actor, GeneratorBulkImportService::INVITATION_TTL_DAYS, [
                    'generator_legal_name' => $item->legal_name,
                    'generator_tax_id' => $item->tax_id,
                    'registered_by' => $registeredBy,
                ]);

                $this->logSecurityEvent(
                    $request, 'USER_INVITATION_EMAIL_CORRECTED', 'SUCCESS',
                    "Correo del administrador invitado '{$admin->username}' corregido desde la carga masiva de Generadores; se reenvió la invitación.",
                    $actor,
                    [
                        'user_id' => $admin->id,
                        'organization_id' => $item->organization_id,
                        'bulk_import_id' => $bulkImport->uuid,
                        'row' => $item->first_row,
                        'previous_email' => TransportPersonnelUserLink::maskEmail($previousEmail),
                        'new_email' => TransportPersonnelUserLink::maskEmail($newEmail),
                        'source' => 'BULK_IMPORT',
                    ],
                );

                return [$item, $previousEmail];
            });
        } catch (ValidationException $exception) {
            if ($rejection !== null) {
                $this->logSecurityEvent(
                    $request, 'USER_INVITATION_EMAIL_CORRECTION_REJECTED', 'FAILURE',
                    'Corrección del correo de un administrador invitado rechazada desde la carga masiva de Generadores.',
                    $actor,
                    [
                        ...$rejection,
                        'bulk_import_id' => $bulkImport->uuid,
                        'row' => $row,
                        'attempted_email' => TransportPersonnelUserLink::maskEmail($newEmail),
                        'source' => 'BULK_IMPORT',
                    ],
                );
            }

            throw $exception;
        }

        // FR-023 (aclaración 7, revisión H4): el correo ANTERIOR se entera de
        // que su invitación se anuló, sin token y sin el correo nuevo. Si el
        // correo no cambió (solo se reemitió), no hay aviso.
        if (UserProvisioningService::normalizeEmail($previousEmail) !== $newEmail) {
            Notification::route('mail', $previousEmail)->notify(
                new InvitationRevokedNotification((string) $item->legal_name, (string) $item->tax_id, $registeredBy),
            );
        }

        $item->setRelation('bulkImport', $bulkImport);
        $item->load('invitedUser.status');

        return (new GeneratorBulkImportItemResource($item))->response();
    }

    /**
     * Mismo cuerpo para "no existe" y "no es visible" (FR-008), igual que
     * `GeneratorBulkImport::findVisibleOrFail()`.
     */
    private function notFound(): never
    {
        abort(404, GeneratorBulkImport::NOT_FOUND_MESSAGE);
    }
}
