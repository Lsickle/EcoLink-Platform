<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\BranchTreatment;
use App\Models\BranchType;
use App\Models\BusinessRole;
use App\Models\Certificate;
use App\Models\CertificateSignature;
use App\Models\Conciliation;
use App\Models\Country;
use App\Models\Department;
use App\Models\File;
use App\Models\GenerationFrequency;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\MeasurementUnit;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationContact;
use App\Models\OrganizationStatus;
use App\Models\Person;
use App\Models\PhysicalState;
use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use App\Models\Role;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Models\SubgestorGestorRelationship;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\Treatment;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserStatus;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteServiceRequest;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WeightDistribution;
use App\Services\BranchPrimaryService;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use App\Services\Storage\UnplacedQuantity;
use App\Services\Treatments\TreatmentBalance;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demo de la spec 029 (pedido del usuario): un ciclo completo y real en la
 * base local — 3 generadores con 20 residuos cada uno, un Subgestor que
 * intermedia y transporta y 3 gestores con tratamientos distintos — hasta los
 * certificados emitidos con tres firmas.
 *
 * Las organizaciones, sedes, personas y usuarios se crean como los seeders de
 * demo. TODO lo demás pasa por la API real (`/api/admin/...`), despachada en
 * proceso con el usuario que corresponde: validaciones, policies, workflows,
 * ledger de cantidades y compromisos, como en el navegador. Solo se omite el
 * limitador de peticiones (no es una regla de negocio) y las colas y correos
 * corren en sync/array para que el flujo sea determinista.
 *
 * Idempotente: cada paso mira si ya ocurrió (por los nombres y códigos con el
 * prefijo) y continúa desde donde quedó. Solo en `local` o `testing` y
 * contra la base local (B8, N3: host real de la conexión `pgsql`,
 * `127.0.0.1` o `localhost`, y sin `DB_URL`). Los
 * firmantes de los certificados son las personas de los usuarios
 * (Clarification 15).
 */
class DemoFullCycleCommand extends Command
{
    protected $signature = 'demo:full-cycle
        {--prefix=D029 : Prefijo de organizaciones, usuarios, residuos y referencias}
        {--wastes-per-generator=20 : Residuos por generador (se reparten entre los 3 gestores)}';

    protected $description = 'Demo de la spec 029: ciclo completo (solicitudes → recolección → descargue → tratamiento → certificados con tres firmas) por la API real.';

    public const PASSWORD = 'password';

    /** B8: hosts de la base local (servicio `pgsql` de Sail o esta máquina). */
    public const LOCAL_DATABASE_HOSTS = ['pgsql', '127.0.0.1', 'localhost'];

    /** @var array<string, string> gestor => código del tratamiento */
    private const TREATMENTS = ['G1' => 'INCINERACION', 'G2' => 'TRATAMIENTO_TERMICO_SIN_COMBUSTION', 'G3' => 'RELLENO_SEGURIDAD'];

    private string $prefix;

    /** @var array<string, Organization> */
    public array $orgs = [];

    /** @var array<string, Branch> */
    public array $branches = [];

    /** @var array<string, User> clave "ORG:ROL" */
    public array $users = [];

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('demo:full-cycle solo corre en local o testing.');

