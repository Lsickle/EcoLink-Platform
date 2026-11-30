<?php

use App\Models\Certificate;
use App\Models\CertificateSignature;
use App\Models\Conciliation;
use App\Models\Organization;
use App\Models\StorageMovement;
use App\Models\TransportRoute;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Storage;

// Demo de la spec 029 (`demo:full-cycle`): humo con 1 residuo por generador
// y gestor (9 en total) por la API real, hasta los certificados con tres
// firmas; idempotente; se niega fuera de local/testing.

beforeEach(function () {
    Storage::fake('manifests');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
});

test('spec 029 demo: ciclo completo con tres firmas, un borrador listo por gestor e idempotente', function () {
    $this->artisan('demo:full-cycle', ['--prefix' => 'T029', '--wastes-per-generator' => 3])->assertSuccessful();

    $organizations = Organization::query()->where('legal_name', 'like', 'T029%')->pluck('id');
    $requests = WasteServiceRequest::query()->where('observations', 'like', 'T029-%')->pluck('id');
    $certificates = Certificate::query()->whereIn('service_request_id', $requests)->get();

    expect($organizations)->toHaveCount(7)
        ->and(Waste::query()->whereIn('organization_id', $organizations)->where('status', Waste::STATUS_APPROVED)->count())->toBe(9)
        ->and($requests)->toHaveCount(9)
        ->and(TransportRoute::query()->where('observations', 'T029 recorrido demo')->sole()->statusCode())->toBe('FIN')
        ->and(Conciliation::query()->whereNotNull('agreed_at')->count())->toBe(1)
        ->and(StorageMovement::query()->where('type', 'TREATMENT')->exists())->toBeTrue()
        ->and($certificates->whereNotNull('issued_at'))->toHaveCount(6)
        ->and($certificates->whereNull('issued_at'))->toHaveCount(3)
        ->and(CertificateSignature::query()->whereIn('certificate_id', $certificates->whereNotNull('issued_at')->pluck('id'))->count())->toBe(18)
        ->and($certificates->whereNotNull('issued_at')->every(fn (Certificate $certificate) => $certificate->expires_at === null))->toBeTrue()
        // Clarification 15: el firmante es la persona de cada usuario, con su documento.
        ->and(CertificateSignature::query()->with('user.person')->get()->every(fn (CertificateSignature $signature) => $signature->signer_name === $signature->user->person->full_name
            && $signature->signer_document_number === $signature->user->person->document_number))->toBeTrue()
        ->and(CertificateSignature::query()->where('signer_name', 'like', '%Í%')->exists())->toBeFalse();

    // Idempotente: otra corrida no duplica nada.
    $this->artisan('demo:full-cycle', ['--prefix' => 'T029', '--wastes-per-generator' => 3])->assertSuccessful();

    expect(WasteServiceRequest::query()->where('observations', 'like', 'T029-%')->count())->toBe(9)
        ->and(Certificate::query()->whereIn('service_request_id', $requests)->count())->toBe(9)
        ->and(CertificateSignature::query()->count())->toBe(18);
});

test('spec 029 demo B8: se niega fuera de local y testing', function (string $environment) {
    app()->detectEnvironment(fn () => $environment);

    $this->artisan('demo:full-cycle')->assertFailed();

    expect(Organization::query()->where('legal_name', 'like', 'D029%')->exists())->toBeFalse();
})->with(['production', 'staging']);

test('spec 029 demo B8 N3: se niega si la conexión real no es la base local (contenedor de Sail o localhost)', function () {
    $connection = config('database.default');
    // N3: el host de la conexión ya creada, no el de la configuración: aquí la
    // configuración dice `pgsql`, pero la conexión por defecto apunta a otra base.
    config(['database.connections.remota' => [...config("database.connections.{$connection}"), 'host' => 'ecolink-staging.example.rds.amazonaws.com']]);
    config(['database.default' => 'remota']);

    try {
        $this->artisan('demo:full-cycle')->assertFailed();
    } finally {
        config(['database.default' => $connection]);
    }

    expect(Organization::query()->where('legal_name', 'like', 'D029%')->exists())->toBeFalse();
});

test('spec 029 demo N3: se niega si DB_URL está definido', function () {
    $connection = config('database.default');
    config(["database.connections.{$connection}.url" => 'pgsql://sail:password@pgsql:5432/laravel']);

    $this->artisan('demo:full-cycle')->assertFailed()->expectsOutputToContain('DB_URL');

    expect(Organization::query()->where('legal_name', 'like', 'D029%')->exists())->toBeFalse();
});
