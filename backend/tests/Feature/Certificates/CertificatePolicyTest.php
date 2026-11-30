<?php

use App\Models\Certificate;
use App\Models\Organization;
use App\Models\User;
use App\Policies\CertificatePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CertificateScenario;

// Spec 021 (T009; research R10, FR-017, FR-007, FR-014, FR-015, FR-020,
// RN-188, D-CER-04): quién ve y quién actúa sobre un certificado.
//   - Ve (con `certificates.read`): el gestor emisor (también borradores),
//     el staff, el Subgestor (emitidos y revocados), el generador (desde que
//     le quedó disponible) y su matriz directa (RN-188, solo lectura).
//   - Lo demás: 404 idéntico (denyAsNotFound); quien ve y no puede, 403.

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    // G1, sin Subgestor: borrador del caso directo y emitido (disponible) del de dos gestores.
    $this->draft = $this->s->certificate($this->s->direct);
    $this->available = $this->s->certificate($this->s->twoGestors, ['issued']);
    // G2, con Subgestor S: por habilitar.
    $this->pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);
});

/** null = permitido; si no, el código HTTP de la negación. */
function cer21Inspect(User $actor, string $ability, Certificate $certificate): ?int
{
    $response = Gate::forUser($actor)->inspect($ability, $certificate);

    return $response->allowed() ? null : ($response->status() ?? 403);
}

/** @return list<string> */
function cer21Actors(): array
{
    return [
        'gestorAdmin', 'gestorOperations', 'gestorTechnician', 'gestorLogistics', 'gestorDriver', 'gestor2Admin',
        'subgestorAdmin', 'subgestorLogistics', 'subgestorOperations', 'subgestorDriver',
        'generatorAdmin', 'generatorOperations', 'generator2Admin', 'parentAdmin', 'carrierAdmin', 'strangerAdmin', 'staff',
    ];
}

test('spec 021 FR-017 R10: visibilidad por perspectiva', function (string $certificateKey, array $visibleTo) {
    $certificate = $this->{$certificateKey};

    foreach (cer21Actors() as $actorKey) {
        expect(Gate::forUser($this->s->{$actorKey})->allows('view', $certificate))
            ->toBe(in_array($actorKey, $visibleTo, true), "{$actorKey} sobre {$certificateKey}");
    }
})->with([
    'borrador: solo el gestor emisor (con read) y el staff' => ['draft', ['gestorAdmin', 'gestorOperations', 'gestorTechnician', 'gestorLogistics', 'staff']],
    'emitido sin Subgestor: gestor, generador G1, su matriz y staff' => ['available', ['gestorAdmin', 'gestorOperations', 'gestorTechnician', 'gestorLogistics', 'generatorAdmin', 'generatorOperations', 'parentAdmin', 'staff']],
    'por habilitar: gestor, Subgestor y staff; G2 todavía no' => ['pending', ['gestorAdmin', 'gestorOperations', 'gestorTechnician', 'gestorLogistics', 'subgestorAdmin', 'subgestorLogistics', 'subgestorOperations', 'staff']],
]);

test('spec 021 R10: applyVisibility (SQL) coincide con isVisibleTo (memoria) para todos los actores', function () {
    $habilitado = $this->s->certificate($this->s->chainCase(), ['pendingEnablement', 'available']);
    $revocado = $this->s->certificate($this->s->zeroKgCase(), ['revoked']);
    $retenido = $this->s->certificate($this->s->chainCase(), ['pendingEnablement']);
    $retenido->forceFill(['delivery_status' => Certificate::DELIVERY_RETAINED])->save();
    $all = collect([$this->draft, $this->available, $this->pending, $habilitado, $revocado, $retenido->fresh()]);

    foreach (cer21Actors() as $actorKey) {
        $actor = $this->s->{$actorKey};
        $sql = Certificate::query()->visibleTo($actor)->orderBy('id')->pluck('id')->all();
        $memory = $all->filter(fn (Certificate $certificate) => CertificatePolicy::isVisibleTo($actor, $certificate))->pluck('id')->sort()->values()->all();

        expect($sql)->toBe($memory, $actorKey);
    }
});

