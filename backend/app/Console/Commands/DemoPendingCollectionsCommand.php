<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\DrivesLocalDemo;
use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\BranchType;
use App\Models\Country;
use App\Models\GenerationFrequency;
use App\Models\Locality;
use App\Models\MeasurementUnit;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\PhysicalState;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteServiceRequest;
use App\Models\WasteTreatmentApproval;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Demo de programación desde el mapa (pedido del usuario, 2026-11-30; specs
 * 012/012b): sobre la base de `demo:full-cycle` (Subgestor S con su vehículo
 * y conductor, gestores G1–G3, generadores GEN1–GEN3), deja solicitudes de
 * recolección APROBADAS y pendientes de programar, sin recorridos, para que
 * Logística del Subgestor las programe desde el planificador y su mapa.
 *
 *   - Cada solicitud sale de una sede distinta de un generador (sedes nuevas
 *     en Bogotá y la Sabana), creada por la API con la ubicación confirmada
 *     (aparece en el mapa, no en "Sedes por confirmar").
 *   - 2 a 6 residuos nuevos por solicitud, declarados y evaluados en cadena
 *     (Subgestor → Gestor); una solicitud no mezcla gestores (spec 011), así
 *     que las 10 se reparten entre G1, G2 y G3.
 *   - Cadena: destinataria el Subgestor; aprueba el Subgestor y luego el
 *     Gestor. Programa el Subgestor (spec 012, decisión del usuario).
 *   - Confirma también la ubicación de la base del Subgestor y de las 3
 *     plantas si faltaba ("Sugerir orden" no propone sin base confirmada).
 *   - Fecha deseada en los próximos días hábiles (dos por día).
 *
 * Todo por la API real (`DrivesLocalDemo`). Idempotente: cada paso mira si ya
 * ocurrió (códigos y marcas con el prefijo). Solo en local/testing y contra
 * la base local.
 */
class DemoPendingCollectionsCommand extends Command
{
    use DrivesLocalDemo;

    protected $signature = 'demo:pending-collections
        {--from=D029 : Prefijo de la demo base (demo:full-cycle)}
        {--prefix=D030 : Prefijo de las sedes, residuos y solicitudes nuevas}
        {--count=10 : Solicitudes (1 a 10)}';

    protected $description = 'Demo de programación desde el mapa: solicitudes de recolección aprobadas y pendientes de programar, de sedes distintas con ubicación confirmada.';

    /**
     * Sedes y solicitudes: generador, gestor, municipio, localidad (Bogotá),
     * dirección, coordenadas y cantidad de residuos.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: ?string, 4: string, 5: float, 6: float, 7: int}>
     */
    private const PLAN = [
        ['GEN1', 'G1', 'BOGOTA D.C.', 'USAQUÉN', 'Calle 140 # 11-45, Usaquén, Bogotá', 4.72150, -74.03350, 3],
        ['GEN1', 'G2', 'BOGOTA D.C.', 'SUBA', 'Calle 145 # 91-19, Suba, Bogotá', 4.74400, -74.08700, 5],
        ['GEN2', 'G3', 'BOGOTA D.C.', 'KENNEDY', 'Calle 38 Sur # 78-20, Kennedy, Bogotá', 4.62930, -74.15300, 2],
        ['GEN2', 'G1', 'BOGOTA D.C.', 'FONTIBÓN', 'Carrera 100 # 17-50, Fontibón, Bogotá', 4.67720, -74.14180, 4],
        ['GEN1', 'G3', 'BOGOTA D.C.', 'CHAPINERO', 'Carrera 13 # 63-39, Chapinero, Bogotá', 4.64970, -74.06400, 6],
        ['GEN2', 'G2', 'BOGOTA D.C.', 'BOSA', 'Calle 65 Sur # 80-15, Bosa, Bogotá', 4.61900, -74.18800, 3],
        ['GEN3', 'G1', 'SOACHA', null, 'Carrera 7 # 13-20, Soacha', 4.57940, -74.21680, 4],
        ['GEN3', 'G2', 'FUNZA', null, 'Calle 15 # 12-40, Funza', 4.71660, -74.21170, 5],
        ['GEN3', 'G3', 'MOSQUERA', null, 'Carrera 3 # 3-50, Mosquera', 4.70590, -74.23020, 2],
        ['GEN1', 'G1', 'CHÍA', null, 'Carrera 9 # 11-50, Chía', 4.86160, -74.05700, 3],
    ];

