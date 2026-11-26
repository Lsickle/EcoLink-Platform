<?php

use App\Models\InboxNotification;
use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteServiceRequest;
use App\Models\WasteTreatmentApproval;
use App\Notifications\CertificateAvailableNotification;
use App\Notifications\CertificateCorrectionAnsweredNotification;
use App\Notifications\CertificateCorrectionRequestedNotification;
use App\Notifications\CertificatePendingEnablementNotification;
use App\Notifications\CollectionRemovedByGeneratorNotification;
use App\Notifications\CollectionScheduleNotification;
use App\Notifications\ConciliationAgreedNotification;
use App\Notifications\ConciliationAwaitingResponseNotification;
use App\Notifications\ServiceRequestDecidedNotification;
use App\Notifications\ServiceRequestIntermediaryApprovedNotification;
use App\Notifications\ServiceRequestSubmittedNotification;
use App\Notifications\WasteEvaluationAssignedNotification;
use App\Notifications\WasteEvaluationDeclinedNotification;
use App\Notifications\WasteEvaluationRequestedNotification;
use App\Notifications\WasteIntermediaryTechnicalPendingNotification;
use App\Notifications\WasteRejectedNotification;
use App\Notifications\WeightDistributionPendingNotification;
use App\Services\OrganizationNotifier;
use Database\Seeders\NotificationEventSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// Spec 022 (T008, US2; FR-005, FR-007, research R2): cada aviso que pasa por
// `OrganizationNotifier` deja además una notificación a cada usuario activo
// de la organización con el permiso (también con correo placeholder), con el
// permiso, el texto y la ruta. El correo no cambia.

/** Detalle de certificado como el de `CertificateNotification::detailsFor()`. */
function inboxCertificateDetails(): array
{
    return [
        'uuid' => '5f0c2b1e-0000-4000-8000-000000000021',
        'certificate_code' => 'CER-2026-000004',
        'service_request_code' => 'SOL-ABC123',
        'generator' => 'Generador Uno',
        'branch' => 'Sede Norte',
        'gestor' => 'Gestor Planta Norte',
        'issued_at' => null,
        'version_number' => 2,
        'delivery_event_id' => 77,
    ];
}

function inboxConciliationDetails(): array
{
    return [
        'uuid' => '5f0c2b1e-0000-4000-8000-000000000019',
        'reference_number' => 'CNC-2026-000003',
        'route_code' => 'REC-0001',
        'treatment' => 'Incineración',
        'gestor' => 'Gestor Planta Norte',
        'quantity_kg' => '95.500',
        'organization' => 'Transportes Sur',
        'proposal_id' => 41,
    ];
}

/**
 * [aviso, permiso, código, href, texto que debe aparecer]
 *
 * @return array<string, Closure(): array{0: object, 1: string, 2: string, 3: string, 4: string}>
 */
