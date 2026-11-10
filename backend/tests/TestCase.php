<?php

namespace Tests;

use App\Models\WasteType;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Memo estático de `WasteType::preapprovedTypeId()`: cada test
        // reconstruye la BD (RefreshDatabase), así que el id puede cambiar.
        WasteType::flushPreapprovedTypeId();

        // Spec 012b (R1.1): ningún test sale a internet. Los adaptadores
        // reales (Nominatim, openrouteservice) solo se prueban con `Http::fake()`.
        Http::preventStrayRequests();
    }
}