    /** Ubicación de la base del Subgestor y de las plantas (sus direcciones están en el centro de Bogotá). */
    private const BASE_LOCATIONS = [
        'S' => [4.62300, -74.11000],
        'G1' => [4.60770, -74.07350],
        'G2' => [4.60850, -74.07280],
        'G3' => [4.60930, -74.07210],
    ];

    private const WASTE_NAMES = ['Trapos contaminados', 'Filtros de aceite', 'Envases plásticos', 'Lodos de proceso', 'Material absorbente',
        'Guantes de nitrilo', 'Papel impregnado', 'Cartuchos de tóner', 'Residuos de pintura', 'Arena de limpieza', 'Empaques metálicos',
        'Escoria de soldadura', 'Polvo de lijado', 'Lámparas', 'Baterías usadas', 'Retal de caucho', 'Viruta metálica', 'Aceite usado'];

    private string $from;

    private string $prefix;

    /** @var array<string, Organization> */
    private array $orgs = [];

    /** @var array<string, Branch> */
    private array $branches = [];

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    public function handle(): int
    {
        if ($this->refusesOutsideLocal()) {
            return self::FAILURE;
        }

        $this->from = strtoupper((string) $this->option('from'));
        $this->prefix = strtoupper((string) $this->option('prefix'));
        $count = (int) $this->option('count');

        if ($count < 1 || $count > count(self::PLAN)) {
            $this->error('--count debe estar entre 1 y '.count(self::PLAN).'.');

            return self::FAILURE;
        }

        foreach (['S', 'G1', 'G2', 'G3', 'GEN1', 'GEN2', 'GEN3'] as $key) {
            $branch = Branch::query()->where('code', "{$this->from}_{$key}")->first();

            if ($branch === null) {
                $this->error("No está la base de la demo {$this->from}: corra antes `demo:full-cycle --prefix={$this->from}`.");

                return self::FAILURE;
            }

            $this->branches[$key] = $branch;
            $this->orgs[$key] = Organization::query()->findOrFail($branch->organization_id);
        }

        config(['queue.default' => 'sync', 'mail.default' => 'array']);
        $this->bypassThrottle();

        $this->line(' Ubicación confirmada de la base del Subgestor y de las plantas');
        $this->confirmBaseLocations();

        foreach (array_slice(self::PLAN, 0, $count) as $index => $plan) {
            $this->line(sprintf(' Solicitud %d de %d', $index + 1, $count));
            $this->prepareRequest($index + 1, ...$plan);
        }

        $this->table(['Solicitud', 'Generador', 'Sede', 'Municipio / localidad', 'Gestor', 'Residuos', 'Kg', 'Fecha deseada'], $this->rows);
        $this->info('Listo. Programe con '.strtolower("{$this->from}.s.logistica").' (contraseña: '.DemoFullCycleCommand::PASSWORD.').');

        return self::SUCCESS;
    }

    private function user(string $org, string $role = 'ADMINISTRADOR'): User
    {
        $username = strtolower($this->from.'.'.$org.'.'.str_replace(['Í', 'Ó'], ['I', 'O'], $role));

        return User::query()->where('username', $username)->first() ?? throw new RuntimeException("No existe el usuario {$username}.");
    }

    private function confirmBaseLocations(): void
    {
        foreach (self::BASE_LOCATIONS as $key => [$latitude, $longitude]) {
            $branch = $this->branches[$key]->fresh();

            if ($branch->hasConfirmedLocation()) {
                continue;
            }

            $this->api($this->user($key), 'POST', "branches/{$branch->id}/location/confirm", [
                'expected_location_version' => (int) $branch->location_version,
                'latitude' => $latitude, 'longitude' => $longitude, 'acknowledge_warnings' => true,
            ]);
        }
    }

