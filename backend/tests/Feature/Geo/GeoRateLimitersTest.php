<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

// Spec 012b (contracts "Nuevos rate limiters", T031): límites por usuario,
// distintos del 503 por cuota del proveedor.

test('contracts: los limitadores geo dan 429 de Laravel al superarse', function (string $limiter, int $limit) {
    Route::middleware(['auth:sanctum', "throttle:{$limiter}"])->get("/api/test-limiter-{$limiter}", fn () => response()->json(['ok' => true]));
    $user = User::factory()->create();
    $other = User::factory()->create();

    foreach (range(1, $limit) as $attempt) {
        $this->actingAs($user)->getJson("/api/test-limiter-{$limiter}")->assertOk();
    }

    $this->actingAs($user)->getJson("/api/test-limiter-{$limiter}")->assertStatus(429);
    $this->actingAs($other)->getJson("/api/test-limiter-{$limiter}")->assertOk();
})->with([
    ['geocoding-suggest', 10],
    ['route-optimization', 6],
    ['route-km', 12],
    ['branch-location-confirm', 20],
]);
