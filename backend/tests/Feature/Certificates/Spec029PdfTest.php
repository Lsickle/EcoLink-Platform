<?php

use App\Models\Certificate;
use App\Models\File;
use App\Models\Vehicle;
use App\Services\Certificates\CertificatePdfRenderer;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use App\Services\PdfDocumentRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 029 (T005; US2; FR-006 a FR-008; Clarifications 5 y 7 a 10): PDF con
// el logo del gestor, EcoLink pequeño, transportador con placas, residuos sin
// corriente/peligrosidad/método, sin vigencia, tres firmas lado a lado y la
// emisión con hora, en carta horizontal.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake('local');
    $this->s = CertificateScenario::make($this);
    $this->director = actorWithSeededRoles(['DIRECCION_PLANTA'], $this->s->gestor->id);
    $this->html = null;
    $this->bytes = null;
    $this->partialMock(CertificatePdfRenderer::class, function ($mock) {
        $mock->shouldReceive('render')->andReturnUsing(function (...$args) {
            $this->renderArgs = $args;
            $this->html = (new CertificatePdfRenderer)->html(...$args);

            return $this->bytes = (new CertificatePdfRenderer)->render(...$args);
        });
    });
    $this->issue = function (array $case): Certificate {
        $draft = app(CertificateReadiness::class)->evaluate($case['request']->id, $this->s->gestor->id)['certificate'];
        TreatmentScenario::treatCertificate($draft);

        foreach ([[$this->s->gestorOperations, 'OPERATIONS', 'Olga Operaciones'], [$this->director, 'PLANT_DIRECTION', 'Diego Director'], [$this->s->gestorLogistics, 'LOGISTICS', 'Luis Logística']] as [$actor, $slot, $name]) {
            // Clarification 15: el nombre impreso es el de la persona del usuario.
            [$first, $last] = explode(' ', $name);
            $actor->person->update(['first_name' => $first, 'last_name' => $last]);
            CertificateService::sign($draft->fresh(), $actor->fresh(), [
                'expected_version' => $draft->fresh()->version, 'slot' => $slot, 'signature' => ManifestLoadScenario::signaturePng(),
                'content_hash' => CertificateService::draftContentHash($draft->fresh()),
            ]);
        }

        return $draft->fresh();
    };
});

test('spec 029 FR-006 FR-008 US2-2 US2-5 Clarification 10: sin logo, la razón social; sin vigencia ni columnas RESPEL; emisión con hora; tres firmas', function () {
    $issued = ($this->issue)($this->s->direct);

    expect($issued->isIssued())->toBeTrue()
        ->and($this->html)->toContain('class="gestor-name">'.e($this->s->gestor->legal_name))
        ->and($this->html)->toContain('Emitido a través de')
        ->and($this->html)->not->toContain('Vigente hasta')
        ->and($this->html)->not->toContain('Corriente')
        ->and($this->html)->not->toContain('Peligrosidad')
        ->and($this->html)->not->toContain('Método de disposición')
        // NIT del generador (antes salía "NIT —" porque la relación venía cargada sin el NIT).
        ->and($this->html)->toContain('NIT</span> '.e($this->s->generator->fresh()->tax_id))
        ->and($this->html)->toContain('Tratado desde')
        ->and($this->html)->toContain('Tratamiento')
        ->and($this->html)->toContain('Emisión</span> <span class="nowrap">'.PdfDocumentRenderer::local($issued->issued_at))
        ->and(PdfDocumentRenderer::local($issued->issued_at))->toMatch('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#');

    foreach (['Operaciones' => 'Olga Operaciones', 'Dirección de planta' => 'Diego Director', 'Logística' => 'Luis Logística'] as $label => $name) {
        expect($this->html)->toContain(e($label))->toContain(e($name));
    }

    expect(substr_count($this->html, 'alt="Firma de'))->toBe(3)
        // Carta vertical (Clarification 16): 612 × 792 puntos.
        ->and(preg_match('#/MediaBox \[0\.?0* 0\.?0* ([0-9.]+) ([0-9.]+)\]#', $this->bytes, $box))->toBe(1)
        ->and((float) $box[1])->toBeLessThan((float) $box[2]);

    if (getenv('SPEC029_PDF_DUMP')) {
        file_put_contents(storage_path('framework/testing/spec029-certificate.pdf'), $this->bytes);
    }
});

