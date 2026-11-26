<?php

use App\Models\NotificationEvent;
use Database\Seeders\NotificationEventSeeder;

// Spec 022 (T004, data-model §1 y §3): catálogo de tipos de aviso sembrado por
// la plataforma, idempotente, con los tipos verificados en T002.

/** Tipos de data-model §3 (T002). */
const INBOX_EVENT_CODES = [
    'service_request.submitted', 'service_request.intermediary_approved', 'service_request.approved', 'service_request.rejected',
    'collection.removed_by_generator', 'collection.scheduled', 'collection.rescheduled', 'collection.removed', 'collection.cancelled',
    'collection.not_collected', 'collection.reassigned', 'crew.assigned', 'crew.unassigned', 'crew.changed',
    'unload_request.resources_changed', 'unload_request.lines_added', 'unload_request.lines_removed', 'unload_request.cancelled',
    'collection.additional_waste', 'waste_evaluation.requested', 'waste_evaluation.assigned', 'waste_evaluation.declined',
    'waste.intermediary_technical_pending', 'waste.rejected', 'relationship.created', 'conciliation.awaiting_response',
    'conciliation.agreed', 'reception.scheduled', 'reception.changed', 'reception.cancelled', 'manifest_load.signed',
    'weight_distribution.pending', 'certificate.pending_enablement', 'certificate.available', 'certificate.correction_requested',
    'certificate.correction_answered',
];

/**
 * Variables permitidas en los textos base (FR-002): códigos o números del
 * elemento, nombres de organizaciones y etiquetas cerradas.
 */
const INBOX_ALLOWED_VARIABLES = [
    'request_code', 'request_codes', 'request_number', 'route_code', 'reference_number', 'manifest_number', 'certificate_code', 'waste', 'treatment',
    'generator', 'subgestor', 'counterparty', 'carrier', 'requester', 'gestor', 'recipient', 'organization',
    'capacity', 'role',
];

test('spec 022 FR-005: siembra todos los tipos de aviso de data-model §3', function () {
    $this->seed(NotificationEventSeeder::class);

    expect(NotificationEvent::query()->pluck('code')->sort()->values()->all())
        ->toBe(collect(INBOX_EVENT_CODES)->sort()->values()->all());
});

test('spec 022 FR-005: el seeder es idempotente', function () {
    $this->seed(NotificationEventSeeder::class);
    $first = NotificationEvent::query()->orderBy('code')->get(['id', 'code'])->toArray();

    $this->seed(NotificationEventSeeder::class);

    expect(NotificationEvent::query()->orderBy('code')->get(['id', 'code'])->toArray())->toBe($first);
});

test('spec 022 FR-002 Clarification 16: ningún texto base pide datos personales, notas, motivos, sedes ni placas', function () {
    $this->seed(NotificationEventSeeder::class);

    NotificationEvent::query()->get()->each(function (NotificationEvent $event) {
        preg_match_all('/\{([a-z_]+)\}/', $event->default_title.' '.$event->default_body, $matches);

        expect(array_diff($matches[1], INBOX_ALLOWED_VARIABLES))->toBe([], "{$event->code} usa variables no permitidas")
            ->and($event->criticality)->toBeIn(['LOW', 'NORMAL', 'HIGH', 'CRITICAL'])
            ->and($event->is_active)->toBeTrue()
            ->and(mb_strlen($event->default_title))->toBeLessThanOrEqual(160)
            ->and(mb_strlen($event->default_body))->toBeLessThanOrEqual(400)
            ->and($event->category)->toBeIn(['service_requests', 'logistics', 'wastes', 'relationships', 'conciliation', 'weight_distribution', 'certificates', 'reception']);
    });
});

test('spec 022 FR-005: los tipos por permiso traen el permiso por defecto', function () {
    $this->seed(NotificationEventSeeder::class);

    expect(NotificationEvent::query()->where('code', 'certificate.available')->value('permission_code'))->toBe('certificates.read')
        ->and(NotificationEvent::query()->where('code', 'crew.assigned')->value('permission_code'))->toBeNull();
});