function inboxPermissionCases(): array
{
    return [
        'solicitud enviada' => function () {
            $request = WasteServiceRequest::factory()->create(['request_code' => 'SOL-ENV001']);

            return [new ServiceRequestSubmittedNotification($request, 'Generador Uno', 2), 'service_requests.evaluate', 'service_request.submitted', "/admin/service-requests/{$request->id}", 'Generador Uno le envió la Solicitud de Cargue SOL-ENV001.'];
        },
        'aprobada por el Subgestor' => function () {
            $request = WasteServiceRequest::factory()->create(['request_code' => 'SOL-INT001']);
            $request->forceFill(['intermediary_decided_at' => now()])->save();

            return [new ServiceRequestIntermediaryApprovedNotification($request, 'Subgestor Centro'), 'service_requests.evaluate', 'service_request.intermediary_approved', "/admin/service-requests/{$request->id}", 'Subgestor Centro aprobó la Solicitud de Cargue SOL-INT001.'];
        },
        'solicitud aprobada' => function () {
            $request = WasteServiceRequest::factory()->create(['request_code' => 'SOL-APR001']);
            $request->forceFill(['decided_at' => now()])->save();

            return [new ServiceRequestDecidedNotification($request, 'Gestor Uno', true), 'service_requests.read', 'service_request.approved', "/admin/service-requests/{$request->id}", 'Gestor Uno aprobó la Solicitud de Cargue SOL-APR001.'];
        },
        'solicitud rechazada sin el motivo' => function () {
            $request = WasteServiceRequest::factory()->create(['request_code' => 'SOL-RCH001']);
            $request->forceFill(['decided_at' => now(), 'rejection_reason' => 'Motivo secreto de Ana Pérez'])->save();

            return [new ServiceRequestDecidedNotification($request, 'Gestor Uno', false, 'Motivo secreto de Ana Pérez'), 'service_requests.read', 'service_request.rejected', "/admin/service-requests/{$request->id}", 'Gestor Uno rechazó la Solicitud de Cargue SOL-RCH001.'];
        },
        'cancelada por el Generador' => fn () => [
            new CollectionRemovedByGeneratorNotification(['route_id' => 9, 'route_code' => 'REC-0009', 'request_code' => 'SOL-CAN001', 'generator_name' => 'Generador Uno', 'in_route' => false]),
            'transport_schedules.update', 'collection.removed_by_generator', '/admin/collection-routes/9', 'Generador Uno canceló la Solicitud de Cargue SOL-CAN001, que estaba en el recorrido REC-0009.',
        ],
        'recolección programada sin el conductor' => fn () => [
            new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_CONFIRMED, ['service_request_id' => 5, 'request_code' => 'SOL-PRG001', 'carrier_name' => 'Transportes Sur', 'date' => 'lunes', 'window' => '08:00', 'plate' => 'ABC123', 'driver' => 'Juan Conductor', 'items' => ['Aceite: 10 KG']]),
            'service_requests.read', 'collection.scheduled', '/admin/service-requests/5', 'Ya está programada la recolección de su Solicitud de Cargue SOL-PRG001 con Transportes Sur.',
        ],
        'recolección reprogramada' => fn () => [
            new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_UPDATED, ['service_request_id' => 5, 'request_code' => 'SOL-PRG001', 'carrier_name' => 'Transportes Sur', 'date' => null, 'window' => null, 'plate' => null, 'driver' => null, 'items' => [], 'changes' => ['Fecha']]),
            'service_requests.read', 'collection.rescheduled', '/admin/service-requests/5', 'Cambió la recolección de su Solicitud de Cargue SOL-PRG001.',
        ],
        'recolección retirada' => fn () => [
            new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_REMOVED, ['service_request_id' => 5, 'request_code' => 'SOL-PRG001', 'carrier_name' => 'Transportes Sur', 'date' => null, 'window' => null, 'plate' => null, 'driver' => null, 'items' => []]),
            'service_requests.read', 'collection.removed', '/admin/service-requests/5', 'La recolección de su Solicitud de Cargue SOL-PRG001 se retiró del recorrido',
        ],
        'recolección cancelada sin el motivo' => fn () => [
            new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_CANCELLED, ['service_request_id' => 5, 'request_code' => 'SOL-PRG001', 'carrier_name' => 'Transportes Sur', 'date' => null, 'window' => null, 'plate' => null, 'driver' => null, 'items' => [], 'reason' => 'Motivo secreto de Ana Pérez']),
            'service_requests.read', 'collection.cancelled', '/admin/service-requests/5', 'Se canceló el recorrido que iba a recoger los residuos de su Solicitud de Cargue SOL-PRG001.',
        ],
        'no recogido sin el motivo' => fn () => [
            new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_NOT_COLLECTED, ['service_request_id' => 5, 'request_code' => 'SOL-PRG001', 'carrier_name' => 'Transportes Sur', 'date' => null, 'window' => null, 'plate' => null, 'driver' => null, 'items' => [], 'reason' => 'Motivo secreto de Ana Pérez']),
            'service_requests.read', 'collection.not_collected', '/admin/service-requests/5', 'Los residuos de su Solicitud de Cargue SOL-PRG001 no se recogieron',
        ],
        'reasignación de varios servicios' => fn () => [
            new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_REASSIGNED, ['carrier_name' => 'Transportes Sur', 'reception_cancelled' => false, 'services' => [
                ['service_request_id' => 5, 'request_code' => 'SOL-PRG001', 'driver' => 'Juan Conductor', 'assistant' => 'Ana Pérez', 'plate' => 'ABC123', 'items' => [], 'changes' => ['Conductor']],
                ['service_request_id' => 6, 'request_code' => 'SOL-PRG002', 'driver' => 'Juan Conductor', 'assistant' => null, 'plate' => 'ABC123', 'items' => [], 'changes' => ['Conductor']],
            ]]),
            'service_requests.read', 'collection.reassigned', '/admin/service-requests', 'Cambió el transporte de la recolección de: SOL-PRG001, SOL-PRG002.',
        ],
        'evaluación solicitada' => function () {
            $waste = Waste::factory()->create(['code' => 'RES-0001', 'name' => 'Aceite usado']);
            $evaluation = WasteEvaluationRequest::factory()->create(['waste_id' => $waste->id]);

            return [new WasteEvaluationRequestedNotification($waste, 'Generador Uno', false, $evaluation), 'treatment_approvals.evaluate', 'waste_evaluation.requested', "/admin/evaluation-requests/{$evaluation->id}", 'Generador Uno le pidió evaluar el residuo Aceite usado (RES-0001).'];
        },
        'tratamiento asignado al reenvío' => function () {
            $waste = Waste::factory()->create(['name' => 'Lodos de pintura']);
            Waste::query()->whereKey($waste->id)->update(['code' => null]);
            $waste->refresh();
            $root = WasteEvaluationRequest::factory()->create(['waste_id' => $waste->id]);
            $child = WasteEvaluationRequest::factory()->create(['waste_id' => $waste->id, 'parent_request_id' => $root->id]);

            return [new WasteEvaluationAssignedNotification($waste, 'Gestor Uno', 'Incineración', $child), 'treatment_approvals.create', 'waste_evaluation.assigned', "/admin/evaluation-requests/{$root->id}", 'Gestor Uno asignó el tratamiento Incineración al residuo Lodos de pintura, que usted le reenvió.'];
        },
        'evaluación declinada al Generador sin el motivo' => function () {
            $waste = Waste::factory()->create(['code' => 'RES-0002', 'name' => 'Baterías']);
            $evaluation = WasteEvaluationRequest::factory()->create(['waste_id' => $waste->id]);

            return [new WasteEvaluationDeclinedNotification($waste, 'Gestor Uno', 'Motivo secreto de Ana Pérez', false, $evaluation), 'wastes.update', 'waste_evaluation.declined', "/admin/wastes/{$waste->id}", 'Gestor Uno declinó la evaluación del residuo Baterías (RES-0002).'];
        },
        'aprobación técnica pendiente' => function () {
            test()->seed([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RespelStatusSeeder::class]);
            $approval = WasteTreatmentApproval::factory()->create();
            $waste = $approval->waste;
            $waste->forceFill(['code' => 'RES-0003', 'name' => 'Aceite dieléctrico'])->save();

            return [new WasteIntermediaryTechnicalPendingNotification($waste, 'Gestor Uno', 'Incineración', $approval), 'treatment_approvals.evaluate', 'waste.intermediary_technical_pending', "/admin/treatment-approvals/{$approval->id}", 'Gestor Uno aprobó técnicamente el tratamiento Incineración del residuo Aceite dieléctrico (RES-0003).'];
        },
        'residuo rechazado sin el motivo' => function () {
            $waste = Waste::factory()->create(['code' => 'RES-0004', 'name' => 'Solventes']);

            return [new WasteRejectedNotification($waste, 'Gestor Uno', 'Motivo secreto de Ana Pérez'), 'wastes.update', 'waste.rejected', "/admin/wastes/{$waste->id}", 'Gestor Uno pidió corregir el residuo Solventes (RES-0004), que volvió a Borrador.'];
        },
        'conciliación por responder' => fn () => [
            new ConciliationAwaitingResponseNotification(inboxConciliationDetails()), 'conciliations.manage', 'conciliation.awaiting_response',
            '/admin/conciliations/5f0c2b1e-0000-4000-8000-000000000019', 'La conciliación de peso CNC-2026-000003 espera la respuesta de su organización.',
        ],
        'conciliación acordada' => fn () => [
            new ConciliationAgreedNotification(inboxConciliationDetails()), 'conciliations.manage', 'conciliation.agreed',
            '/admin/conciliations/5f0c2b1e-0000-4000-8000-000000000019', 'la conciliación de peso CNC-2026-000003 quedó acordada.',
        ],
        'descargue por distribuir' => fn () => [
            new WeightDistributionPendingNotification(['uuid' => '5f0c2b1e-0000-4000-8000-000000000020', 'route_code' => 'REC-0007', 'plant' => 'Planta Norte', 'receiving_organization' => 'Gestor Uno', 'weighed_at' => null, 'total_base_kg' => '100.000']),
            'weight_distributions.manage', 'weight_distribution.pending', '/admin/weight-distributions/5f0c2b1e-0000-4000-8000-000000000020', 'Un descargue del recorrido REC-0007 espera que distribuya el peso entre los generadores.',
        ],
        'certificado por habilitar' => fn () => [new CertificatePendingEnablementNotification(inboxCertificateDetails()), 'certificates.manage', 'certificate.pending_enablement', '/admin/certificates/5f0c2b1e-0000-4000-8000-000000000021', 'El certificado CER-2026-000004 de Gestor Planta Norte espera que lo habilite'],
        'certificado disponible' => fn () => [new CertificateAvailableNotification(inboxCertificateDetails()), 'certificates.read', 'certificate.available', '/admin/certificates/5f0c2b1e-0000-4000-8000-000000000021', 'Ya puede consultar el certificado CER-2026-000004 de Gestor Planta Norte.'],
        'corrección pedida' => fn () => [new CertificateCorrectionRequestedNotification(inboxCertificateDetails()), 'certificates.manage', 'certificate.correction_requested', '/admin/certificates/5f0c2b1e-0000-4000-8000-000000000021', 'Le pidieron corregir el certificado CER-2026-000004.'],
        'corrección respondida' => fn () => [new CertificateCorrectionAnsweredNotification(inboxCertificateDetails()), 'certificates.manage', 'certificate.correction_answered', '/admin/certificates/5f0c2b1e-0000-4000-8000-000000000021', 'Gestor Planta Norte respondió la corrección del certificado CER-2026-000004.'],
    ];
}

