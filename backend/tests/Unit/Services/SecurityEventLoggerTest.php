<?php

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\SecurityEventLogger;
use Illuminate\Http\Request;

// Spec 001 (research R6, FR-007, T006): la auditoría desde el job no tiene
// petición HTTP. SecurityEventLogger arma los mismos atributos que el trait
// LogsSecurityEvents a partir de un contexto {ip, user_agent}.

function securityLoggerRequest(): Request
{
    return Request::create('/api/x', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Pest']);
}

/** Expone los métodos privados del trait para compararlos. */
function securityLoggerTraitHost(): object
{
    return new class
    {
        use LogsSecurityEvents;

        public function attributes(Request $request, string $eventType, string $result, string $description, ?User $actor, ?array $metadata): array
        {
            return $this->securityLogAttributes($request, $eventType, $result, $description, $actor, $metadata);
        }

        public function log(Request $request, string $eventType, string $result, string $description, ?User $actor = null, ?array $metadata = null): void
        {
            $this->logSecurityEvent($request, $eventType, $result, $description, $actor, $metadata);
        }

        public function batch(Request $request, string $eventType, string $result, ?User $actor, array $entries): void
        {
            $this->logSecurityEventsInBatch($request, $eventType, $result, $actor, $entries);
        }
    };
}

test('spec 001 R6 con un contexto {ip, user_agent} produce los mismos atributos que el trait desde un Request', function (string $result, string $risk) {
    $actor = User::factory()->create();
    $metadata = ['bulk_import_id' => 5, 'origin' => 'QUEUE'];

    $expected = [
        'tenant_organization_id' => $actor->tenant_organization_id,
        'user_id' => $actor->id,
        'person_id' => $actor->person_id,
        'event_type' => 'ORGANIZATION_CREATED',
        'result' => $result,
        'description' => 'Descripción',
        'ip_address' => '203.0.113.7',
        'user_agent' => 'Mozilla/5.0 Pest',
        'metadata' => $metadata,
        'risk_level' => $risk,
    ];

    $fromContext = SecurityEventLogger::attributes(['ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0 Pest'], 'ORGANIZATION_CREATED', $result, 'Descripción', $actor, $metadata);
    $fromRequest = securityLoggerTraitHost()->attributes(securityLoggerRequest(), 'ORGANIZATION_CREATED', $result, 'Descripción', $actor, $metadata);

    expect($fromContext)->toBe($expected)
        ->and($fromRequest)->toBe($expected)
        ->and(SecurityEventLogger::contextFromRequest(securityLoggerRequest()))->toBe(['ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0 Pest']);
})->with([
    ['SUCCESS', 'LOW'],
    ['FAILURE', 'MEDIUM'],
]);

test('spec 001 R6 sin actor ni contexto, los campos quedan null como hoy', function () {
    expect(SecurityEventLogger::attributes([], 'INVITATION_ACCEPT_FAILED', 'FAILURE', 'x', null, null))->toMatchArray([
        'tenant_organization_id' => null,
        'user_id' => null,
        'person_id' => null,
        'ip_address' => null,
        'user_agent' => null,
        'metadata' => null,
    ]);
});

test('spec 001 R6 log() y logBatch() con contexto guardan las mismas filas que el trait', function () {
    $actor = User::factory()->create();
    $context = ['ip' => '203.0.113.7', 'user_agent' => 'Mozilla/5.0 Pest'];
    $entries = [['description' => 'a', 'metadata' => ['n' => 1]], ['description' => 'b', 'metadata' => null]];

    SecurityEventLogger::log($context, 'EVT_CTX', 'SUCCESS', 'uno', $actor, ['k' => 'v']);
    SecurityEventLogger::logBatch($context, 'EVT_CTX_BATCH', 'SUCCESS', $actor, $entries);
    securityLoggerTraitHost()->log(securityLoggerRequest(), 'EVT_REQ', 'SUCCESS', 'uno', $actor, ['k' => 'v']);
    securityLoggerTraitHost()->batch(securityLoggerRequest(), 'EVT_REQ_BATCH', 'SUCCESS', $actor, $entries);

    $columns = ['tenant_organization_id', 'user_id', 'person_id', 'result', 'description', 'ip_address', 'user_agent', 'metadata', 'risk_level'];
    $rows = fn (string $type) => SecurityLog::query()->where('event_type', $type)->orderBy('id')->get()->map->only($columns)->all();

    expect($rows('EVT_CTX'))->toBe($rows('EVT_REQ'))->toHaveCount(1)
        ->and($rows('EVT_CTX_BATCH'))->toBe($rows('EVT_REQ_BATCH'))->toHaveCount(2)
        ->and($rows('EVT_CTX')[0]['ip_address'])->toBe('203.0.113.7')
        ->and(SecurityLog::query()->where('event_type', 'EVT_CTX_BATCH')->whereNull('uuid')->exists())->toBeFalse();
});