    private function prepareRequest(int $number, string $generator, string $gestor, string $municipalityName, ?string $localityName, string $address, float $latitude, float $longitude, int $wasteCount): void
    {
        $marker = sprintf('%s-%02d', $this->prefix, $number);
        $admin = $this->user($generator);
        $branch = $this->branch($number, $generator, $municipalityName, $localityName, $address, $latitude, $longitude);
        $wastes = [];

        for ($k = 1; $k <= $wasteCount; $k++) {
            $wastes[] = $this->waste($generator, $gestor, $number, $k);
        }

        $request = WasteServiceRequest::query()->where('organization_id', $this->orgs[$generator]->id)->where('observations', $marker)->first();

        if ($request === null) {
            $unitId = (int) MeasurementUnit::query()->where('code', 'KG')->value('id');
            $items = array_map(function (Waste $waste) use ($gestor, $unitId) {
                $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->where('organization_id', $this->orgs[$gestor]->id)->where('is_active', true)->firstOrFail();
                $kg = $this->estimatedKg($waste->code);

                return ['waste_id' => $waste->id, 'waste_treatment_approval_id' => $approval->id, 'estimated_quantity' => $kg, 'estimated_weight' => $kg, 'measurement_unit_id' => $unitId];
            }, $wastes);

            $created = $this->api($admin, 'POST', 'service-requests', [
                'branch_id' => $branch->id, 'counterparty_organization_id' => $this->orgs['S']->id,
                'requested_collection_date' => $this->businessDay(intdiv($number - 1, 2))->toDateString(),
                'observations' => $marker, 'items' => $items,
            ]);
            $request = WasteServiceRequest::query()->findOrFail($created['service_request']['id'] ?? $created['data']['id'] ?? $created['id']);
        }

        $status = fn () => $request->fresh()->serviceStatus?->code;

        if ($status() === 'DRAFT') {
            $this->api($admin, 'POST', "service-requests/{$request->id}/submit");
        }

        if (in_array($status(), ['SUBMITTED', 'UNDER_REVIEW'], true)) {
            $this->api($this->user('S'), 'POST', "service-requests/{$request->id}/approve");
        }

        if ($status() === 'INTERMEDIARY_APPROVED') {
            $this->api($this->user($gestor), 'POST', "service-requests/{$request->id}/approve");
        }

        $request = $request->fresh(['items', 'branch.municipality', 'branch.locality']);
        $this->rows[] = [
            $request->request_code, $this->orgs[$generator]->legal_name, $branch->name,
            $request->branch->municipality?->name.($request->branch->locality ? ' / '.$request->branch->locality->name : ''),
            $this->orgs[$gestor]->legal_name, $request->items->count(),
            number_format((float) $request->items->sum('estimated_weight'), 2, ',', '.'),
            $request->requested_collection_date?->toDateString(),
        ];
    }

    /** Sede nueva del generador, creada por su Administrador con la ubicación confirmada. */
    private function branch(int $number, string $generator, string $municipalityName, ?string $localityName, string $address, float $latitude, float $longitude): Branch
    {
        $code = sprintf('%s_%02d', $this->prefix, $number);
        $existing = Branch::query()->where('organization_id', $this->orgs[$generator]->id)->where('code', $code)->first();

        if ($existing !== null) {
            if (! $existing->hasConfirmedLocation()) {
                $this->api($this->user($generator), 'POST', "branches/{$existing->id}/location/confirm", [
                    'expected_location_version' => (int) $existing->location_version, 'latitude' => $latitude, 'longitude' => $longitude, 'acknowledge_warnings' => true,
                ]);
            }

            return $existing->fresh();
        }

        $municipality = Municipality::query()->where('name', $municipalityName)
            ->whereHas('department', fn ($query) => $query->whereIn('name', ['BOGOTÁ D.C.', 'CUNDINAMARCA']))->firstOrFail();
        $locality = $localityName === null ? null : Locality::query()->where('municipality_id', $municipality->id)->where('name', $localityName)->firstOrFail();
        $place = $locality?->name ?? $municipality->name;

        $created = $this->api($this->user($generator), 'POST', 'branches', [
            'branch_type_id' => (int) BranchType::query()->where('code', 'OPR')->value('id'),
            'code' => $code,
            'name' => sprintf('Sede %s %s', $this->prefix, mb_convert_case(mb_strtolower($place), MB_CASE_TITLE)),
            'country_id' => (int) Country::query()->where('iso_code', 'CO')->value('id'),
            'department_id' => (int) $municipality->department_id,
            'municipality_id' => $municipality->id,
            'locality_id' => $locality?->id,
            'address' => $address,
            'phone' => '601556'.str_pad((string) $number, 4, '0', STR_PAD_LEFT),
            'email' => strtolower("{$code}@example.com"),
            'location' => ['latitude' => $latitude, 'longitude' => $longitude, 'acknowledge_warnings' => true],
        ]);

        return Branch::query()->findOrFail($created['branch']['id'] ?? $created['data']['id'] ?? $created['id']);
    }

