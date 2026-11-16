<?php

use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\User;
use App\Policies\UnloadReceptionPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\UnloadReceptionScenario;

// Spec 016 (T020; revisión de seguridad T019, hallazgos M1 y M3; aclaraciones
// 19 y 20): la solo lectura de quien sale se limita a sus paradas, a los
// manifiestos de cargue que firmó y a los MDE que firmó; el motivo de la
// reasignación no llega a la tripulación.

const PCS_REASON = 'Incapacidad médica del conductor';

function pcsReassign($test, User $actor, TransportRoute $route, array $payload): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $route->fresh()->version, ...$payload,
    ]);
}

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    $this->route = $this->m->route;

    // El conductor A recoge A y B (firma en sitio) y llega al descargue.
    $this->r->loadAll();
});

describe('quien sale después de descargar (firmó el MDE)', function () {
    beforeEach(function () {
        $this->reception = $this->r->unloadStop($this->m->unload, $this->s->driverUser);
        pcsReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => PCS_REASON])->assertOk();
    });

    test('aclaración 20 (M1): ve el MDE que firmó como transportador', function () {
        $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-unloads/{$this->reception->manifest_unload_id}")->assertOk();
    });

    test('aclaración 20 (M1): ve la recepción del descargue que cerró él', function () {
        expect(app(UnloadReceptionPolicy::class)->view($this->s->driverUser, $this->reception->fresh()))->toBeTrue();
    });

    test('aclaración 20 (M1): no ve los km ni el trazado del recorrido completo (403)', function () {
        $this->actingAs($this->s->driverUser)->getJson("/api/admin/collection-routes/{$this->route->id}/km")->assertForbidden();
        // La tripulación vigente sí.
        $this->actingAs($this->s->otherDriverUser)->getJson("/api/admin/collection-routes/{$this->route->id}/km")->assertOk();
    });

    test('aclaración 20 (M1): el detalle no le muestra totales globales, trazado de regreso ni observaciones', function () {
        $this->route->fresh()->forceFill(['observations' => 'Nota interna de Logística'])->save();

        $route = $this->actingAs($this->s->driverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")
            ->assertOk()
            ->assertJsonPath('collection_route.read_only', true)
            ->json('collection_route');

        expect($route['observations'])->toBeNull()
            ->and($route['total_km'])->toBeNull()
            ->and($route['total_duration_seconds'])->toBeNull()
            ->and($route['return_leg_geometry'])->toBeNull()
            ->and($route['return_leg_km'])->toBeNull()
            ->and($route['max_load_kg'])->toBeNull()
            ->and($route['stops'])->not->toBeEmpty();

        // La tripulación vigente sí ve las observaciones.
        $this->actingAs($this->s->otherDriverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")
            ->assertOk()
            ->assertJsonPath('collection_route.observations', 'Nota interna de Logística');
    });

    test('aclaración 20 (M1): las paradas de past_crew no traen km, acumulado ni trazado del tramo', function () {
        DB::table('transport_route_stops')->where('transport_route_id', $this->route->id)->update([
            'leg_km' => 12.5, 'leg_km_source' => 'CALCULATED', 'leg_duration_seconds' => 900, 'leg_geometry' => '_p~iF~ps|U_ulLnnqC',
        ]);

        $stops = $this->actingAs($this->s->driverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")
            ->assertOk()->json('collection_route.stops');

        expect($stops)->not->toBeEmpty();
        foreach ($stops as $stop) {
            expect($stop['leg_km'])->toBeNull()
                ->and($stop['leg_km_source'])->toBeNull()
                ->and($stop['leg_duration_seconds'])->toBeNull()
                ->and($stop['leg_geometry'])->toBeNull()
                ->and($stop['cumulative_km'])->toBeNull()
                ->and($stop['load_after'])->toBeNull();
        }

        // La tripulación vigente sí los ve.
        $current = $this->actingAs($this->s->otherDriverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")
            ->assertOk()->json('collection_route.stops');
        expect(collect($current)->pluck('leg_km')->filter()->all())->not->toBeEmpty()
            ->and(collect($current)->pluck('leg_geometry')->filter()->all())->not->toBeEmpty();
    });

    test('aclaración 20 (M1): en "Mis recorridos" la fila past_crew no trae totales globales ni conteos', function () {
        $row = collect($this->actingAs($this->s->driverUser)->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()->json('data'))
            ->firstWhere('id', $this->route->id);

        expect($row)->not->toBeNull()
            ->and($row['view'])->toBe('past_crew')
            ->and($row['total_km'])->toBeNull()
            ->and($row['km_is_partial'])->toBeFalse()
            ->and($row['max_load_kg'])->toBeNull()
            ->and($row['max_load_m3'])->toBeNull()
            ->and($row['pickup_count'])->toBeNull()
            ->and($row['unload_count'])->toBeNull()
            ->and($row['has_missing_weight'])->toBeFalse()
            ->and($row['has_missing_volume'])->toBeFalse();

        // La tripulación vigente sí recibe el resumen completo.
        $current = collect($this->actingAs($this->s->otherDriverUser)->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()->json('data'))
            ->firstWhere('id', $this->route->id);
        expect($current['view'])->toBe('full')
            ->and($current['pickup_count'])->not->toBeNull();
    });
});

describe('quien sale antes de descargar (el MDE lo firma quien entra)', function () {
    beforeEach(function () {
        pcsReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => PCS_REASON])->assertOk();
        $this->reception = $this->r->unloadStop($this->m->unload, $this->s->otherDriverUser);
    });

    test('aclaración 20 (M1): no ve el MDE que no firmó (403), ni su PDF', function () {
        $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-unloads/{$this->reception->manifest_unload_id}")->assertForbidden();
        $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-unloads/{$this->reception->manifest_unload_id}/pdf")->assertForbidden();
        // Quien firmó sí.
        $this->actingAs($this->s->otherDriverUser)->getJson("/api/admin/manifest-unloads/{$this->reception->manifest_unload_id}")->assertOk();
    });

    test('aclaración 20 (M1): no ve la recepción ajena ni sus comprobantes', function () {
        expect(app(UnloadReceptionPolicy::class)->view($this->s->driverUser, UnloadReception::query()->find($this->reception->id)))->toBeFalse()
            ->and(app(UnloadReceptionPolicy::class)->view($this->s->otherDriverUser, UnloadReception::query()->find($this->reception->id)))->toBeTrue()
            ->and(app(UnloadReceptionPolicy::class)->view($this->s->gestorUser, UnloadReception::query()->find($this->reception->id)))->toBeTrue();
    });

    test('aclaración 20 (M1): sigue viendo el recorrido en solo lectura y los manifiestos de cargue que firmó', function () {
        $this->actingAs($this->s->driverUser)->getJson("/api/admin/collection-routes/{$this->route->id}")
            ->assertOk()->assertJsonPath('collection_route.read_only', true);
        $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-loads/{$this->m->manifestFor($this->m->pickupA)->id}")->assertOk();
    });
});