            return self::FAILURE;
        }

        // B8, N3: y solo contra la base local (el contenedor de Sail o esta
        // máquina), con el host de la conexión real. Con `DB_URL` no se corre:
        // la URL puede apuntar a otra base aunque `DB_HOST` diga local.
        if (filled(config('database.connections.'.config('database.default').'.url'))) {
            $this->error('demo:full-cycle no corre con DB_URL definido; use DB_HOST con la base local.');

            return self::FAILURE;
        }

        $host = (string) DB::connection()->getConfig('host');

        if (! in_array(strtolower($host), self::LOCAL_DATABASE_HOSTS, true)) {
            $this->error("demo:full-cycle solo corre contra la base local (host {$host}).");

            return self::FAILURE;
        }

        $this->prefix = strtoupper((string) $this->option('prefix'));
        config(['queue.default' => 'sync', 'mail.default' => 'array']);
        $this->bypassThrottle();

        $this->step('Organizaciones, sedes y usuarios', fn () => $this->setupOrganizations());
        $this->step('Vínculos Generador → Subgestor → Gestor', fn () => $this->setupRelationships());
        $this->step('Tratamientos habilitados en las plantas', fn () => $this->setupBranchTreatments());
        $this->step('Residuos declarados y evaluados en cadena', fn () => $this->setupWastes());
        $this->step('Solicitudes de cargue (una por generador y gestor) y su aprobación', fn () => $this->setupServiceRequests());
        $this->step('Vehículo y conductor del Subgestor', fn () => $this->setupFleet());
        $this->step('Recorrido con 9 recolecciones y 3 descargues, confirmado', fn () => $this->setupRoute());
        $this->step('Ejecución: salida y recolecciones con las cantidades cargadas', fn () => $this->executePickups());
        $this->step('Tolerancia de descargue del 2 % en las plantas y el Subgestor', fn () => $this->setupTolerances());
        $this->step('Solicitudes de descargue aprobadas (Subgestor y planta)', fn () => $this->approveUnloadRequests());
        $this->step('Descargue en las 3 plantas: declaración, pesaje y cierre', fn () => $this->executeUnloads());
        $this->step('Conciliación acordada de los grupos fuera de tolerancia', fn () => $this->conciliate());
        $this->step('Manejo: Agrupado en G1 y G2, Por residuo en G3', fn () => $this->setupHandling());
        $this->step('Distribución del Subgestor confirmada', fn () => $this->distribute());
        $this->step('Almacenamiento: piso, área y parte de lo recibido ubicado', fn () => $this->setupStorage());
        $this->step('Tratamientos por partes (con salida del almacenamiento) y finalizados', fn () => $this->treat());
        $this->step('Logo del gestor en G1 y G2 (G3 sin logo)', fn () => $this->setupLogos());
        $this->step('Certificados: tres firmas y emitidos; un borrador listo por gestor sin firmar', fn () => $this->certify());

        $this->info('Listo.');

        return self::SUCCESS;
    }

    private function step(string $title, callable $callback): void
    {
        $this->line("<info>▶</info> {$title}");
        $callback();
    }

    /**
     * Petición a la API como `$user`. Falla con el cuerpo de la respuesta si
     * no es 2xx (salvo los códigos aceptados).
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $accept
     * @return array<string, mixed>
     */
    /**
     * Las tres casillas, cada una por quien tiene su rol. El nombre y el
     * documento los pone el servidor con la persona del usuario
     * (Clarification 15); cada firma envía el `content_hash` del detalle
     * (Clarification 14). Una casilla firmada sobre el contenido vigente no
     * se vuelve a firmar; si una firma responde 409 `SIGNED_CONTENT_CHANGED`
     * (cambió lo tratado), se firma todo una vez más.
     */
    private function signCertificate(string $gestor, Certificate $certificate): void
    {
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            foreach ([['OPERATIONS', 'OPERACIONES'], ['PLANT_DIRECTION', 'DIRECCION_PLANTA'], ['LOGISTICS', 'LOGÍSTICA']] as [$slot, $role]) {
                $certificate = $certificate->fresh();

                if ($certificate->isIssued() || CertificateSignature::query()->where('certificate_id', $certificate->id)->where('slot', $slot)
                    ->where('signed_content_hash', CertificateService::draftContentHash($certificate))->exists()) {
                    continue;
                }

                // Clarification 14: se firma la huella que muestra el detalle.
                $signer = $this->user($gestor, $role);
                $detail = $this->api($signer, 'GET', "certificates/{$certificate->uuid}");
                $response = $this->api($signer, 'POST', "certificates/{$certificate->uuid}/issue", [
                    'expected_version' => $detail['data']['version'], 'slot' => $slot,
                    'signature' => $this->signaturePng("cer-{$certificate->id}-{$slot}"),
                    'content_hash' => $detail['data']['content_hash'],
                ], [409]);

                if ($response['_status'] === 409) {
                    continue 2;
                }
            }

            return;
        }

        throw new RuntimeException("No se pudo emitir el certificado {$certificate->uuid}: su contenido cambió dos veces mientras se firmaba.");
    }

    public function api(User $user, string $method, string $uri, array $data = [], array $accept = []): array
    {
        Auth::forgetGuards();
        Auth::guard('sanctum')->setUser($user);
        Auth::setUser($user);

        $method = strtoupper($method);
        $request = Request::create('/api/admin/'.ltrim($uri, '/'), $method, $method === 'GET' ? $data : [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'demo:full-cycle',
        ], $method === 'GET' ? null : json_encode($data));

        $response = app(HttpKernel::class)->handle($request);
        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getContent(), true) ?? [];

        if (($status < 200 || $status >= 300) && ! in_array($status, $accept, true)) {
            throw new RuntimeException("{$method} {$uri} como {$user->username} → {$status}: ".mb_substr((string) $response->getContent(), 0, 1500));
        }

        return ['_status' => $status, ...$body];
    }

    private function bypassThrottle(): void
    {
        $passthrough = new class
        {
            public function handle($request, \Closure $next, ...$arguments)
            {
                return $next($request);
            }
        };

        app()->instance(ThrottleRequests::class, $passthrough);
        app()->instance(ThrottleRequestsWithRedis::class, $passthrough);
    }

    private function user(string $org, string $role = 'ADMINISTRADOR'): User
    {
        return $this->users["{$org}:{$role}"] ?? throw new RuntimeException("No existe el usuario {$org}:{$role}.");
    }

    private function setupRelationships(): void
    {
        $subgestor = $this->orgs['S'];

        foreach (['GEN1', 'GEN2', 'GEN3'] as $generator) {
            if (! GeneratorSubgestorRelationship::query()->where('generator_organization_id', $this->orgs[$generator]->id)->where('subgestor_organization_id', $subgestor->id)->where('is_active', true)->exists()) {
                $this->api($this->user('S'), 'POST', 'generator-subgestor-relationships', ['generator_organization_id' => $this->orgs[$generator]->id]);
            }
        }

        foreach (['G1', 'G2', 'G3'] as $gestor) {
            if (! SubgestorGestorRelationship::query()->where('gestor_organization_id', $this->orgs[$gestor]->id)->where('subgestor_organization_id', $subgestor->id)->where('is_active', true)->exists()) {
                $this->api($this->user('S'), 'POST', 'subgestor-gestor-relationships', ['gestor_organization_id' => $this->orgs[$gestor]->id]);
            }
        }
    }

    /** @var array<string, BranchTreatment> */
    public array $branchTreatments = [];

    private function setupBranchTreatments(): void
    {
        foreach (self::TREATMENTS as $gestor => $code) {
            $treatmentId = (int) Treatment::query()->where('code', $code)->value('id');
            $existing = BranchTreatment::query()->where('branch_id', $this->branches[$gestor]->id)->where('treatment_id', $treatmentId)->first();

            if ($existing === null) {
                $this->api($this->user($gestor), 'POST', 'branch-treatments', [
                    'branch_id' => $this->branches[$gestor]->id, 'treatment_id' => $treatmentId,
                    'internal_code' => "{$this->prefix}-{$gestor}-TRT", 'operational_name' => "{$this->prefix} {$gestor} tratamiento",
                    'valid_from' => now('America/Bogota')->subMonth()->toDateString(), 'allows_mixed_waste' => true,
                    'environmental_license_number' => "LIC-{$this->prefix}-{$gestor}",
                ]);
                $existing = BranchTreatment::query()->where('branch_id', $this->branches[$gestor]->id)->where('treatment_id', $treatmentId)->firstOrFail();
            }

            $this->branchTreatments[$gestor] = $existing;
        }
    }

    /** @var array<string, list<Waste>> generador => residuos */
    public array $wastes = [];

    /**
     * 20 residuos por generador, repartidos entre los 3 gestores (7, 7, 6):
     * declarados, evaluados por el Subgestor (reenvío al Gestor), con el
     * tratamiento asignado y las técnicas del Gestor y del Subgestor (spec 008).
     */
    private function setupWastes(): void
    {
        $perGenerator = (int) $this->option('wastes-per-generator');
        $categoryId = (int) WasteCategory::query()->where('code', 'INDUSTRIAL')->value('id');
        $unitId = (int) MeasurementUnit::query()->where('code', 'KG')->value('id');
        $frequencyId = (int) GenerationFrequency::query()->where('code', 'MONTHLY')->value('id');
        $physicalStateId = PhysicalState::query()->orderBy('id')->value('id');
        $names = ['Trapos contaminados', 'Filtros de aceite', 'Envases plásticos', 'Lodos de proceso', 'Material absorbente', 'Guantes de nitrilo',
            'Papel impregnado', 'Cartuchos de tóner', 'Residuos de pintura', 'Arena de limpieza', 'Empaques metálicos', 'Escoria de soldadura',
            'Polvo de lijado', 'Lámparas', 'Baterías usadas', 'Retal de caucho', 'Viruta metálica', 'Espuma de poliuretano', 'Tierra contaminada', 'Madera tratada'];

        foreach (['GEN1', 'GEN2', 'GEN3'] as $g => $generator) {
            $admin = $this->user($generator);

            for ($i = 1; $i <= $perGenerator; $i++) {
                $gestor = $this->gestorFor($i);
                $code = sprintf('%s-%s-R%02d', $this->prefix, $generator, $i);
                $waste = Waste::query()->where('organization_id', $this->orgs[$generator]->id)->where('code', $code)->first();

                if ($waste === null) {
                    $created = $this->api($admin, 'POST', 'wastes', [
                        'code' => $code, 'name' => sprintf('%s %s %s', $this->prefix, $names[($i - 1) % count($names)], $generator),
                        'description' => "Residuo de demostración para {$gestor}.", 'waste_category_id' => $categoryId,
                        'quantity' => 50, 'measurement_unit_id' => $unitId, 'generation_frequency_id' => $frequencyId, 'physical_state_id' => $physicalStateId,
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

                $this->wastes[$generator][] = $waste->fresh();
            }
        }
    }

    /** Gestor del residuo número `$i` (1..n): G1, G2, G3 en bloques de 7, 7 y 6. */
    public function gestorFor(int $i): string
    {
        $size = (int) ceil(((int) $this->option('wastes-per-generator')) / 3);

        return 'G'.min(3, intdiv($i - 1, max(1, $size)) + 1);
    }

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
            $this->api($this->user($gestor), 'POST', "evaluation-requests/{$child->id}/assign-treatment", ['branch_treatment_id' => $this->branchTreatments[$gestor]->id]);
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

    /** @var array<string, WasteServiceRequest> clave "GENx:Gy" */
    public array $requests = [];

    /**
     * Una solicitud no mezcla residuos de más de un Gestor (regla de la spec
     * 011), así que cada generador hace una solicitud por gestor (20 residuos
     * en 3 solicitudes). Destinatario: el Subgestor (cadena); aprueba el
     * Subgestor y luego el Gestor.
     */
    private function setupServiceRequests(): void
    {
        $unitId = (int) MeasurementUnit::query()->where('code', 'KG')->value('id');

        foreach (['GEN1', 'GEN2', 'GEN3'] as $generator) {
            foreach (['G1', 'G2', 'G3'] as $gestor) {
                $marker = "{$this->prefix}-{$generator}-{$gestor}";
                $request = WasteServiceRequest::query()->where('organization_id', $this->orgs[$generator]->id)->where('observations', $marker)->first();

                if ($request === null) {
                    $items = [];

                    foreach ($this->wastes[$generator] as $i => $waste) {
                        if ($this->gestorFor($i + 1) !== $gestor) {
                            continue;
                        }

                        $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->where('organization_id', $this->orgs[$gestor]->id)->where('is_active', true)->firstOrFail();
                        $kg = $this->loadedKg($generator, $i + 1);
                        $items[] = ['waste_id' => $waste->id, 'waste_treatment_approval_id' => $approval->id, 'estimated_quantity' => $kg, 'estimated_weight' => $kg, 'measurement_unit_id' => $unitId];
                    }

                    $created = $this->api($this->user($generator), 'POST', 'service-requests', [
                        'branch_id' => $this->branches[$generator]->id, 'counterparty_organization_id' => $this->orgs['S']->id,
                        'requested_collection_date' => now('America/Bogota')->toDateString(), 'observations' => $marker, 'items' => $items,
                    ]);
                    $request = WasteServiceRequest::query()->findOrFail($created['service_request']['id'] ?? $created['data']['id'] ?? $created['id']);
                }

                $status = fn () => $request->fresh()->serviceStatus?->code;

                if ($status() === 'DRAFT') {
                    $this->api($this->user($generator), 'POST', "service-requests/{$request->id}/submit");
                }

                if (in_array($status(), ['SUBMITTED', 'UNDER_REVIEW'], true)) {
                    $this->api($this->user('S'), 'POST', "service-requests/{$request->id}/approve");
                }

                if ($status() === 'INTERMEDIARY_APPROVED') {
                    $this->api($this->user($gestor), 'POST', "service-requests/{$request->id}/approve");
                }

                $this->requests["{$generator}:{$gestor}"] = $request->fresh();
            }
        }
    }

    /** Kilos "reales" de un residuo (5 a 120), deterministas por generador y número. */
    public function loadedKg(string $generator, int $i): string
    {
        return number_format(5 + (abs(crc32("{$this->prefix}{$generator}{$i}")) % 11600) / 100, 2, '.', '');
    }

    public ?Vehicle $vehicle = null;

    public ?TransportPersonnel $driver = null;

    private function setupFleet(): void
    {
        $subgestor = $this->orgs['S'];
        $plate = substr(preg_replace('/[^A-Z0-9]/', '', $this->prefix), 0, 3).'029';
        $this->vehicle = Vehicle::query()->where('organization_id', $subgestor->id)->where('plate_number', $plate)->first();

        if ($this->vehicle === null) {
            $created = $this->api($this->user('S'), 'POST', 'vehicles', [
                'plate_number' => $plate, 'vehicle_type_id' => (int) VehicleType::query()->where('code', 'CAM')->value('id'),
                'branch_id' => $this->branches['S']->id, 'brand' => 'Hino', 'model' => 'Serie 500', 'manufacturing_year' => 2022,
                'max_load_capacity' => 20000, 'capacity_unit' => 'KG', 'supports_hazmat' => true,
                'soat_expiration_date' => now()->addYear()->toDateString(), 'technical_inspection_expiration' => now()->addYear()->toDateString(),
            ]);
            $this->vehicle = Vehicle::query()->findOrFail($created['vehicle']['id'] ?? $created['data']['id']);
        }

        $email = strtolower("{$this->prefix}.conductor@example.com");
        $person = Person::query()->firstOrCreate(['email' => $email], [
            'document_type' => 'CC', 'document_number' => (string) (79_000_000 + abs(crc32($this->prefix)) % 999_999),
            'first_name' => 'Conductor', 'last_name' => "{$this->prefix} Subgestor",
        ]);
        OrganizationContact::query()->updateOrCreate(
            ['contact_id' => $person->id, 'organization_id' => $subgestor->id],
            ['position_title' => 'Conductor', 'relationship_type' => 'Empleado', 'is_primary' => false, 'is_active' => true],
        );
        $this->driver = TransportPersonnel::query()->where('person_id', $person->id)->first();

        if ($this->driver === null) {
            $created = $this->api($this->user('S'), 'POST', 'transport-personnel', [
                'person_id' => $person->id, 'license_number' => "LIC-{$this->prefix}-01", 'license_category' => 'C2',
                'license_expiration_date' => now()->addYears(2)->toDateString(), 'has_hazmat_permit' => true,
            ]);
            $this->driver = TransportPersonnel::query()->findOrFail($created['transport_personnel']['id'] ?? $created['data']['id']);
        }

        // La cuenta del conductor (CONDUCTOR_AUXILIAR), ligada a su ficha: sin ella no se confirma el recorrido.
        $username = strtolower("{$this->prefix}.s.conductor");
        $account = User::query()->where('username', $username)->first();

        if ($account === null) {
            $account = new User;
            $account->forceFill([
                'username' => $username, 'email' => "{$username}@example.com", 'password_hash' => self::PASSWORD,
                'tenant_organization_id' => $subgestor->id, 'person_id' => $person->id,
                'user_status_id' => UserStatus::query()->where('code', 'ACTIVE')->value('id'), 'must_change_password' => false,
            ])->save();
        }

        UserRole::query()->updateOrCreate(['user_id' => $account->id, 'role_id' => Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->value('id')], ['is_active' => true]);
        $this->users['S:CONDUCTOR_AUXILIAR'] = $account->fresh();

        if ((int) $this->driver->fresh()->user_id !== $account->id) {
            $this->api($this->user('S'), 'POST', "transport-personnel/{$this->driver->id}/user", ['user_id' => $account->id]);
        }
    }

    public ?TransportRoute $route = null;

    private function setupRoute(): void
    {
        $marker = "{$this->prefix} recorrido demo";
        $this->route = TransportRoute::query()->where('organization_id', $this->orgs['S']->id)->where('observations', $marker)->first();

        if ($this->route === null) {
            $stops = [];

            foreach ($this->requests as $request) {
                $stops[] = [
                    'stop_type' => 'PICKUP', 'service_request_id' => $request->id,
                    'items' => $request->items()->orderBy('item_sequence')->get()->map(fn ($item) => [
                        'waste_service_request_item_id' => $item->id, 'scheduled_quantity' => (float) $item->estimated_quantity,
                    ])->all(),
                ];
            }

            foreach (['G1', 'G2', 'G3'] as $gestor) {
                $stops[] = ['stop_type' => 'UNLOAD', 'unload_branch_id' => $this->branches[$gestor]->id];
            }

            $created = $this->api($this->user('S', 'LOGÍSTICA'), 'POST', 'collection-routes', [
                'vehicle_id' => $this->vehicle->id, 'transport_personnel_id' => $this->driver->id, 'start_branch_id' => $this->branches['S']->id,
                'departure_at' => now()->toIso8601String(), 'planned_end_at' => now()->addHours(10)->toIso8601String(),
                'observations' => $marker, 'stops' => $stops,
            ]);
            $this->route = TransportRoute::query()->findOrFail($created['collection_route']['id']);
        }

        if ($this->route->fresh()->statusCode() === 'BOR') {
            $this->api($this->user('S', 'LOGÍSTICA'), 'POST', "collection-routes/{$this->route->id}/confirm", ['expected_version' => $this->route->fresh()->version]);
        }

        $this->route = $this->route->fresh();
    }

    /** Versión vigente del recorrido (cambia con cada acción). */
    private function routeVersion(): int
    {
        return (int) TransportRoute::query()->whereKey($this->route->id)->value('version');
    }

    private function logistics(): User
    {
        return $this->user('S', 'LOGÍSTICA');
    }

    private function executePickups(): void
    {
        $route = "collection-routes/{$this->route->id}";

        if ($this->route->fresh()->statusCode() === 'CONF') {
            $this->api($this->logistics(), 'POST', "{$route}/start", ['expected_version' => $this->routeVersion()]);
        }

        foreach ($this->route->stops()->orderBy('stop_sequence')->get() as $stop) {
            if ($stop->transport_schedule_id === null) {
                continue;
            }

            $items = TransportScheduleItem::query()->where('transport_schedule_id', $stop->transport_schedule_id)->with('wasteServiceRequestItem')->orderBy('id')->get();

            if ($stop->fresh()->execution_status === TransportRouteStop::STATUS_PENDING) {
                $this->checkpoint($stop, 'arrive');
                $this->api($this->logistics(), 'POST', "{$route}/stops/{$stop->id}/collect", [
                    'expected_version' => $this->routeVersion(),
                    'items' => $items->map(fn ($item) => ['transport_schedule_item_id' => $item->id, 'actual_quantity' => (float) $item->wasteServiceRequestItem->estimated_quantity])->values()->all(),
                ]);
            }

            $this->signLoadManifest($stop);
            $this->checkpoint($stop, 'depart');
        }
    }

    /**
     * Manifiesto de cargue de la recolección (spec 013): en sitio, el
     * conductor registra la firma del encargado del Generador y la suya.
     */
    private function signLoadManifest(TransportRouteStop $stop): void
    {
        $manifest = ManifestLoad::query()->where('transport_route_stop_id', $stop->id)->latest('id')->firstOrFail();
        $driver = $this->user('S', 'CONDUCTOR_AUXILIAR');
        $signed = fn (string $role) => ManifestLoadSignature::query()->where('manifest_load_id', $manifest->id)->where('signer_role', $role)->exists();
        $generator = $stop->transportSchedule?->sourceBranch?->organization?->legal_name ?? 'Generador';

        if (! $signed('GENERATOR_REPRESENTATIVE')) {
            $fresh = $manifest->fresh();
            $this->api($driver, 'POST', "manifest-loads/{$manifest->id}/signatures", [
                'role' => 'GENERATOR_REPRESENTATIVE', 'expected_version' => $fresh->version, 'content_hash' => $fresh->content_hash,
                'signature_png' => $this->signaturePng("rep-{$manifest->id}"), 'signer_name' => "Encargado {$generator}",
                'signer_document_type' => 'CC', 'signer_document_number' => (string) (52_000_000 + $manifest->id),
            ]);
        }

        if (! $signed('DRIVER')) {
            $fresh = $manifest->fresh();
            $this->api($driver, 'POST', "manifest-loads/{$manifest->id}/signatures", [
                'role' => 'DRIVER', 'expected_version' => $fresh->version, 'content_hash' => $fresh->content_hash,
                'signature_png' => $this->signaturePng("drv-{$manifest->id}"),
            ]);
        }
    }

    /** Trazo de firma PNG dibujado por el servidor (GD), distinto por semilla. */
    public function signaturePng(string $seed): string
    {
        $width = 480;
        $height = 160;
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        $ink = imagecolorallocate($image, 20, 30, 90);
        imagesetthickness($image, 3);
        $phase = (abs(crc32($seed)) % 628) / 100;
        $amplitude = 25 + abs(crc32($seed.'a')) % 25;
        $previous = null;

        for ($x = 30; $x <= $width - 30; $x += 4) {
            $y = (int) ($height / 2 + $amplitude * sin($x / 28 + $phase) * (0.6 + 0.4 * cos($x / 90)));

            if ($previous !== null) {
                imageline($image, $previous[0], $previous[1], $x, $y, $ink);
            }

            $previous = [$x, $y];
        }

        imageline($image, 40, $height - 30, $width - 60, $height - 34, $ink);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    private function approveUnloadRequests(): void
    {
        foreach (UnloadRequest::query()->where('transport_route_id', $this->route->id)->orderBy('id')->get() as $unloadRequest) {
            $gestor = $this->gestorOfBranch((int) $unloadRequest->receiving_branch_id);
            $status = fn () => $unloadRequest->fresh()->unloadRequestStatus?->code;

            if ($status() === 'SUBMITTED') {
                $this->api($unloadRequest->requiresIntermediaryApproval() ? $this->user('S') : $this->user($gestor, 'OPERACIONES'), 'POST', "unload-requests/{$unloadRequest->id}/approve");
            }

            if ($status() === 'INTERMEDIARY_APPROVED') {
                $this->api($this->user($gestor, 'OPERACIONES'), 'POST', "unload-requests/{$unloadRequest->id}/approve");
            }
        }
    }

    private function setupTolerances(): void
    {
        foreach (['G1' => 'GESTOR', 'G2' => 'GESTOR', 'G3' => 'GESTOR', 'S' => 'SUBGESTOR'] as $org => $roleCode) {
            $roleId = (int) BusinessRole::query()->where('code', $roleCode)->value('id');
            $current = OrganizationBusinessRole::query()->where('organization_id', $this->orgs[$org]->id)->where('business_role_id', $roleId)->value('unload_tolerance_percent');

            if ($current === null) {
                $this->api($this->user($org), 'PUT', "organizations/{$this->orgs[$org]->id}/business-roles/{$roleId}/unload-tolerance", ['unload_tolerance_percent' => 2]);
            }
        }
    }

    /** Spec 019: la planta propone el punto medio entre lo declarado y lo pesado; el Subgestor acepta. */
    private function conciliate(): void
    {
        foreach ($this->routeGroups() as $group) {
            if (! $group->requires_conciliation) {
                continue;
            }

            $gestor = $this->gestorOfOrganization((int) $group->gestor_organization_id);
            $conciliation = Conciliation::query()->where('unload_reception_group_id', $group->id)->first();

            if ($conciliation === null) {
                $agreed = bcdiv(bcadd((string) $group->declared_unload_kg, (string) $group->received_weight_kg, 3), '2', 2);
                $created = $this->api($this->user($gestor, 'OPERACIONES'), 'POST', 'conciliations', [
                    'unload_reception_group_id' => $group->id, 'quantity_kg' => $agreed,
                    'reason' => 'La báscula de la planta y la del transportador difieren; se acuerda el punto medio.',
                ]);
                $conciliation = Conciliation::query()->where('unload_reception_group_id', $group->id)->firstOrFail();
            }

            if ($conciliation->agreed_at === null) {
                $pending = DB::table('conciliation_proposals')->where('conciliation_id', $conciliation->id)->where('status', 'PENDING')->value('uuid');
                $this->api($this->user('S', 'LOGÍSTICA'), 'POST', "conciliations/{$conciliation->uuid}/accept", ['proposal_uuid' => $pending]);
            }
        }
    }

    /** @return Collection<int, UnloadReceptionGroup> */
    private function routeGroups()
    {
        return UnloadReceptionGroup::query()
            ->whereIn('unload_reception_id', UnloadReception::query()->where('transport_route_id', $this->route->id)->select('id'))
            ->orderBy('id')->get();
    }

    public function gestorOfOrganization(int $organizationId): string
    {
        foreach (['G1', 'G2', 'G3'] as $gestor) {
            if ($this->orgs[$gestor]->id === $organizationId) {
                return $gestor;
            }
        }

        throw new RuntimeException("La organización {$organizationId} no es un gestor de la demo.");
    }

    /** Spec 028: el grupo de G3 se maneja Por residuo (el resto queda Agrupado, como se sugiere con Subgestor). */
    private function setupHandling(): void
    {
        foreach ($this->routeGroups() as $group) {
            $gestor = $this->gestorOfOrganization((int) $group->gestor_organization_id);
            $handling = ReceptionGroupHandling::query()->where('unload_reception_group_id', $group->id)->firstOrFail();
            $wanted = $gestor === 'G3' ? 'PER_WASTE' : 'GROUPED';

            if ($handling->mode !== $wanted) {
                $this->api($this->user($gestor, 'OPERACIONES'), 'PUT', "reception-group-handlings/{$handling->id}", ['expected_version' => $handling->version, 'mode' => $wanted]);
            }
        }
    }

    /** Spec 020: el Subgestor reparte por generador lo sugerido y confirma. */
    private function distribute(): void
    {
        $receptionIds = UnloadReception::query()->where('transport_route_id', $this->route->id)->pluck('id');

        foreach (WeightDistribution::query()->whereIn('unload_reception_id', $receptionIds)->whereNull('annulled_at')->orderBy('id')->get() as $distribution) {
            if ($distribution->confirmed_at !== null) {
                continue;
            }

            $cells = collect(WeightDistributionMatrix::for($distribution)->cells())->map(fn (array $cell) => $cell['suggested_kg'])->all();
            $this->api($this->user('S', 'LOGÍSTICA'), 'PUT', "weight-distributions/{$distribution->uuid}", ['expected_version' => $distribution->version, 'cells' => $cells]);
            $this->api($this->user('S', 'LOGÍSTICA'), 'POST', "weight-distributions/{$distribution->uuid}/confirm", ['expected_version' => $distribution->fresh()->version]);
        }
    }

    /** @var array<string, int> gestor => id del espacio */
    public array $spaces = [];

    /** Spec 026/027: un piso y un área de 5.000 kg por planta; se ubica una parte de lo recibido. */
    private function setupStorage(): void
    {
        foreach (['G1', 'G2', 'G3'] as $gestor) {
            $branch = $this->branches[$gestor];
            $space = BranchLocation::query()->storageSpaces()->where('branch_id', $branch->id)->orderBy('id')->first();

            if ($space === null) {
                $floor = $this->api($this->user($gestor), 'POST', "branches/{$branch->id}/storage-floors", ['name' => 'Piso 1'])['data'];
                $area = $this->api($this->user($gestor), 'POST', "storage-floors/{$floor['id']}/areas", [
                    'name' => 'Bodega principal', 'shape' => 'RECT', 'x' => 1, 'y' => 1, 'length' => 20, 'width' => 12,
                    'height_m' => 5, 'max_capacity' => 5000, 'capacity_unit' => 'KG', 'warn_pct' => 70, 'crit_pct' => 90,
                ])['data'];
                $space = BranchLocation::query()->findOrFail($area['spaces'][0]['id']);
            }

            $this->spaces[$gestor] = $space->id;

            foreach ($this->lotsOf($gestor) as $index => $lot) {
                if ($lot->kind === 'PER_WASTE' && $index % 6 !== 0) {
                    continue;
                }

                if (StorageMovement::query()->where('received_lot_id', $lot->id)->exists()) {
                    continue;
                }

                $unplaced = UnplacedQuantity::forLots([$lot->id])[$lot->id];
                $kg = $lot->kind === 'GROUPED' ? bcmul($unplaced, '0.3', 3) : $unplaced;

                if (bccomp($kg, '0', 3) === 1) {
                    $this->api($this->user($gestor, 'OPERACIONES'), 'POST', 'storage-placements', ['lot_uuid' => $lot->uuid, 'space_id' => $space->id, 'quantity_kg' => $kg]);
                }
            }
        }
    }

    /** @return Collection<int, ReceivedLot> */
    private function lotsOf(string $gestor)
    {
        return ReceivedLot::query()
            ->whereIn('unload_reception_group_id', $this->routeGroups()->where('gestor_organization_id', $this->orgs[$gestor]->id)->pluck('id'))
            ->orderBy('id')->get()->values();
    }

    /**
     * Spec 025/028/027: tratamientos por partes. Agrupado: uno con el 60 %
     * (lo almacenado sale del espacio) y otro con el resto. Por residuo: uno
     * con todos los residuos, con la salida de los almacenados. Inicio hace 3
     * días; fin, ayer y hoy.
     */
    private function treat(): void
    {
        foreach (['G1', 'G2', 'G3'] as $gestor) {
            $lots = $this->lotsOf($gestor);
            $bt = $this->branchTreatments[$gestor];
            $operator = $this->user($gestor, 'OPERACIONES');

            if (WasteTreatmentExecutionInput::query()->whereIn('received_lot_id', $lots->pluck('id'))->exists()) {
                continue;
            }

            $sources = fn (array $lotIds) => StoragePlacement::query()->whereIn('received_lot_id', $lotIds)->where('quantity_kg', '>', 0)->get()
                ->map(fn ($placement) => ['placement_uuid' => $placement->uuid, 'quantity_kg' => (string) $placement->quantity_kg])->values()->all();
            $finalize = function (array $created, string $finishedOn) use ($operator) {
                $execution = WasteTreatmentExecution::query()->where('uuid', $created['data']['uuid'])->firstOrFail();
                $this->api($operator, 'PUT', "treatment-executions/{$execution->uuid}", ['expected_version' => $execution->version, 'method_applied' => $execution->treatment?->name]);
                $this->api($operator, 'POST', "treatment-executions/{$execution->uuid}/finalize", ['expected_version' => $execution->fresh()->version, 'finished_on' => $finishedOn]);
            };
            $base = ['branch_id' => $bt->branch_id, 'treatment_id' => $bt->treatment_id, 'started_on' => now('America/Bogota')->toDateString()];

            if ($lots->first()?->kind === 'GROUPED') {
                $lot = $lots->first();
                $cap = TreatmentBalance::forLots([$lot->id])[$lot->id]['available_kg'];
                $first = bcmul($cap, '0.6', 3);
                $finalize($this->api($operator, 'POST', 'treatment-executions', [...$base, 'lot_uuids' => [$lot->uuid],
                    'quantities' => [['lot_uuid' => $lot->uuid, 'quantity_kg' => $first]], 'storage_sources' => $sources([$lot->id])]), now('America/Bogota')->toDateString());
                $finalize($this->api($operator, 'POST', 'treatment-executions', [...$base, 'lot_uuids' => [$lot->uuid], 'storage_sources' => []]), now('America/Bogota')->toDateString());
            } else {
                $finalize($this->api($operator, 'POST', 'treatment-executions', [...$base, 'lot_uuids' => $lots->pluck('uuid')->all(),
                    'storage_sources' => $sources($lots->pluck('id')->all())]), now('America/Bogota')->toDateString());
            }
        }
    }

    /** No hay API para el logo de una organización: se guarda como los seeders (archivo + `logo_file_id`). */
    private function setupLogos(): void
    {
        foreach (['G1' => [21, 128, 61], 'G2' => [29, 78, 216]] as $gestor => $rgb) {
            $organization = $this->orgs[$gestor]->fresh();

            if ($organization->logo_file_id !== null) {
                continue;
            }

            $image = imagecreatetruecolor(200, 64);
            imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
            $color = imagecolorallocate($image, ...$rgb);
            imagefilledellipse($image, 32, 32, 56, 56, $color);
            imagestring($image, 5, 23, 24, $gestor, imagecolorallocate($image, 255, 255, 255));
            imagestring($image, 5, 70, 14, "{$this->prefix} {$gestor}", $color);
            imagestring($image, 3, 70, 36, 'Gestion ambiental', $color);
            ob_start();
            imagepng($image);
            $png = (string) ob_get_clean();
            imagedestroy($image);

            $stored = Str::uuid().'.png';
            $path = "files/organizations/{$organization->id}/logo/{$stored}";
            Storage::disk('local')->put($path, $png);
            $file = File::query()->forceCreate([
                'tenant_organization_id' => $organization->id, 'entity_type' => 'ORGANIZATION', 'entity_id' => $organization->id,
                'file_category' => 'LOGO', 'original_filename' => "logo-{$gestor}.png", 'stored_filename' => $stored, 'file_extension' => 'png',
                'mime_type' => 'image/png', 'file_size_bytes' => strlen($png), 'file_hash_sha256' => hash('sha256', $png),
                'storage_provider' => 'local', 'storage_path' => $path, 'uploaded_by_user_id' => $this->user($gestor)->id, 'uploaded_at' => now(),
            ]);
            $organization->forceFill(['logo_file_id' => $file->id])->save();
        }
    }

    /** @var list<array{gestor: string, generator: string, code: ?string, uuid: string, status: string}> */
    public array $certificates = [];

    /**
     * Spec 029: firman Operaciones, Dirección de planta y Logística (cada uno
     * su casilla); la última emite. Se deja sin firmar el borrador del
     * Generador Tres de cada gestor (listo para probar la firma).
     */
    private function certify(): void
    {
        foreach (['G1', 'G2', 'G3'] as $gestor) {
            foreach (['GEN1', 'GEN2', 'GEN3'] as $generator) {
                $request = $this->requests["{$generator}:{$gestor}"];
                $certificate = Certificate::query()->where('service_request_id', $request->id)->where('gestor_organization_id', $this->orgs[$gestor]->id)->where('is_current', true)->first();

                if ($certificate === null) {
                    app(CertificateReadiness::class)->evaluate($request->id, $this->orgs[$gestor]->id);
                    $certificate = Certificate::query()->where('service_request_id', $request->id)->where('gestor_organization_id', $this->orgs[$gestor]->id)->where('is_current', true)->first()
                        ?? throw new RuntimeException("No se preparó el borrador del certificado de {$generator} con {$gestor}.");
                }

                if ($generator !== 'GEN3' && $certificate->isDraft()) {
                    $this->signCertificate($gestor, $certificate);
                }

                $certificate = $certificate->fresh();
                $this->certificates[] = ['gestor' => $gestor, 'generator' => $generator, 'code' => $certificate->certificate_code, 'uuid' => $certificate->uuid, 'status' => $certificate->isIssued() ? 'EMITIDO' : 'BORRADOR'];
            }
        }

        $this->table(['Gestor', 'Generador', 'Código', 'Estado', 'UUID'], array_map(fn (array $row) => [$row['gestor'], $row['generator'], $row['code'] ?? '—', $row['status'], $row['uuid']], $this->certificates));
    }

    public function gestorOfBranch(int $branchId): string
    {
        foreach (['G1', 'G2', 'G3'] as $gestor) {
            if ($this->branches[$gestor]->id === $branchId) {
                return $gestor;
            }
        }

        throw new RuntimeException("La sede {$branchId} no es de un gestor de la demo.");
    }

    /**
     * En cada planta: llegada, recepción declarada por el transportador
     * (lo cargado), pesaje de la planta (G1 fuera de tolerancia: +8 %; G2 y
     * G3 casi igual), descargado y salida.
     */
    private function executeUnloads(): void
    {
        $route = "collection-routes/{$this->route->id}";

        foreach ($this->route->stops()->whereNull('transport_schedule_id')->orderBy('stop_sequence')->get() as $stop) {
            $gestor = $this->gestorOfBranch((int) $stop->unload_branch_id);
            $this->checkpoint($stop, 'arrive');
            $opened = $this->api($this->logistics(), 'GET', "{$route}/stops/{$stop->id}/reception");
            $reception = UnloadReception::query()->where('transport_route_stop_id', $stop->id)->firstOrFail();
            $groups = $reception->groups()->orderBy('id')->get();

            if ($reception->status === 'OPEN') {
                $this->api($this->logistics(), 'POST', "{$route}/stops/{$stop->id}/reception/declare", [
                    'expected_version' => $reception->version,
                    'groups' => $groups->map(fn ($group) => ['id' => $group->id, 'declared_unload_kg' => (float) $group->loaded_weight_kg])->values()->all(),
                ]);
                $reception->refresh();
            }

            if ($reception->status === 'DECLARED') {
                $factor = $gestor === 'G1' ? '1.08' : '0.997';
                $this->api($this->user($gestor, 'OPERACIONES'), 'POST', "unload-receptions/{$reception->id}/weigh", [
                    'expected_version' => $reception->version,
                    'groups' => $reception->groups()->orderBy('id')->get()->map(fn ($group) => ['id' => $group->id, 'received_weight_kg' => (float) bcmul((string) $group->declared_unload_kg, $factor, 3)])->values()->all(),
                ]);
                $reception->refresh();
            }

            // MDE (spec 015): firma la planta y luego el conductor; con las dos se cierra el descargue.
            $manifest = ManifestUnload::query()->where('transport_route_stop_id', $stop->id)->latest('id')->firstOrFail();

            foreach ([['RECEIVER', $this->user($gestor, 'OPERACIONES')], ['CARRIER', $this->user('S', 'CONDUCTOR_AUXILIAR')]] as [$role, $signer]) {
                if (! ManifestUnloadSignature::query()->where('manifest_unload_id', $manifest->id)->where('signer_role', $role)->exists()) {
                    $this->api($signer, 'POST', "manifest-unloads/{$manifest->id}/signatures", [
                        'role' => $role, 'expected_version' => $manifest->fresh()->version, 'signature_png' => $this->signaturePng("mde-{$role}-{$manifest->id}"),
                    ]);
                }
            }

            $this->checkpoint($stop, 'depart');
        }
    }

    /** Llegada o salida de una parada, si aún no está marcada. */
    private function checkpoint(TransportRouteStop $stop, string $action): void
    {
        $type = $action === 'arrive' ? 'ARRIVAL' : 'DEPARTURE';
        $exists = TransportRouteCheckpoint::query()->where('transport_route_stop_id', $stop->id)->where('checkpoint_type', $type)->whereNull('voided_at')->exists();

        if (! $exists) {
            $this->api($this->logistics(), 'POST', "collection-routes/{$this->route->id}/stops/{$stop->id}/{$action}", ['expected_version' => $this->routeVersion()]);
        }
    }

    private function setupOrganizations(): void
    {
        $statusId = OrganizationStatus::query()->where('code', 'ACT')->value('id');
        $colombia = Country::query()->where('iso_code', 'CO')->value('id');
        $department = Department::query()->where('name', 'BOGOTÁ D.C.')->value('id');
        $municipality = Municipality::query()->where('name', 'BOGOTA D.C.')->where('department_id', $department)->value('id');
        $specs = [
            'S' => ['SUBGESTOR', 'Subgestor Transportes', 'OPR', ['ADMINISTRADOR', 'LOGÍSTICA']],
            'G1' => ['GESTOR', 'Gestor Incineración', 'PLT', ['ADMINISTRADOR', 'OPERACIONES', 'LOGÍSTICA', 'DIRECCION_PLANTA']],
            'G2' => ['GESTOR', 'Gestor Autoclave', 'PLT', ['ADMINISTRADOR', 'OPERACIONES', 'LOGÍSTICA', 'DIRECCION_PLANTA']],
            'G3' => ['GESTOR', 'Gestor Celda de Seguridad', 'PLT', ['ADMINISTRADOR', 'OPERACIONES', 'LOGÍSTICA', 'DIRECCION_PLANTA']],
            'GEN1' => ['GENERATOR', 'Generador Uno', 'PLT', ['ADMINISTRADOR']],
            'GEN2' => ['GENERATOR', 'Generador Dos', 'PLT', ['ADMINISTRADOR']],
            'GEN3' => ['GENERATOR', 'Generador Tres', 'PLT', ['ADMINISTRADOR']],
        ];
        $userStatusId = UserStatus::query()->where('code', 'ACTIVE')->value('id');
        $base = 900_000 + (abs(crc32($this->prefix)) % 9_000) * 10;

        foreach (array_keys($specs) as $index => $key) {
            [$businessRole, $name, $branchType, $roles] = $specs[$key];
            $organization = Organization::query()->firstOrCreate(
                ['tax_id' => (string) ($base * 10 + $index)],
                [
                    'legal_name' => "{$this->prefix} {$name} S.A.S.", 'trade_name' => "{$this->prefix} {$name}", 'tax_id_type' => 'NIT',
                    'organization_status_id' => $statusId, 'is_active' => true, 'country_code' => 'CO', 'risk_level' => 'bajo',
                ],
            );
            OrganizationBusinessRole::query()->updateOrCreate(
                ['organization_id' => $organization->id, 'business_role_id' => BusinessRole::query()->where('code', $businessRole)->value('id')],
                ['assigned_at' => now(), 'is_active' => true],
            );
            $organization->enableAllSidebarModulesByDefault();

            $branch = Branch::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'code' => "{$this->prefix}_{$key}"],
                [
                    'branch_type_id' => BranchType::query()->where('code', $branchType)->value('id'),
                    'name' => $businessRole === 'GESTOR' ? "Planta {$this->prefix} {$key}" : "Sede {$this->prefix} {$key}",
                    'status' => 'ACTIVE', 'country_id' => $colombia, 'department_id' => $department, 'municipality_id' => $municipality,
                    'address' => 'Calle '.(20 + $index).' # 10-'.(10 + $index).', Bogotá', 'phone' => '601555'.str_pad((string) $index, 4, '0', STR_PAD_LEFT),
                    'email' => strtolower("{$this->prefix}.{$key}@example.com"), 'is_active' => true,
                    'latitude' => 4.65 + $index / 100, 'longitude' => -74.08 - $index / 100,
                ],
            );
            BranchPrimaryService::assignIfMissing($branch);

            $this->orgs[$key] = $organization->fresh();
            $this->branches[$key] = $branch->fresh();

            foreach ($roles as $roleIndex => $roleCode) {
                $username = strtolower($this->prefix.'.'.$key.'.'.str_replace(['Í', 'Ó'], ['I', 'O'], $roleCode));
                $user = User::query()->where('username', $username)->first();
                // Clarification 15: el firmante del certificado es esta persona (nombre y documento).
                $label = mb_strtolower(str_replace('_', ' ', $roleCode));
                $firstName = mb_strtoupper(mb_substr($label, 0, 1)).mb_substr($label, 1);

                if ($user === null) {
                    $person = Person::query()->firstOrCreate(['email' => "{$username}@example.com"], [
                        'document_type' => 'CC', 'document_number' => (string) ($base * 100 + $index * 10 + $roleIndex),
                        'first_name' => $firstName, 'last_name' => "{$this->prefix} {$key}",
                    ]);
                    $user = new User;
                    $user->forceFill([
                        'username' => $username, 'email' => "{$username}@example.com", 'password_hash' => self::PASSWORD,
                        'tenant_organization_id' => $organization->id, 'person_id' => $person->id, 'user_status_id' => $userStatusId,
                        'must_change_password' => false,
                    ])->save();
                } elseif ($user->person !== null && $user->person->first_name !== $firstName) {
                    $user->person->forceFill(['first_name' => $firstName])->save();
                }

                UserRole::query()->updateOrCreate(
                    ['user_id' => $user->id, 'role_id' => Role::query()->where('code', $roleCode)->value('id')],
                    ['is_active' => true],
                );

                $this->users["{$key}:{$roleCode}"] = $user->fresh();
            }
        }
    }
}
