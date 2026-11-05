<?php

namespace Tests;

use App\Models\WasteType;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Memo estático de `WasteType::preapprovedTypeId()`: cada test
        // reconstruye la BD (RefreshDatabase), así que el id puede cambiar.
        WasteType::flushPreapprovedTypeId();
    }
}