test('spec 021 FR-014: al habilitarse, el generador G2 lo ve; retenido o con corrección pedida, no', function () {
    expect(Gate::forUser($this->s->generator2Admin)->allows('view', $this->pending))->toBeFalse();

    foreach ([Certificate::DELIVERY_RETAINED, Certificate::DELIVERY_CORRECTION_REQUESTED] as $status) {
        $this->pending->forceFill(['delivery_status' => $status])->save();
        expect(Gate::forUser($this->s->generator2Admin)->allows('view', $this->pending->fresh()))->toBeFalse($status);
    }

    $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_AVAILABLE, 'made_available_at' => now(), 'made_available_by' => $this->s->subgestorAdmin->id])->save();

    expect(Gate::forUser($this->s->generator2Admin)->allows('view', $this->pending->fresh()))->toBeTrue();
});

test('spec 021 US3-7: el revocado que estuvo disponible lo sigue viendo el generador y su matriz', function () {
    $revoked = $this->s->certificate($this->s->zeroKgCase(), ['revoked']);

    expect(Gate::forUser($this->s->generatorAdmin)->allows('view', $revoked))->toBeTrue()
        ->and(Gate::forUser($this->s->parentAdmin)->allows('view', $revoked))->toBeTrue()
        ->and(Gate::forUser($this->s->strangerAdmin)->allows('view', $revoked))->toBeFalse();
});

test('spec 021 FR-005 Clarification 29: editar el borrador lo hacen ADMINISTRADOR, OPERACIONES, TECNICO_AMBIENTAL y LOGÍSTICA del gestor', function () {
    foreach (['gestorAdmin', 'gestorOperations', 'gestorTechnician', 'gestorLogistics'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'edit', $this->draft))->toBeNull($actorKey);
    }

    // Ven el borrador y no pueden: 403. CONDUCTOR (sin permiso) y staff.
    foreach (['gestorDriver', 'staff'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'edit', $this->draft))->toBe(403, $actorKey);
    }

    foreach (['subgestorAdmin', 'generatorAdmin', 'parentAdmin', 'carrierAdmin', 'strangerAdmin', 'gestor2Admin'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'edit', $this->draft))->toBe(404, $actorKey);
    }
});

// Spec 029 (FR-002): firman quienes tienen el permiso de alguna casilla (ADMINISTRADOR, OPERACIONES, LOGÍSTICA,
// DIRECCION_PLANTA); el Técnico ambiental ya no.
test('spec 021 FR-007 spec 029 FR-002: firmar el borrador lo hacen ADMINISTRADOR, OPERACIONES y LOGÍSTICA del gestor; el Técnico no', function () {
    foreach (['gestorAdmin', 'gestorOperations', 'gestorLogistics'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'issue', $this->draft))->toBeNull($actorKey);
    }

    // Ven el borrador y no pueden: 403. TÉCNICO (sin permiso de casilla), CONDUCTOR (sin permiso) y staff.
    foreach (['gestorTechnician', 'gestorDriver', 'staff'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'issue', $this->draft))->toBe(403, $actorKey);
    }

    // No lo ven: 404 idéntico.
    foreach (['subgestorAdmin', 'generatorAdmin', 'parentAdmin', 'carrierAdmin', 'strangerAdmin', 'gestor2Admin'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'issue', $this->draft))->toBe(404, $actorKey);
    }
});