beforeEach(function () {
    $this->seed(NotificationEventSeeder::class);
});

test('spec 022 FR-005 FR-007: el aviso por permiso llega a la bandeja de cada usuario activo con el permiso y el correo sigue igual', function (Closure $case) {
    Notification::fake();
    [$notification, $permission, $code, $href, $text] = $case();

    $organization = Organization::factory()->create();
    $reachable = inboxUserWithPermission($organization, $permission);
    $placeholder = inboxUserWithPermission($organization, $permission, ['email' => 'carga.'.Str::random(6).'@sin-correo.invalid']);
    $withoutPermission = User::factory()->create(['tenant_organization_id' => $organization->id]);

    OrganizationNotifier::notify($organization->id, $permission, $notification);

    // El correo: solo al alcanzable, como siempre.
    Notification::assertSentTo($reachable, $notification::class);
    Notification::assertNotSentTo($placeholder, $notification::class);

    $rows = InboxNotification::query()->with('event')->get();
    expect($rows->pluck('user_id')->sort()->values()->all())->toBe(collect([$reachable->id, $placeholder->id])->sort()->values()->all());

    foreach ($rows as $row) {
        expect($row->event->code)->toBe($code)
            ->and($row->permission_code)->toBe($permission)
            ->and($row->tenant_organization_id)->toBe($organization->id)
            ->and($row->href)->toBe($href)
            ->and($row->body)->toContain($text)
            ->and($row->title.' '.$row->body)->not->toContain('Ana Pérez')
            ->and($row->title.' '.$row->body)->not->toContain('Juan Conductor')
            ->and($row->title.' '.$row->body)->not->toContain('Motivo secreto')
            ->and($row->title.' '.$row->body)->not->toContain('ABC123');
    }

    expect(InboxNotification::query()->where('user_id', $withoutPermission->id)->exists())->toBeFalse();
})->with(inboxPermissionCases());

