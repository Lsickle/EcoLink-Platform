<?php

use App\Http\Resources\ConciliationResource;
use App\Http\Resources\UnloadReceptionResource;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionImport;
use App\Models\WeightDistributionStatus;
use App\Models\WorkflowLog;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use App\Services\WeightDistribution\WeightDistributionService;
use App\Services\WeightDistribution\WeightDistributionWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (T054; revisión de seguridad T047, research R13): H1 limitadores
// propios de importar, plantilla, solicitar y anular; H3 `transitionAsSystem`
// solo para AUTOMATIC; FR-026 (H11, Clarification 22) el estado de la
// distribución solo para las partes y el staff.

beforeEach(function () {
    Notification::fake();
    $this->s = WeightDistributionScenario::make($this);
    $this->distribution = app(WeightDistributionReadiness::class)->evaluate($this->s->reception, $this->s->subgestorLogistics)['distribution'];
});

function wd20hImport($test, User $actor, ?UploadedFile $file = null)
{
    return $test->actingAs($actor)->post(
        "/api/admin/weight-distributions/{$test->distribution->uuid}/import",
        $file === null ? [] : ['file' => $file],
        ['Accept' => 'application/json'],
    );
}

test('spec 020 H1: la carga de la plantilla tiene límite de 10 por minuto por usuario y el 429 no deja registro', function () {
    foreach (range(1, 10) as $attempt) {
        wd20hImport($this, $this->s->subgestorLogistics)->assertUnprocessable();
    }

    wd20hImport($this, $this->s->subgestorLogistics, UploadedFile::fake()->createWithContent('distribucion.xlsx', 'no es un xlsx'))
        ->assertStatus(429);

    expect(WeightDistributionImport::query()->count())->toBe(0);

    wd20hImport($this, $this->s->subgestorOperations)->assertUnprocessable();
});

test('spec 020 H1: la carga de la plantilla tiene límite de 30 por minuto por organización', function () {
    foreach ([$this->s->subgestorLogistics, $this->s->subgestorOperations, $this->s->subgestorAdmin] as $actor) {
        foreach (range(1, 10) as $attempt) {
            wd20hImport($this, $actor)->assertUnprocessable();
        }
    }

    wd20hImport($this, actorWithSeededRoles(['LOGÍSTICA'], $this->s->subgestor->id))->assertStatus(429);
});

test('spec 020 H1: la descarga de la plantilla tiene límite de 10 por minuto por usuario', function () {
    foreach (range(1, 10) as $attempt) {
        $this->actingAs($this->s->subgestorLogistics)->get("/api/admin/weight-distributions/{$this->distribution->uuid}/template")->assertOk();
    }

    $this->actingAs($this->s->subgestorLogistics)->get("/api/admin/weight-distributions/{$this->distribution->uuid}/template")->assertStatus(429);
});

test('spec 020 H1: "Solicitar distribución" tiene límite de 10 por minuto por usuario', function () {
    $url = "/api/admin/unload-receptions/{$this->s->reception->uuid}/weight-distribution";

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($this->s->subgestorLogistics)->postJson($url)->assertOk();
    }

    $this->actingAs($this->s->subgestorLogistics)->postJson($url)->assertStatus(429);
});

test('spec 020 H1: anular tiene límite de 10 por minuto por usuario', function () {
    $confirmed = WeightDistributionService::confirm($this->distribution, $this->s->subgestorLogistics, 1);
    $url = "/api/admin/weight-distributions/{$confirmed->uuid}/annul";
    Queue::fake();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($this->s->subgestorLogistics)->postJson($url, ['expected_version' => $confirmed->version])->assertUnprocessable();
    }

    $this->actingAs($this->s->subgestorLogistics)->postJson($url, ['expected_version' => $confirmed->version, 'reason' => 'Motivo válido.'])
        ->assertStatus(429);

    expect($confirmed->fresh()->annulled_at)->toBeNull();
});