    /** Residuo nuevo del generador, declarado y evaluado en cadena para el gestor. */
    private function waste(string $generator, string $gestor, int $number, int $k): Waste
    {
        $admin = $this->user($generator);
        $code = sprintf('%s-%02d-R%d', $this->prefix, $number, $k);
        $waste = Waste::query()->where('organization_id', $this->orgs[$generator]->id)->where('code', $code)->first();

        if ($waste === null) {
            $name = self::WASTE_NAMES[($number * 3 + $k) % count(self::WASTE_NAMES)];
            $created = $this->api($admin, 'POST', 'wastes', [
                'code' => $code, 'name' => sprintf('%s %s %02d-%d', $this->prefix, $name, $number, $k),
                'description' => "Residuo de demostración para {$gestor}.",
                'waste_category_id' => (int) WasteCategory::query()->where('code', 'INDUSTRIAL')->value('id'),
                'quantity' => 50, 'measurement_unit_id' => (int) MeasurementUnit::query()->where('code', 'KG')->value('id'),
                'generation_frequency_id' => (int) GenerationFrequency::query()->where('code', 'MONTHLY')->value('id'),
                'physical_state_id' => PhysicalState::query()->orderBy('id')->value('id'),
            ]);
            $waste = Waste::query()->findOrFail($created['waste']['id']);
        }

        if ($waste->status === Waste::STATUS_DRAFT) {
            $this->api($admin, 'POST', "wastes/{$waste->id}/submit");
            $waste->refresh();
        }

        if ($waste->status !== Waste::STATUS_APPROVED) {
            $this->evaluateInChain($waste, $generator, $gestor);
        }

        return $waste->fresh();
    }

    /** Spec 008: Subgestor reenvía al Gestor; el Gestor asigna el tratamiento y aprueba; el Subgestor aprueba lo técnico. */
    private function evaluateInChain(Waste $waste, string $generator, string $gestor): void
    {
        $root = WasteEvaluationRequest::query()->where('waste_id', $waste->id)->whereNull('parent_request_id')->latest('id')->first();

        if ($root === null) {
            $this->api($this->user($generator), 'POST', "wastes/{$waste->id}/evaluation-requests", ['recipient_organization_id' => $this->orgs['S']->id]);
            $root = WasteEvaluationRequest::query()->where('waste_id', $waste->id)->whereNull('parent_request_id')->latest('id')->firstOrFail();
        }

        $child = WasteEvaluationRequest::query()->where('parent_request_id', $root->id)->latest('id')->first();

        if ($child === null) {
            $this->api($this->user('S'), 'POST', "evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $this->orgs[$gestor]->id]);
            $child = WasteEvaluationRequest::query()->where('parent_request_id', $root->id)->latest('id')->firstOrFail();
        }

        if ($child->waste_treatment_approval_id === null) {
            $branchTreatment = BranchTreatment::query()->where('branch_id', $this->branches[$gestor]->id)->where('is_active', true)->orderBy('id')->firstOrFail();
            $this->api($this->user($gestor), 'POST', "evaluation-requests/{$child->id}/assign-treatment", ['branch_treatment_id' => $branchTreatment->id]);
            $child->refresh();
        }

        $approval = WasteTreatmentApproval::query()->findOrFail($child->waste_treatment_approval_id);

        if ($approval->technical_status !== 'APPROVED') {
            $this->api($this->user($gestor), 'POST', "treatment-approvals/{$approval->id}/approve-technical");
            $approval->refresh();
        }

        if ($approval->intermediary_technical_status !== 'APPROVED') {
            $this->api($this->user('S'), 'POST', "treatment-approvals/{$approval->id}/intermediary/approve-technical");
        }
    }

    /** Kilos estimados (15 a 480), deterministas por residuo. */
    private function estimatedKg(string $code): string
    {
        return number_format(15 + (abs(crc32($code)) % 46500) / 100, 2, '.', '');
    }

    /** `$offset`-ésimo día hábil (lunes a viernes) desde mañana, en Bogotá. */
    private function businessDay(int $offset): Carbon
    {
        $day = Carbon::now('America/Bogota')->startOfDay()->addDay();

        while ($day->isWeekend()) {
            $day->addDay();
        }

        for ($i = 0; $i < $offset; $i++) {
            do {
                $day->addDay();
            } while ($day->isWeekend());
        }

        return $day;
    }
}