describe('el motivo no llega a la tripulación (aclaración 19, M3)', function () {
    beforeEach(function () {
        pcsReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => PCS_REASON])->assertOk();
    });

    test('aclaración 19: los tramos van sin motivo para la tripulación vigente y para quien salió', function (string $who) {
        $user = $who === 'vigente' ? $this->s->otherDriverUser : $this->s->driverUser;
        $segments = $this->actingAs($user)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk()->json('collection_route.segments');

        expect($segments)->not->toBeEmpty()
            ->and(collect($segments)->pluck('reason')->filter()->all())->toBe([])
            ->and(json_encode($segments))->not->toContain(PCS_REASON);
    })->with(['vigente', 'que salió']);

    test('aclaración 19: Logística sí ve el motivo en los tramos', function () {
        $segments = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk()->json('collection_route.segments');

        expect(collect($segments)->pluck('reason')->filter()->values()->all())->toBe([PCS_REASON]);
    });
});

// Spec 016 (aclaración 23, precisa la 20): quien salió ve en solo lectura la
// recepción en la que participó -- la que declaró (`unload_receptions.declared_by`)
// o la que cerró (`executed_by` de la parada) --, aunque la haya terminado la
// tripulación nueva.
describe('quien declaró y salió antes de cerrar (aclaración 23)', function () {
    test('aclaración 23: ve la recepción PLATFORM que declaró, aunque la cerró la tripulación nueva', function () {
        $this->r->declare($this->m->unload, [], $this->s->driverUser)->assertOk();
        pcsReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => PCS_REASON])->assertOk();

        $reception = $this->r->receptionFor($this->m->unload);
        $plant = $this->r->plantUser($reception->receiving_organization_id);
        $this->r->weigh($reception, 1.0, $plant)->assertOk();
        $this->r->signAsReceiver($reception, $plant)->assertOk();
        $this->r->signAsCarrier($reception, $this->s->otherDriverUser)->assertOk();

        $reception = UnloadReception::query()->find($reception->id);
        expect($reception->isClosed())->toBeTrue()
            ->and($reception->declared_by)->toBe($this->s->driverUser->id)
            ->and(app(UnloadReceptionPolicy::class)->view($this->s->driverUser, $reception))->toBeTrue()
            // Solo lectura: no la opera.
            ->and(app(UnloadReceptionPolicy::class)->execute($this->s->driverUser, $reception))->toBeFalse();
    });

    test('aclaración 23: descarga el comprobante de la recepción externa que declaró, cerrada por la tripulación nueva', function () {
        $this->r->markAsReference($this->s->gestor, '3.00');
        $this->r->declare($this->m->unload, [], $this->s->driverUser)->assertOk();
        $reception = $this->r->receptionFor($this->m->unload);
        $fileId = $this->r->uploadReceipt($reception, $this->s->driverUser)->assertCreated()->json('file.id');
        pcsReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => PCS_REASON])->assertOk();
        $this->r->externalClose($this->m->unload, 1.0, $this->s->otherDriverUser)->assertOk();

        $this->actingAs($this->s->driverUser)->get("/api/admin/files/{$fileId}/download")->assertOk();
    });

    test('aclaración 23: quien salió sin declarar ni cerrar sigue sin ver la recepción ajena', function () {
        pcsReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => PCS_REASON])->assertOk();
        $this->r->declare($this->m->unload, [], $this->s->otherDriverUser)->assertOk();

        expect(app(UnloadReceptionPolicy::class)->view($this->s->driverUser, $this->r->receptionFor($this->m->unload)))->toBeFalse();
    });
});