test('spec 021 FR-009: un emitido no se edita ni se firma (403), aunque el actor podría sobre un borrador', function (string $ability) {
    expect(cer21Inspect($this->s->gestorAdmin, $ability, $this->available))->toBe(403)
        ->and(CertificatePolicy::mayEditIgnoringState($this->s->gestorAdmin, $this->available))->toBeTrue()
        ->and(CertificatePolicy::mayEditIgnoringState($this->s->gestorLogistics, $this->available))->toBeTrue()
        ->and(CertificatePolicy::mayIssueIgnoringState($this->s->gestorAdmin, $this->available))->toBeTrue()
        ->and(CertificatePolicy::mayIssueIgnoringState($this->s->gestorTechnician, $this->available))->toBeFalse();
})->with(['edit', 'issue']);

// Spec 029: quienes firman alguna casilla y gestionan certificados.
test('spec 021 FR-015 Clarification 29 spec 029: responder la corrección lo hacen quienes firman (ADMINISTRADOR, OPERACIONES, LOGÍSTICA)', function () {
    $correction = $this->s->certificate($this->s->chainCase(), ['pendingEnablement']);
    $correction->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    $correction = $correction->fresh();

    foreach (['gestorAdmin', 'gestorOperations', 'gestorLogistics'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'answerCorrection', $correction))->toBeNull($actorKey);
    }

    expect(cer21Inspect($this->s->gestorTechnician, 'answerCorrection', $correction))->toBe(403);
});

test('spec 021 R10: una organización inactiva no actúa, aunque siga viendo', function () {
    $this->s->gestor->forceFill(['is_active' => false])->save();
    $this->s->subgestor->forceFill(['is_active' => false])->save();
    $admin = $this->s->gestorAdmin->fresh();
    $subgestor = $this->s->subgestorAdmin->fresh();

    expect(Gate::forUser($admin)->allows('view', $this->draft))->toBeTrue()
        ->and(cer21Inspect($admin, 'edit', $this->draft))->toBe(403)
        ->and(cer21Inspect($admin, 'issue', $this->draft))->toBe(403)
        ->and(cer21Inspect($admin, 'revoke', $this->available))->toBe(403)
        ->and(cer21Inspect($subgestor, 'enable', $this->pending))->toBe(403);
});

test('spec 021 FR-014: habilitar, retener y pedir corrección los hace el Subgestor (ADMINISTRADOR, OPERACIONES, LOGÍSTICA) por habilitar; habilitar y pedir corrección también retenido', function (string $ability) {
    foreach (['subgestorAdmin', 'subgestorOperations', 'subgestorLogistics'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, $ability, $this->pending))->toBeNull($actorKey);
    }

    if ($ability !== 'retain') {
        $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_RETAINED])->save();
        expect(cer21Inspect($this->s->subgestorAdmin, $ability, $this->pending->fresh()))->toBeNull();
    }

    // El gestor y el staff ven y no pueden; el CONDUCTOR del Subgestor no tiene el permiso.
    foreach (['gestorAdmin', 'staff', 'subgestorDriver'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, $ability, $this->pending))->toBe(403, $actorKey);
    }

    // El generador G2 todavía no lo ve: 404.
    expect(cer21Inspect($this->s->generator2Admin, $ability, $this->pending))->toBe(404);
})->with(['enable', 'retain', 'requestCorrection']);

test('spec 021 FR-014: sobre uno ya disponible o con corrección pedida, el Subgestor recibe 403 (el servicio responde INVALID_DELIVERY_STATE)', function (string $ability) {
    $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    $pending = $this->pending->fresh();

    expect(cer21Inspect($this->s->subgestorAdmin, $ability, $pending))->toBe(403)
        ->and(CertificatePolicy::mayDeliverIgnoringState($this->s->subgestorAdmin, $pending))->toBeTrue()
        ->and(CertificatePolicy::mayDeliverIgnoringState($this->s->subgestorDriver, $pending))->toBeFalse()
        ->and(CertificatePolicy::mayDeliverIgnoringState($this->s->gestorAdmin, $pending))->toBeFalse();
})->with(['enable', 'retain', 'requestCorrection']);