test('spec 029 FR-008 US2-1: con logo, el del gestor (recodificado) y EcoLink pequeño', function () {
    $image = imagecreatetruecolor(40, 20);
    ob_start();
    imagepng($image);
    $png = ob_get_clean();
    Storage::disk('local')->put('logos/gestor.png', $png);
    $file = File::factory()->create(['mime_type' => 'image/png', 'storage_provider' => 'local', 'storage_path' => 'logos/gestor.png', 'file_extension' => 'png']);
    DB::table('organizations')->where('id', $this->s->gestor->id)->update(['logo_file_id' => $file->id]);

    ($this->issue)($this->s->direct);

    expect($this->html)->toContain('<img class="gestor" src="data:image/png;base64,')
        ->and($this->html)->not->toContain('class="gestor-name"')
        ->and($this->html)->toContain('Emitido a través de');
});

test('spec 029 FR-007 US2-3 US2-4: el transportador es la organización del recorrido, con NIT y placa', function () {
    $route = $this->s->direct['route'];
    $vehicle = Vehicle::factory()->create(['organization_id' => $route->organization_id, 'plate_number' => 'TRX029']);
    DB::table('transport_routes')->where('id', $route->id)->update(['vehicle_id' => $vehicle->id]);
    $carrier = $this->s->plainCarrier->fresh();

    $issued = ($this->issue)($this->s->direct);
    $carriers = CertificateService::carriers($issued);

    expect($carriers)->toBe([['legal_name' => $carrier->legal_name, 'tax_id' => $carrier->tax_id, 'plates' => ['TRX029']]])
        ->and($this->html)->toContain('Transportador')
        ->and($this->html)->toContain(e($carrier->legal_name))
        ->and($this->html)->toContain('TRX029');
});

test('spec 029 FR-007 US2-3 edge: con Subgestor, el Subgestor; sin vehículo, "Sin placa"', function () {
    DB::table('transport_routes')->update(['route_kind' => 'GROUP', 'vehicle_id' => null]);
    DB::table('unload_requests')->update(['vehicle_id' => null]);
    $issued = ($this->issue)($this->s->chain);

    expect(CertificateService::carriers($issued))->toBe([['legal_name' => $this->s->subgestor->fresh()->legal_name, 'tax_id' => $this->s->subgestor->fresh()->tax_id, 'plates' => ['Sin placa']]])
        ->and($this->html)->toContain('Sin placa');
});

test('spec 029 FR-010: los PDF ya emitidos no cambian (el guardado sigue verificando contra su huella)', function () {
    $issued = ($this->issue)($this->s->direct);

    expect(CertificatePdfRenderer::verifiedBytes($issued->loadMissing('pdfFile')))->toBe($this->bytes);
});

test('spec 029 variante vertical: el PDF admite carta vertical con la marca de agua vertical; la orientación por defecto sigue horizontal', function () {
    ($this->issue)($this->s->direct);
    $args = $this->renderArgs;

    // Clarification 16 (usuario, 2026-11-30): el certificado se emite en vertical.
    $html = (new CertificatePdfRenderer)->html(...$args, orientation: 'portrait');
    $bytes = (new CertificatePdfRenderer)->render(...$args, orientation: 'portrait');
    $landscape = (new CertificatePdfRenderer)->html(...$args, orientation: 'landscape');

    expect(CertificatePdfRenderer::ORIENTATION)->toBe('portrait')
        ->and($this->html)->toContain('width: 215.9mm; height: 279.4mm')
        ->and($landscape)->toContain('width: 279.4mm; height: 215.9mm')
        ->and($html)->toContain('width: 215.9mm; height: 279.4mm')
        ->and($html)->toContain('class="portrait"')
        ->and(substr_count($html, 'alt="Firma de'))->toBe(3)
        ->and(preg_match('#/MediaBox \[0\.?0* 0\.?0* ([0-9.]+) ([0-9.]+)\]#', $bytes, $box))->toBe(1)
        ->and((float) $box[1])->toBeLessThan((float) $box[2]);

    expect(fn () => (new CertificatePdfRenderer)->html(...$args, orientation: 'sideways'))->toThrow(InvalidArgumentException::class);
});