// Spec 016 (aclaración 27): quien salió conserva el recorrido solo si tiene
// algo propio. Aquí, el auxiliar -- que no marcó ni ejecutó paradas --
// participa solo en el descargue; luego sale.
describe('aclaración 27: el auxiliar que solo participó en el descargue', function () {
    /** Deja al auxiliar sin marcas vigentes ni paradas ejecutadas, aparte de lo que el test aísle. */
    function pcsIsolate($test): void
    {
        $assistant = $test->s->assistantUser;
        DB::table('transport_route_checkpoints')->where('recorded_by', $assistant->id)->whereNull('voided_at')
            ->update(['voided_at' => now(), 'voided_by' => $test->s->gestorUser->id, 'void_reason' => 'Aislamiento del test.']);
        DB::table('transport_route_stops')->where('transport_route_id', $test->route->id)->where('executed_by', $assistant->id)
            ->update(['executed_by' => $test->s->driverUser->id]);
    }

    function pcsSeesRoute($test, User $user): bool
    {
        $listed = collect($test->actingAs($user)->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()->json('data'))
            ->pluck('id')->contains($test->route->id);
        $detail = $test->actingAs($user)->getJson("/api/admin/collection-routes/{$test->route->id}")->status();

        expect($detail === 200)->toBe($listed);

        return $listed;
    }

    test('aclaración 27: sin nada propio, 403 en el detalle y fuera de "Mis recorridos"', function () {
        pcsReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => PCS_REASON])->assertOk();

        expect(pcsSeesRoute($this, $this->s->assistantUser))->toBeFalse();
    });

    test('aclaración 27: la recepción que declaró (declared_by) basta', function () {
        $this->r->declare($this->m->unload, [], $this->s->assistantUser)->assertOk();
        pcsIsolate($this);
        pcsReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => PCS_REASON])->assertOk();

        expect($this->r->receptionFor($this->m->unload)->declared_by)->toBe($this->s->assistantUser->id)
            ->and(pcsSeesRoute($this, $this->s->assistantUser))->toBeTrue();
    });

    test('aclaración 27: la firma del MDE como transportador basta', function () {
        $this->r->declare($this->m->unload, [], $this->s->driverUser)->assertOk();
        $reception = $this->r->receptionFor($this->m->unload);
        $plant = $this->r->plantUser($reception->receiving_organization_id);
        $this->r->weigh($reception, 1.0, $plant)->assertOk();
        $this->r->signAsReceiver($reception, $plant)->assertOk();
        $this->r->signAsCarrier($reception, $this->s->assistantUser)->assertOk();
        pcsIsolate($this);
        pcsReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => PCS_REASON])->assertOk();

        expect(pcsSeesRoute($this, $this->s->assistantUser))->toBeTrue();
    });

    test('aclaración 27: el cierre del descargue (executed_by de la parada de descargue) basta', function () {
        $this->r->declare($this->m->unload, [], $this->s->driverUser)->assertOk();
        pcsReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => PCS_REASON])->assertOk();
        pcsIsolate($this);
        DB::table('transport_route_stops')->where('id', $this->m->unload->id)->update(['executed_by' => $this->s->assistantUser->id]);

        expect(pcsSeesRoute($this, $this->s->assistantUser))->toBeTrue();
    });
});