test('spec 020 H3: transitionAsSystem con una distribución SUBGESTOR lanza y no escribe WorkflowLog', function () {
    expect(fn () => WeightDistributionWorkflowService::transitionAsSystem($this->distribution, null, WeightDistributionStatus::CONFIRMED, [
        'confirmed_at' => now(), 'confirmed_by_user_id' => null, 'version' => 2,
    ]))->toThrow(LogicException::class);

    expect($this->distribution->fresh()->statusCode())->toBe('DRAFT')
        ->and($this->distribution->fresh()->confirmed_at)->toBeNull()
        ->and(WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->count())->toBe(0);
});

test('spec 020 FR-026: quien ve la recepción sin ser parte de la distribución recibe weight_distribution null', function () {
    $outsider = $this->s->strangerLogistics;

    expect(UnloadReceptionResource::present($this->s->reception->fresh(), $outsider)['weight_distribution'])->toBeNull()
        ->and(UnloadReceptionResource::presentForCarrierList($this->s->reception->fresh(), $outsider)['weight_distribution'])->toBeNull();

    $ready = $this->s->outOfToleranceReception();
    $this->s->conciliation($ready['outOfTolerance'], '92.000');
    expect(UnloadReceptionResource::present($ready['reception']->fresh(), $outsider)['weight_distribution'])->toBeNull();

    $external = $this->s->externalReception();
    $reference = actorWithSeededRoles(['LOGÍSTICA'], $external->receiving_organization_id);
    expect(UnloadReceptionResource::present($external->fresh(), $reference)['weight_distribution'])->toBeNull()
        ->and(UnloadReceptionResource::present($external->fresh(), $this->s->subgestorLogistics)['weight_distribution']['status'])->toBe('NOT_PREPARED');
});

test('spec 020 FR-026: las partes y el staff siguen viendo el estado', function () {
    foreach ([$this->s->subgestorLogistics, $this->s->receiverLogistics, $this->s->staff] as $actor) {
        expect(UnloadReceptionResource::present($this->s->reception->fresh(), $actor)['weight_distribution']['status'])->toBe('PENDING');
    }
});

test('spec 020 H1 (T058 A4): anular tiene además límite de 30 por minuto por organización', function () {
    $confirmed = WeightDistributionService::confirm($this->distribution, $this->s->subgestorLogistics, 1);
    $url = "/api/admin/weight-distributions/{$confirmed->uuid}/annul";
    Queue::fake();

    foreach ([$this->s->subgestorLogistics, $this->s->subgestorOperations, $this->s->subgestorAdmin] as $actor) {
        foreach (range(1, 10) as $attempt) {
            $this->actingAs($actor)->postJson($url, ['expected_version' => $confirmed->version])->assertUnprocessable();
        }
    }

    $this->actingAs(actorWithSeededRoles(['LOGÍSTICA'], $this->s->subgestor->id))
        ->postJson($url, ['expected_version' => $confirmed->version, 'reason' => 'Motivo válido.'])
        ->assertStatus(429);

    expect($confirmed->fresh()->annulled_at)->toBeNull();
});

test('spec 020 H3 (T058 A2): transitionAsSystem solo hace DRAFT -> CONFIRMED; anular una AUTOMATIC por el sistema lanza y no escribe', function () {
    $automatic = app(WeightDistributionReadiness::class)->evaluate($this->s->plainCarrierReception())['distribution'];
    expect($automatic->statusCode())->toBe('CONFIRMED');
    $logs = WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->count();

    expect(fn () => WeightDistributionWorkflowService::transitionAsSystem($automatic, null, WeightDistributionStatus::ANNULLED, [
        'annulled_at' => now(), 'annulled_by_user_id' => $this->s->staff->id, 'annulment_reason' => 'Por el sistema.', 'version' => $automatic->version + 1,
    ]))->toThrow(LogicException::class);

    expect($automatic->fresh()->statusCode())->toBe('CONFIRMED')
        ->and($automatic->fresh()->annulled_at)->toBeNull()
        ->and(WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->count())->toBe($logs);
});