test('spec 021 FR-014: retener exige PENDING_ENABLEMENT; sobre uno ya retenido el Subgestor recibe 403 y permissions.retain=false', function () {
    $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_RETAINED])->save();
    $retained = $this->pending->fresh();

    expect(cer21Inspect($this->s->subgestorAdmin, 'retain', $retained))->toBe(403)
        ->and(cer21Inspect($this->s->subgestorAdmin, 'enable', $retained))->toBeNull()
        ->and(cer21Inspect($this->s->subgestorAdmin, 'requestCorrection', $retained))->toBeNull();

    $this->actingAs($this->s->subgestorAdmin)->getJson("/api/admin/certificates/{$retained->uuid}")
        ->assertOk()
        ->assertJsonPath('data.permissions.retain', false)
        ->assertJsonPath('data.permissions.enable', true)
        ->assertJsonPath('data.permissions.request_correction', true)
        ->assertJsonPath('data.permissions.answer_correction', false);
});

test('spec 021 R10: sin Subgestor nadie habilita (el emitido ya está disponible)', function () {
    expect(cer21Inspect($this->s->gestorAdmin, 'enable', $this->available))->toBe(403)
        ->and(cer21Inspect($this->s->carrierAdmin, 'enable', $this->available))->toBe(404);
});

test('spec 021 FR-015 Clarification 26: el gestor responde una corrección pedida; el Subgestor no', function () {
    expect(cer21Inspect($this->s->gestorAdmin, 'answerCorrection', $this->pending))->toBe(403);

    $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    $pending = $this->pending->fresh();

    foreach (['gestorAdmin', 'gestorOperations', 'gestorLogistics'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'answerCorrection', $pending))->toBeNull($actorKey);
    }

    expect(cer21Inspect($this->s->subgestorAdmin, 'answerCorrection', $pending))->toBe(403)
        ->and(cer21Inspect($this->s->staff, 'answerCorrection', $pending))->toBe(403)
        ->and(cer21Inspect($this->s->generator2Admin, 'answerCorrection', $pending))->toBe(404)
        ->and(CertificatePolicy::mayAnswerCorrectionIgnoringState($this->s->gestorAdmin, $this->available))->toBeTrue();
});

test('spec 021 FR-020 D-CER-04: revoca el ADMINISTRADOR del gestor emisor y el ADMINISTRADOR de EcoLink', function () {
    $staffOperations = actorWithSeededRoles(['OPERACIONES'], $this->s->platform->id);

    expect(cer21Inspect($this->s->gestorAdmin, 'revoke', $this->available))->toBeNull()
        ->and(cer21Inspect($this->s->staff, 'revoke', $this->available))->toBeNull()
        ->and(cer21Inspect($this->s->staff, 'revoke', $this->pending))->toBeNull()
        ->and(cer21Inspect($staffOperations, 'revoke', $this->available))->toBe(403)
        ->and(cer21Inspect($this->s->gestorOperations, 'revoke', $this->available))->toBe(403)
        ->and(cer21Inspect($this->s->gestorTechnician, 'revoke', $this->available))->toBe(403)
        ->and(cer21Inspect($this->s->subgestorAdmin, 'revoke', $this->pending))->toBe(403)
        ->and(cer21Inspect($this->s->generatorAdmin, 'revoke', $this->available))->toBe(403)
        ->and(cer21Inspect($this->s->parentAdmin, 'revoke', $this->available))->toBe(403)
        ->and(cer21Inspect($this->s->gestor2Admin, 'revoke', $this->available))->toBe(404)
        ->and(cer21Inspect($this->s->strangerAdmin, 'revoke', $this->available))->toBe(404);
});

