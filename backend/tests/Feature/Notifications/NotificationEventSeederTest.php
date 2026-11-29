<?php

use App\Models\NotificationEvent;
use App\Models\NotificationTemplate;
use App\Models\Role;
use App\Rules\InboxPlainText;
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
    // Spec 027 (T004, research R6, FR-021): ocupación de un espacio de almacenamiento.
    'storage.space_level_reached',
];

/**
 * Variables permitidas en los textos base (FR-002): códigos o números del
 * elemento, nombres de organizaciones y etiquetas cerradas.
 */
const INBOX_ALLOWED_VARIABLES = [
    'request_code', 'request_codes', 'request_number', 'route_code', 'reference_number', 'manifest_number', 'certificate_code', 'waste', 'treatment',
    'generator', 'subgestor', 'counterparty', 'carrier', 'requester', 'gestor', 'recipient', 'organization',
    'capacity', 'role',
    // Spec 027 (US8, FR-021): espacio, área, piso, sede, nivel y porcentaje. El
    // nombre de la sede es una excepción explícita de la US8 a la regla "sin
    // sedes" de la 022 (lo recibe la organización dueña de la sede).
    'space_name', 'area_name', 'floor_name', 'branch_name', 'level', 'percent',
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
            ->and($event->category)->toBeIn(['service_requests', 'logistics', 'wastes', 'relationships', 'conciliation', 'weight_distribution', 'certificates', 'reception', 'storage']);
    });
});

test('spec 022 FR-005: los tipos por permiso traen el permiso por defecto', function () {
    $this->seed(NotificationEventSeeder::class);

    expect(NotificationEvent::query()->where('code', 'certificate.available')->value('permission_code'))->toBe('certificates.read')
        ->and(NotificationEvent::query()->where('code', 'crew.assigned')->value('permission_code'))->toBeNull();
});

// Spec 023 (T002, T004; research R2, FR-006, FR-009): variables expuestas,
// modo de destinatarios, plantilla v1 y un seeder que no pisa lo
// administrado.

test('spec 023 FR-006: cada aviso expone sus variables con descripción y ejemplo, y cubren las del texto por defecto', function () {
    $this->seed(NotificationEventSeeder::class);

    NotificationEvent::query()->get()->each(function (NotificationEvent $event) {
        $names = array_column($event->exposed_variables, 'name');
        preg_match_all('/\{([a-z_]+)\}/', $event->default_title.' '.$event->default_body, $matches);

        expect($names)->not->toBeEmpty()
            ->and(array_diff($matches[1], $names))->toBe([], "{$event->code}: el texto por defecto usa variables no expuestas")
            ->and(array_diff($names, INBOX_ALLOWED_VARIABLES))->toBe([], "{$event->code}: variable fuera de la lista permitida");

        foreach ($event->exposed_variables as $variable) {
            expect(array_keys($variable))->toEqualCanonicalizing(['name', 'description', 'example'])
                ->and(filled($variable['description']))->toBeTrue()
                ->and(filled($variable['example']))->toBeTrue();
        }
    });
});

test('spec 023 R5: el modo de destinatarios sigue al punto de envío real', function () {
    $this->seed(NotificationEventSeeder::class);
    $modes = NotificationEvent::query()->pluck('recipient_mode', 'code');

    expect($modes['certificate.available'])->toBe('ORGANIZATION_PERMISSION')
        ->and($modes['weight_distribution.pending'])->toBe('ORGANIZATION_PERMISSION')
        ->and($modes['service_request.submitted'])->toBe('ORGANIZATION_PERMISSION')
        ->and($modes['crew.assigned'])->toBe('FIXED')
        ->and($modes['reception.scheduled'])->toBe('FIXED')
        ->and($modes['manifest_load.signed'])->toBe('FIXED')
        ->and($modes['collection.additional_waste'])->toBe('FIXED')
        // Decisión del usuario 2026-11-26: el vínculo creado va a la organización por permiso y admite roles.
        ->and($modes['relationship.created'])->toBe('ORGANIZATION_PERMISSION')
        ->and($modes['conciliation.agreed'])->toBe('FIXED');

    // Un evento sin permiso sugerido nunca puede admitir roles.
    expect(NotificationEvent::query()->whereNull('permission_code')->where('recipient_mode', 'ORGANIZATION_PERMISSION')->exists())->toBeFalse();
});