test('spec 020 H3 (T058 A2): transitionAsSystem con una AUTOMATIC en borrador hacia otro destino que CONFIRMED lanza LogicException', function () {
    $draft = $this->s->distribution($this->s->plainCarrierReception(), [], ['automatic']);
    expect($draft->statusCode())->toBe('DRAFT');

    expect(fn () => WeightDistributionWorkflowService::transitionAsSystem($draft, null, WeightDistributionStatus::ANNULLED))
        ->toThrow(LogicException::class);

    expect($draft->fresh()->statusCode())->toBe('DRAFT')
        ->and(WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->where('process_id', $draft->id)->count())->toBe(0);
});

test('spec 020 FR-026 (T058 A3): la vista de planta da weight_distribution null a un no-parte y a la receptora de una EXTERNAL', function () {
    expect(UnloadReceptionResource::presentForPlant($this->s->reception->fresh(), $this->s->strangerLogistics)['weight_distribution'])->toBeNull()
        ->and(UnloadReceptionResource::presentForPlant($this->s->reception->fresh(), $this->s->receiverLogistics)['weight_distribution']['status'])->toBe('PENDING');

    $external = $this->s->externalReception();
    $reference = actorWithSeededRoles(['LOGÍSTICA'], $external->receiving_organization_id);

    expect(UnloadReceptionResource::presentForPlant($external->fresh(), $reference)['weight_distribution'])->toBeNull();
});

test('spec 020 FR-026 (T058 A3): ConciliationResource da weight_distribution null a un no-parte', function () {
    $ready = $this->s->outOfToleranceReception();
    $conciliation = $this->s->conciliation($ready['outOfTolerance'], '92.000');
    ConciliationResource::loadFor($conciliation);

    $present = function (User $actor) use ($conciliation) {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $actor);

        return (new ConciliationResource($conciliation))->toArray($request)['weight_distribution'];
    };

    expect($present($this->s->strangerLogistics))->toBeNull()
        ->and($present($this->s->subgestorLogistics))->not->toBeNull();
});

test('spec 020 contracts §2 (T058 A7): annulled_predecessors solo lista anuladas de la misma transportadora y receptora', function () {
    $reception = $this->s->plainCarrierReception();
    $annulled = fn (int $carrierId, int $receiverId) => DB::table('weight_distributions')->insertGetId([
        'uuid' => $uuid = (string) Str::uuid(),
        'tenant_organization_id' => $carrierId,
        'unload_reception_id' => $reception->id,
        'carrier_organization_id' => $carrierId,
        'receiving_organization_id' => $receiverId,
        'mode' => 'AUTOMATIC',
        'weight_distribution_status_id' => WeightDistributionStatus::idFor(WeightDistributionStatus::ANNULLED),
        'structure_hash' => str_repeat('a', 64),
        'confirmed_at' => now()->subHour(),
        'annulled_at' => now()->subMinutes(30),
        'annulled_by_user_id' => $this->s->staff->id,
        'annulment_reason' => "Anulada {$uuid}",
        'version' => 3,
        'created_at' => now()->subHour(),
        'updated_at' => now()->subMinutes(30),
    ]);

    $legit = $annulled($reception->tenant_organization_id, $reception->receiving_organization_id);
    $annulled($this->s->stranger->id, $reception->receiving_organization_id);
    $annulled($reception->tenant_organization_id, $this->s->stranger->id);

    $current = app(WeightDistributionReadiness::class)->evaluate($reception)['distribution'];
    $carrier = actorWithSeededRoles(['LOGÍSTICA'], $reception->tenant_organization_id);

    $response = $this->actingAs($carrier)->getJson("/api/admin/weight-distributions/{$current->uuid}")->assertOk();

    expect(collect($response->json('data.annulled_predecessors'))->pluck('uuid')->all())
        ->toBe([WeightDistribution::query()->findOrFail($legit)->uuid]);
});