// Spec 029 (FR-009): ya no hay vencidos; uno emitido hace años se revoca.
test('spec 021 FR-020 spec 029 FR-009: no se revoca un borrador ni un revocado (403; el servicio responde NOT_ISSUED); uno emitido hace años sí', function () {
    $revoked = $this->s->certificate($this->s->zeroKgCase(), ['revoked']);

    expect(cer21Inspect($this->s->gestorAdmin, 'revoke', $this->draft))->toBe(403)
        ->and(cer21Inspect($this->s->gestorAdmin, 'revoke', $revoked))->toBe(403);

    $this->travel(5)->years();
    $this->travel(1)->days();
    $expired = $this->available->fresh();

    expect(cer21Inspect($this->s->gestorAdmin->fresh(), 'revoke', $expired))->toBeNull()
        ->and(CertificatePolicy::mayRevokeIgnoringState($this->s->gestorAdmin, $expired))->toBeTrue()
        ->and(CertificatePolicy::mayRevokeIgnoringState($this->s->gestorOperations, $expired))->toBeFalse();
});

test('spec 021 FR-019: descargan el PDF quienes ven un emitido; un borrador o uno no disponible responde 404', function () {
    foreach (['gestorAdmin', 'gestorLogistics', 'generatorAdmin', 'parentAdmin', 'staff'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'download', $this->available))->toBeNull($actorKey);
    }

    foreach (['subgestorAdmin', 'gestorAdmin', 'staff'] as $actorKey) {
        expect(cer21Inspect($this->s->{$actorKey}, 'download', $this->pending))->toBeNull($actorKey);
    }

    expect(cer21Inspect($this->s->generator2Admin, 'download', $this->pending))->toBe(404)
        ->and(cer21Inspect($this->s->gestorAdmin, 'download', $this->draft))->toBe(404)
        ->and(cer21Inspect($this->s->carrierAdmin, 'download', $this->available))->toBe(404)
        ->and(cer21Inspect($this->s->strangerAdmin, 'download', $this->available))->toBe(404)
        ->and(cer21Inspect($this->s->gestorDriver, 'download', $this->available))->toBe(403);
});

test('spec 021 RN-188: la matriz ve en solo lectura los de su hija directa, no los de una nieta ni actúa', function () {
    $grandchild = Organization::factory()->create(['parent_organization_id' => $this->s->generator2->id]);
    $this->s->generator2->forceFill(['parent_organization_id' => $this->s->parent->id])->save();
    $grandchildCertificate = $this->s->certificate($this->s->chainCase(), ['issued'], ['generator_organization_id' => $grandchild->id, 'subgestor_organization_id' => null]);

    expect(Gate::forUser($this->s->parentAdmin)->allows('view', $grandchildCertificate))->toBeFalse()
        ->and(Gate::forUser($this->s->parentAdmin)->allows('view', $this->available))->toBeTrue();

    foreach (['edit', 'issue', 'enable', 'retain', 'requestCorrection', 'answerCorrection', 'revoke'] as $ability) {
        expect(cer21Inspect($this->s->parentAdmin, $ability, $this->available))->toBe(403, $ability);
    }
});

test('spec 021 R10: findVisibleOrFail responde el mismo 404 para inexistente, mal formado y no visible', function () {
    $attempts = [
        [(string) Str::uuid(), $this->s->gestorAdmin],
        ['no-es-un-uuid', $this->s->gestorAdmin],
        [$this->draft->uuid, $this->s->strangerAdmin],
        [$this->draft->uuid, $this->s->generatorAdmin],
        [$this->pending->uuid, $this->s->generator2Admin],
        [$this->available->uuid, $this->s->carrierAdmin],
    ];

    foreach ($attempts as [$uuid, $actor]) {
        try {
            Certificate::findVisibleOrFail($uuid, $actor);
            $this->fail("Se esperaba 404 para {$uuid}");
        } catch (HttpException $exception) {
            expect($exception->getStatusCode())->toBe(404)
                ->and($exception->getMessage())->toBe(Certificate::NOT_FOUND_MESSAGE);
        }
    }

    expect(Certificate::findVisibleOrFail($this->available->uuid, $this->s->parentAdmin)->id)->toBe($this->available->id);
});