test('spec 023 FR-009: el seeder crea los críticos iniciales y una plantilla IN_APP v1 con el texto por defecto', function () {
    $this->seed(NotificationEventSeeder::class);

    expect(NotificationEvent::query()->where('criticality', 'CRITICAL')->pluck('code')->sort()->values()->all())->toBe([
        'certificate.available', 'certificate.pending_enablement', 'conciliation.awaiting_response', 'manifest_load.signed', 'reception.scheduled', 'relationship.created', 'weight_distribution.pending',
    ]);

    NotificationEvent::query()->with('template.versions')->get()->each(function (NotificationEvent $event) {
        expect($event->template)->not->toBeNull()
            ->and($event->template->channel)->toBe('IN_APP')
            ->and($event->template->title)->toBe($event->default_title)
            ->and($event->template->body)->toBe($event->default_body)
            ->and($event->template->version)->toBe(1)
            ->and($event->template->versions)->toHaveCount(1)
            ->and($event->template->versions->first()->reason)->toBe('MIGRATION');
    });
});

test('spec 023 FR-009: volver a sembrar no pisa la activación, la criticidad, el texto ni los roles editados', function () {
    $this->seed(NotificationEventSeeder::class);
    $event = NotificationEvent::query()->where('code', 'service_request.submitted')->firstOrFail();
    $critical = NotificationEvent::query()->where('code', 'certificate.available')->firstOrFail();
    $event->forceFill(['is_active' => false, 'criticality' => 'NORMAL', 'default_title' => 'viejo'])->save();
    $critical->forceFill(['criticality' => 'NORMAL'])->save();
    $event->template->forceFill(['title' => 'Editado', 'body' => 'Cuerpo editado', 'version' => 4])->save();
    $role = Role::factory()->create();
    $event->template->roles()->attach($role->id);

    $this->seed(NotificationEventSeeder::class);

    $event->refresh();
    expect($event->is_active)->toBeFalse()
        ->and($event->criticality)->toBe('NORMAL')
        ->and($event->default_title)->toBe('Nueva Solicitud de Cargue por evaluar')
        ->and($event->template->title)->toBe('Editado')
        ->and($event->template->body)->toBe('Cuerpo editado')
        ->and($event->template->version)->toBe(4)
        ->and($event->template->roles()->pluck('roles.id')->all())->toBe([$role->id])
        ->and($critical->fresh()->criticality)->toBe('NORMAL')
        ->and(NotificationTemplate::query()->count())->toBe(count(INBOX_EVENT_CODES));
});

test('spec 023 R2: a un aviso existente sin plantilla el seeder le crea la v1 sin tocar su activación', function () {
    NotificationEvent::factory()->create(['code' => 'service_request.submitted', 'is_active' => false, 'criticality' => 'HIGH']);

    $this->seed(NotificationEventSeeder::class);

    $event = NotificationEvent::query()->where('code', 'service_request.submitted')->firstOrFail();
    expect($event->is_active)->toBeFalse()
        ->and($event->criticality)->toBe('HIGH')
        ->and($event->template->title)->toBe($event->default_title)
        ->and($event->template->versions()->sole()->is_active)->toBeFalse();
});

test('spec 023 FR-005 (revisión de seguridad M2): ningún texto por defecto tiene direcciones web, correos ni dominios', function () {
    $this->seed(NotificationEventSeeder::class);

    NotificationEvent::query()->get()->each(function (NotificationEvent $event) {
        expect(InboxPlainText::violation($event->default_title))->toBeNull("{$event->code} (título)")
            ->and(InboxPlainText::violation($event->default_body))->toBeNull("{$event->code} (cuerpo)");

        foreach ($event->exposed_variables as $variable) {
            expect(InboxPlainText::violation($variable['example']))->toBeNull("{$event->code}: ejemplo de {$variable['name']}");
        }
    });
});

test('spec 027 FR-021 R6: el aviso de ocupación va por permiso a la organización dueña, sin datos de generadores', function () {
    $this->seed(NotificationEventSeeder::class);
    $event = NotificationEvent::query()->where('code', 'storage.space_level_reached')->firstOrFail();

    expect($event->only(['category', 'permission_code', 'entity_type', 'recipient_mode', 'is_active', 'criticality']))->toBe([
        'category' => 'storage', 'permission_code' => 'storage_inventory.operate', 'entity_type' => 'STORAGE_SPACE',
        'recipient_mode' => 'ORGANIZATION_PERMISSION', 'is_active' => true, 'criticality' => 'NORMAL',
    ])->and(array_column($event->exposed_variables, 'name'))->toBe(['space_name', 'area_name', 'floor_name', 'branch_name', 'level', 'percent'])
        ->and($event->default_title.' '.$event->default_body)->not->toContain('{generator}')
        ->and($event->template->body)->toBe($event->default_body);
});