test('spec 022 FR-007: sin usuarios con el permiso no hay bandeja aunque el correo caiga a la organización', function () {
    Notification::fake();
    $organization = Organization::factory()->create(['email' => 'contacto@generador.test']);
    $notification = new CertificateAvailableNotification(inboxCertificateDetails());

    OrganizationNotifier::notify($organization->id, 'certificates.read', $notification);

    Notification::assertSentOnDemand(CertificateAvailableNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'contacto@generador.test');
    expect(InboxNotification::query()->count())->toBe(0);
});

test('spec 022 Clarification 10: la organización matriz no recibe los avisos de su hija', function () {
    Notification::fake();
    $parent = Organization::factory()->create();
    $child = Organization::factory()->create(['parent_organization_id' => $parent->id]);
    $parentUser = inboxUserWithPermission($parent, 'certificates.read');
    $childUser = inboxUserWithPermission($child, 'certificates.read');

    OrganizationNotifier::notify($child->id, 'certificates.read', new CertificateAvailableNotification(inboxCertificateDetails()));

    expect(InboxNotification::query()->pluck('user_id')->all())->toBe([$childUser->id])
        ->and(InboxNotification::query()->where('user_id', $parentUser->id)->exists())->toBeFalse();
});

test('spec 022 US2 escenario independiente: enviar una solicitud deja la notificación al evaluador del destinatario y a nadie más', function () {
    scrSeedCatalogs();
    $scenario = scrScenario();
    $evaluator = scrUser($scenario['counterparty']->id, 'ADMINISTRADOR');
    $sameOrganizationWithoutPermission = User::factory()->create(['tenant_organization_id' => $scenario['counterparty']->id]);
    $otherOrganization = scrUser(scrOrganization('GESTOR')->id, 'ADMINISTRADOR');

    $serviceRequest = scrSubmitted($scenario);

    $row = InboxNotification::query()->where('user_id', $evaluator->id)->with('event')->firstOrFail();
    expect($row->event->code)->toBe('service_request.submitted')
        ->and($row->permission_code)->toBe('service_requests.evaluate')
        ->and($row->href)->toBe("/admin/service-requests/{$serviceRequest->id}")
        ->and($row->body)->toContain($serviceRequest->request_code)
        ->and(InboxNotification::query()->whereIn('user_id', [$sameOrganizationWithoutPermission->id, $otherOrganization->id])->exists())->toBeFalse();
});
