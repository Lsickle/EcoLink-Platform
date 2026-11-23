<?php

namespace App\Policies;

use App\Models\ConciliationProposal;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Spec 019 (research R7): las evidencias de una propuesta se descargan con
 * `GET files/{file}/download`, que autoriza `view` sobre la entidad dueña
 * (`File::resolveEntity()`). Ver una propuesta es ver su conciliación.
 *
 * R4/H6 (T029, T034b; revisión de código, hallazgo 4): quien no es parte (ni
 * staff) recibe `denyAsNotFound()`, que `FileController` responde con el
 * mismo 404 de un archivo inexistente, tenga o no `conciliations.read`; la
 * parte (o el staff) sin el permiso recibe 403, como en el detalle.
 *
 * `update`/`delete` nunca se permiten: las propuestas y sus evidencias son de
 * solo inserción (FR-010); así `FileController::destroy()` responde 403 a las
 * partes y el mismo 404 a los demás.
 */
class ConciliationProposalPolicy
{
    private const READ_DENIED_MESSAGE = 'No tiene permiso para consultar conciliaciones.';

    private const IMMUTABLE_MESSAGE = 'Las evidencias de una conciliación no se modifican ni se borran.';

    public function view(User $actor, ConciliationProposal $proposal): Response
    {
        return $this->hiddenFrom($actor, $proposal)
            ?? ((new ConciliationPolicy)->view($actor, $proposal->conciliation) ? Response::allow() : Response::deny(self::READ_DENIED_MESSAGE));
    }

    public function update(User $actor, ConciliationProposal $proposal): Response
    {
        return $this->hiddenFrom($actor, $proposal) ?? Response::deny(self::IMMUTABLE_MESSAGE);
    }

    public function delete(User $actor, ConciliationProposal $proposal): Response
    {
        return $this->update($actor, $proposal);
    }

    /** 404 si el actor no es parte ni staff (o la propuesta no tiene conciliación). */
    private function hiddenFrom(User $actor, ConciliationProposal $proposal): ?Response
    {
        $conciliation = $proposal->conciliation;

        return $conciliation === null || ! ConciliationPolicy::isPartyOrStaff($actor, $conciliation)
            ? Response::denyAsNotFound()
            : null;
    }
}
