<?php

use App\Jobs\ProcessWasteBulkImportJob;
use App\Models\BranchWasteExclusion;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\HazardCharacteristic;
use App\Models\Organization;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\UnCode;
use App\Models\User;
use App\Models\UserStatus;
use App\Models\Waste;
use App\Models\WasteBulkImport;
use App\Models\WasteBulkImportItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\WasteBulkImportFixtures as Fx;

// Spec 018 (T005, T006, T014, T015; FR-003 a FR-009, SC-003, research R1,
// R3, R5): el job procesa la carga de Residuos por bloques reanudables.
// Bloques chicos (3 filas) para no crear cientos de residuos por test.
// Prefijo `pwbi`.

beforeEach(function () {
    // La copia temporal (R10.8 de la spec 001) va bajo storage_path(); en los
    // tests, a un directorio propio para no crear `tmp-bulk/` en el storage
    // real (la suite corre como root y el worker como sail).
    $this->app->useStoragePath(sys_get_temp_dir().'/pwbi-storage-'.getmypid());
    Fx::seedCatalogs();
    Storage::fake(config('filesystems.bulk_imports_disk'));
    Queue::fake();
    ProcessWasteBulkImportJob::$blockSize = 3;
});

afterEach(function () {
    ProcessWasteBulkImportJob::$blockSize = ProcessWasteBulkImportJob::BLOCK_SIZE;
});

/**
 * @return array{actor: User, acting: Organization}
 */
function pwbiOwn(array $branches = ['Planta Norte']): array
{
    $acting = Fx::organization($branches);

    return ['actor' => Fx::actor(['wastes.create'], $acting->id), 'acting' => $acting];
}

/**
 * @param  list<array<string, string|null>|null>  $rows
 */
function pwbiImport(array $rows, ?array $scenario = null): WasteBulkImport
{
    $scenario ??= pwbiOwn();

    return Fx::storedImport($scenario['actor'], $scenario['acting'], Fx::xlsx($rows));
}

function pwbiRunBlock(WasteBulkImport $import): void
{
    app()->call([new ProcessWasteBulkImportJob($import->uuid), 'handle']);
}

/** Ejecuta bloques hasta que la carga quede en un estado final. */
function pwbiRunAll(WasteBulkImport $import, int $maxBlocks = 20): int
{
    $blocks = 0;
    do {
        pwbiRunBlock($import);
        $blocks++;
        $import->refresh();
    } while (! $import->isFinal() && $blocks < $maxBlocks);

    return $blocks;
}

function pwbiLostConnection(): QueryException
{
    return new QueryException('pgsql', 'insert into security_logs', [], new PDOException('SSL connection has been closed unexpectedly'));
}

/**
 * Error de base con su SQLSTATE (deadlock, serialización, lock timeout).
 */
function pwbiDatabaseError(string $sqlState, string $message): QueryException
{
    $previous = new class($message, $sqlState) extends PDOException
    {
        public function __construct(string $message, string $sqlState)
        {
            parent::__construct($message);
            $this->code = $sqlState;
            $this->errorInfo = [$sqlState, 7, $message];
        }
    };

    return new QueryException('pgsql', 'insert into wastes', [], $previous);
}

/**
 * Lo que deja una carga en la base, sin ids: los residuos con sus
 * clasificaciones y exclusiones, y la auditoría por fila.
 *
 * @return array<string, mixed>
 */
function pwbiSnapshot(Organization $organization): array
{
    $strip = fn (array $metadata) => collect($metadata)->except(['waste_id', 'branch_id', 'organization_id', 'bulk_import_id', 'origin', 'requested_at'])->all();

    $wastes = Waste::query()->where('organization_id', $organization->id)->orderBy('id')
        ->with(['wasteStreams:id,code', 'unCodes:id,code', 'hazardCharacteristics:id,code'])->get()
        ->map(fn (Waste $waste) => [
            'name' => $waste->name,
            'code' => $waste->code,
            'status' => $waste->status,
            'waste_danger' => $waste->waste_danger,
            'quantity' => (float) $waste->quantity,
            'streams' => $waste->wasteStreams->pluck('code')->sort()->values()->all(),
            'un_codes' => $waste->unCodes->pluck('code')->sort()->values()->all(),
            'hazards' => $waste->hazardCharacteristics->pluck('code')->sort()->values()->all(),
            'excluded_branches' => BranchWasteExclusion::query()->where('waste_id', $waste->id)
                ->join('branches', 'branches.id', '=', 'branch_waste_exclusions.branch_id')->orderBy('branches.name')->pluck('branches.name')->all(),
        ])->all();

    $logs = fn (string $event) => SecurityLog::query()->where('event_type', $event)->orderBy('description')->get()
        ->map(fn (SecurityLog $log) => ['description' => $log->description, 'metadata' => $strip($log->metadata ?? []), 'user_id' => $log->user_id])->all();

    return ['wastes' => $wastes, 'WASTE_CREATED' => $logs('WASTE_CREATED'), 'BRANCH_WASTE_EXCLUDED' => $logs('BRANCH_WASTE_EXCLUDED')];
}

/**
 * Archivo mixto de la equivalencia (T005): con sede, sin sede, peligrosas
 * con corrientes o solo código UN, no peligrosa, errores de catálogo, de
 * obligatorios, de clasificación, de sede y de código repetido, y una fila
 * vacía en medio.
 *
 * @return list<array<string, string|null>|null>
 */
function pwbiMixedRows(): array
{
    return [
        ['nombre' => 'Con Sede A', 'sede' => 'Sede A'],
        ['nombre' => 'Sin Sede No Peligroso', 'sede' => null, 'codigos_corrientes' => null, 'codigos_caracteristicas_peligrosidad' => null],
        ['nombre' => 'Solo UN', 'sede' => 'Sede B', 'codigos_corrientes' => null, 'codigos_un' => 'UN1993'],
        ['nombre' => 'Categoría Rara', 'sede' => 'Sede A', 'categoria_residuo' => 'NO_EXISTE'],
        null,
        ['nombre' => 'Sin Cantidad', 'sede' => 'Sede A', 'cantidad' => null],
        ['nombre' => 'Corriente Sin Peligrosidad', 'sede' => 'Sede A', 'codigos_caracteristicas_peligrosidad' => null],
        ['nombre' => 'Sede Inexistente', 'sede' => 'Sede Z'],
        ['nombre' => 'Código Repetido', 'sede' => 'Sede A', 'codigo_residuo' => 'RES-DUP'],
        ['nombre' => 'Con Código', 'sede' => 'Sede C', 'codigo_residuo' => 'RES-777'],
        ['nombre' => 'Peligroso Sin Sede', 'sede' => null],
        ['nombre' => null, 'sede' => null, 'unidad_medida' => null],
    ];
}

// ---- Configuración (R1) ----

test('spec 018 R1 el job va en la cola bulk-import con timeout 75, sin tope de intentos, 3 excepciones, 6 horas de ventana, backoff 10/30 y sin solaparse por carga', function () {
    $this->freezeTime();
    $job = new ProcessWasteBulkImportJob('0b9a6f2e-6d1c-4c55-8f5e-0c3c7c2d6a22');
    $middleware = $job->middleware();

    expect($job->queue)->toBe('bulk-import')
        ->and(ProcessWasteBulkImportJob::QUEUE)->toBe('bulk-import')
        ->and(ProcessWasteBulkImportJob::BLOCK_SIZE)->toBe(200)
        ->and($job->timeout)->toBe(75)
        ->and($job->tries)->toBe(0)
        ->and($job->maxExceptions)->toBe(3)
        ->and($job->retryUntil()->equalTo(now()->addHours(6)))->toBeTrue()
        ->and(ProcessWasteBulkImportJob::RETRY_WINDOW_MINUTES)->toBe(360)
        ->and($job->backoff)->toBe([10, 30])
        ->and($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe('bulk-import:0b9a6f2e-6d1c-4c55-8f5e-0c3c7c2d6a22')
        ->and($middleware[0]->expiresAfter)->toBe(120);
});

// ---- T005: equivalencia con la carga síncrona (FR-003, FR-006) ----

test('spec 018 T005 FR-003 FR-006 equivalencia: residuos, clasificaciones, exclusiones, auditoría por fila, errores e ítems coinciden con la carga síncrona', function () {
    $scenario = pwbiOwn(['Sede A', 'Sede B', 'Sede C']);
    ['actor' => $actor, 'acting' => $acting] = $scenario;
    UnCode::factory()->create(['code' => 'UN1993']);
    HazardCharacteristic::query()->where('code', 'TOX')->update(['name' => 'Tóxico']);
    Waste::factory()->create(['organization_id' => $acting->id, 'code' => 'RES-DUP', 'name' => 'Ya existía', 'quantity' => 1]);
    $import = Fx::storedImport($actor, $acting, Fx::xlsx(pwbiMixedRows()));

    pwbiRunAll($import);
    $import->refresh()->load(['resultItems', 'errorItems']);

    $job = [
        'snapshot' => pwbiSnapshot($acting),
        'created' => $import->created_count,
        'errors' => collect($import->parse_errors)
            ->concat($import->errorItems->map(fn (WasteBulkImportItem $item) => ['row' => $item->excel_row, 'message' => $item->error_message]))
            ->sortBy('row')->values()->all(),
        'items' => $import->resultItems->map(fn (WasteBulkImportItem $item) => [
            'name' => $item->waste_name, 'code' => $item->waste_code, 'branch_name' => $item->branch_name, 'waste_danger_name' => $item->waste_danger_name,
        ])->all(),
    ];

    // Resultado de `WasteBulkImportService::import()` (la carga síncrona) para
    // este mismo archivo, capturado el 2026-11-21 antes de retirarlo,
    // comparándolo en vivo contra el job dentro de una transacción revertida
    // (mismo procedimiento que la spec 001). Los errores, ordenados por fila.
    $waste = fn (string $name, string $code, ?string $danger, array $streams, array $unCodes, array $hazards, array $excluded, float $quantity = 10.0) => [
        'name' => $name, 'code' => $code, 'status' => 'BR', 'waste_danger' => $danger, 'quantity' => $quantity,
        'streams' => $streams, 'un_codes' => $unCodes, 'hazards' => $hazards, 'excluded_branches' => $excluded,
    ];
    $log = fn (string $description) => ['description' => $description, 'metadata' => ['source' => 'BULK_IMPORT'], 'user_id' => $actor->id];
    $excludedLog = fn (string $name, string $from, string $only) => $log("Residuo '{$name}' excluido de la sucursal '{$from}' por carga masiva (solo aplica en '{$only}').");

    expect($import->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($job)->toBe([
            'snapshot' => [
                'wastes' => [
                    $waste('Ya existía', 'RES-DUP', null, [], [], [], [], 1.0),
                    $waste('Con Sede A', 'RES-0001', 'TOX', ['Y8'], [], ['TOX'], ['Sede B', 'Sede C']),
                    $waste('Sin Sede No Peligroso', 'RES-0002', null, [], [], [], []),
                    $waste('Solo UN', 'RES-0003', 'TOX', [], ['UN1993'], ['TOX'], ['Sede A', 'Sede C']),
                    $waste('Con Código', 'RES-777', 'TOX', ['Y8'], [], ['TOX'], ['Sede A', 'Sede B']),
                    $waste('Peligroso Sin Sede', 'RES-0778', 'TOX', ['Y8'], [], ['TOX'], []),
                ],
                'WASTE_CREATED' => [
                    $log("Residuo 'Con Código' creado por carga masiva."),
                    $log("Residuo 'Con Sede A' creado por carga masiva."),
                    $log("Residuo 'Peligroso Sin Sede' creado por carga masiva."),
                    $log("Residuo 'Sin Sede No Peligroso' creado por carga masiva."),
                    $log("Residuo 'Solo UN' creado por carga masiva."),
                ],
                'BRANCH_WASTE_EXCLUDED' => [
                    $excludedLog('Con Código', 'Sede A', 'Sede C'),
                    $excludedLog('Con Código', 'Sede B', 'Sede C'),
                    $excludedLog('Con Sede A', 'Sede B', 'Sede A'),
                    $excludedLog('Con Sede A', 'Sede C', 'Sede A'),
                    $excludedLog('Solo UN', 'Sede A', 'Sede B'),
                    $excludedLog('Solo UN', 'Sede C', 'Sede B'),
                ],
            ],
            'created' => 5,
            'errors' => [
                ['row' => 5, 'message' => "'NO_EXISTE' no es un valor activo de categoria_residuo. Elígelo de la lista de la plantilla."],
                ['row' => 7, 'message' => 'Fila 7: faltan cantidad.'],
                ['row' => 8, 'message' => 'Fila 8: Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).'],
                ['row' => 9, 'message' => "No existe una sede activa 'Sede Z' en esta organización."],
                ['row' => 10, 'message' => 'Ya existe un residuo con este código en la organización.'],
                ['row' => 13, 'message' => 'Fila 13: faltan nombre, unidad_medida.'],
            ],
            'items' => [
                ['name' => 'Con Sede A', 'code' => 'RES-0001', 'branch_name' => 'Sede A', 'waste_danger_name' => 'Tóxico'],
                ['name' => 'Sin Sede No Peligroso', 'code' => 'RES-0002', 'branch_name' => null, 'waste_danger_name' => null],
                ['name' => 'Solo UN', 'code' => 'RES-0003', 'branch_name' => 'Sede B', 'waste_danger_name' => 'Tóxico'],
                ['name' => 'Con Código', 'code' => 'RES-777', 'branch_name' => 'Sede C', 'waste_danger_name' => 'Tóxico'],
                ['name' => 'Peligroso Sin Sede', 'code' => 'RES-0778', 'branch_name' => null, 'waste_danger_name' => 'Tóxico'],
            ],
        ]);
});

// ---- T006: bloques, reanudación y cierre (FR-004, FR-005, SC-003) ----

test('spec 018 FR-004 R1 procesa por bloques: el primero fija los totales, cada bloque despacha el siguiente y el último cierra en COMPLETED', function () {
    $import = pwbiImport([...Fx::validRows(7), ['nombre' => 'Sin Cantidad', 'cantidad' => null]]);

    pwbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_PROCESSING)
        ->and($import->started_at)->not->toBeNull()
        ->and($import->total_rows)->toBe(8)
        ->and($import->total_valid_rows)->toBe(7)
        ->and($import->parse_errors)->toBe([['row' => 9, 'message' => 'Fila 9: faltan cantidad.']])
        ->and($import->next_row_index)->toBe(3)
        ->and($import->processed_rows)->toBe(4)
        ->and($import->created_count)->toBe(3)
        ->and($import->error_count)->toBe(1);
    Queue::assertPushedOn('bulk-import', ProcessWasteBulkImportJob::class, fn (ProcessWasteBulkImportJob $job) => $job->bulkImportUuid === $import->uuid);

    $startedAt = $import->started_at;
    pwbiRunBlock($import);
    pwbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($import->finished_at)->not->toBeNull()
        ->and($import->started_at->equalTo($startedAt))->toBeTrue()
        ->and($import->next_row_index)->toBe(7)
        ->and($import->processed_rows)->toBe(8)
        ->and($import->created_count)->toBe(7)
        ->and(WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->count())->toBe(7);
    Queue::assertPushed(ProcessWasteBulkImportJob::class, 2);
});

test('spec 018 FR-003 un archivo sin filas cierra en COMPLETED con el error de hoy', function () {
    $import = pwbiImport([]);

    pwbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($import->total_rows)->toBe(0)
        ->and($import->total_valid_rows)->toBe(0)
        ->and($import->created_count)->toBe(0)
        ->and($import->error_count)->toBe(1)
        ->and($import->parse_errors)->toBe([['row' => 1, 'message' => 'El archivo no tiene filas de residuos para procesar.']]);
    Queue::assertNothingPushed();
});

test('spec 018 FR-005 SC-003 con una falla a mitad, el reintento sigue desde la fila sin confirmar: un residuo, un WASTE_CREATED y un BRANCH_WASTE_EXCLUDED por fila', function () {
    $import = pwbiImport(Fx::validRows(7, ['sede' => 'Sede A']), pwbiOwn(['Sede A', 'Sede B']));

    // Se cae la conexión al auditar el residuo 5 (índice 4), una sola vez.
    $failures = 0;
    SecurityLog::creating(function (SecurityLog $log) use (&$failures) {
        if ($log->event_type === 'WASTE_CREATED' && str_contains($log->description, "'Residuo 5'") && $failures++ === 0) {
            throw pwbiLostConnection();
        }
    });

    pwbiRunBlock($import);
    expect(fn () => pwbiRunBlock($import))->toThrow(QueryException::class);

    $import->refresh();
    expect($import->status)->toBe(WasteBulkImport::STATUS_PROCESSING)
        ->and($import->next_row_index)->toBe(4)
        ->and($import->error_count)->toBe(0)
        ->and(Waste::query()->where('name', 'Residuo 5')->exists())->toBeFalse();

    pwbiRunAll($import);
    $import->refresh();

    $wasteIds = Waste::query()->where('organization_id', $import->acting_organization_id)->pluck('id');
    expect($import->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($import->created_count)->toBe(7)
        ->and($import->error_count)->toBe(0)
        ->and(WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->where('outcome', 'ERROR')->exists())->toBeFalse()
        ->and($wasteIds)->toHaveCount(7)
        ->and(Waste::query()->whereIn('id', $wasteIds)->pluck('name')->sort()->values()->all())->toBe(collect(range(1, 7))->map(fn ($n) => "Residuo {$n}")->sort()->values()->all())
        ->and(BranchWasteExclusion::query()->whereIn('waste_id', $wasteIds)->count())->toBe(7);

    $created = SecurityLog::query()->where('event_type', 'WASTE_CREATED')->get();
    $excluded = SecurityLog::query()->where('event_type', 'BRANCH_WASTE_EXCLUDED')->get();
    expect($created)->toHaveCount(7)
        ->and($created->map(fn ($log) => $log->metadata['waste_id'])->sort()->values()->all())->toBe($wasteIds->sort()->values()->all())
        ->and($excluded)->toHaveCount(7)
        ->and($excluded->map(fn ($log) => $log->metadata['waste_id'])->unique()->count())->toBe(7);
});

test('spec 018 R1 si el ítem de la fila ya existe con el cursor desfasado, la fila se salta sin error', function () {
    $import = pwbiImport(Fx::validRows(2));
    WasteBulkImportItem::factory()->created()->create(['waste_bulk_import_id' => $import->id, 'row_index' => 0, 'excel_row' => 2, 'waste_name' => 'Residuo 1']);

    pwbiRunAll($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($import->next_row_index)->toBe(2)
        ->and($import->created_count)->toBe(1)
        ->and($import->error_count)->toBe(0)
        ->and(Waste::query()->where('name', 'Residuo 1')->exists())->toBeFalse()
        ->and(Waste::query()->where('name', 'Residuo 2')->exists())->toBeTrue()
        ->and(WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->count())->toBe(2);
});

test('spec 018 FR-003 un error de fila (validación o interno) registra su ítem ERROR con el mensaje de hoy y la carga sigue', function () {
    $import = pwbiImport([
        ['nombre' => 'Falla La Auditoría'],
        ['nombre' => 'Categoría Rara', 'categoria_residuo' => 'NO_EXISTE'],
        ['nombre' => 'Se Audita Bien'],
    ]);
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'WASTE_CREATED' && str_contains($log->description ?? '', 'Falla La Auditoría')) {
            throw new RuntimeException('auditoría caída');
        }
    });

    pwbiRunAll($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($import->created_count)->toBe(1)
        ->and($import->error_count)->toBe(2)
        ->and($import->processed_rows)->toBe(3)
        ->and(WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->where('outcome', 'ERROR')->orderBy('row_index')->get(['excel_row', 'error_message'])->toArray())->toBe([
            ['excel_row' => 2, 'error_message' => 'No se pudo procesar esta fila por un error interno.'],
            ['excel_row' => 3, 'error_message' => "'NO_EXISTE' no es un valor activo de categoria_residuo. Elígelo de la lista de la plantilla."],
        ])
        ->and(Waste::query()->where('name', 'Falla La Auditoría')->exists())->toBeFalse();
});

test('spec 018 FR-006 el ítem CREATED copia nombre, código, sede (null = todas) y peligrosidad del residuo', function () {
    $import = pwbiImport([
        ['nombre' => 'En Planta', 'codigo_residuo' => 'RES-900'],
        ['nombre' => 'En Todas', 'sede' => null, 'codigos_corrientes' => null, 'codigos_caracteristicas_peligrosidad' => null],
    ]);

    pwbiRunAll($import);

    $items = WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->orderBy('row_index')->get();
    $first = Waste::query()->where('name', 'En Planta')->firstOrFail();
    expect($items[0]->only(['row_index', 'excel_row', 'outcome', 'waste_id', 'waste_name', 'waste_code', 'branch_name']))->toBe([
        'row_index' => 0, 'excel_row' => 2, 'outcome' => 'CREATED', 'waste_id' => $first->id, 'waste_name' => 'En Planta', 'waste_code' => 'RES-900', 'branch_name' => 'Planta Norte',
    ])
        ->and($items[0]->waste_danger_name)->toBe($first->fresh('wasteDangerCharacteristic')->wasteDangerCharacteristic?->name)
        ->and($items[1]->branch_name)->toBeNull()
        ->and($items[1]->waste_danger_name)->toBeNull();
});

test('spec 018 FR-007 dos ejecuciones del último bloque emiten un solo WASTE_BULK_IMPORT_EXECUTED con la carga, la huella y los totales de hoy', function () {
    $import = pwbiImport([...Fx::validRows(2), ['nombre' => 'Sin Cantidad', 'cantidad' => null]]);

    pwbiRunBlock($import);
    pwbiRunBlock($import);

    $logs = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_EXECUTED')->get();
    expect($logs)->toHaveCount(1)
        ->and($logs[0]->result)->toBe('SUCCESS')
        ->and($logs[0]->user_id)->toBe($import->created_by)
        ->and($logs[0]->ip_address)->toBe('203.0.113.7')
        ->and($logs[0]->description)->toBe("Carga masiva de Residuos ejecutada en nombre de la organización #{$import->acting_organization_id}: 2 creados, 1 errores.")
        ->and($logs[0]->metadata)->toMatchArray([
            'bulk_import_id' => $import->uuid,
            'origin' => 'QUEUE',
            'on_behalf_of_organization_id' => $import->acting_organization_id,
            'created' => 2,
            'errors_count' => 1,
            'file_sha256' => $import->file_sha256,
            'file_name' => 'residuos.xlsx',
        ]);
});

test('spec 018 data-model una carga en estado final no se toca', function (string $state) {
    $scenario = pwbiOwn();
    $import = Fx::storedImport($scenario['actor'], $scenario['acting'], Fx::xlsx(Fx::validRows(2)));
    $import->forceFill(['status' => $state, 'started_at' => now()->subMinute(), 'finished_at' => now(), 'total_rows' => 2, 'total_valid_rows' => 2])->save();
    $before = $import->fresh()->toArray();

    pwbiRunBlock($import);

    expect($import->fresh()->toArray())->toBe($before)
        ->and(Waste::query()->where('organization_id', $scenario['acting']->id)->exists())->toBeFalse()
        ->and(WasteBulkImportItem::query()->count())->toBe(0)
        ->and(SecurityLog::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['COMPLETED', 'FAILED']);

test('spec 018 FR-005 failed() deja la carga FAILED con un motivo genérico y la fila alcanzada, conserva lo creado y emite WASTE_BULK_IMPORT_FAILED', function () {
    $import = pwbiImport(Fx::validRows(5));
    pwbiRunBlock($import);

    (new ProcessWasteBulkImportJob($import->uuid))->failed(new RuntimeException('detalle interno que no se muestra'));
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_FAILED)
        ->and($import->failure_reason)->toBe(ProcessWasteBulkImportJob::FAILURE_REASON)
        ->and($import->failed_at_row)->toBe(5)
        ->and($import->finished_at)->not->toBeNull()
        ->and(Waste::query()->where('organization_id', $import->acting_organization_id)->count())->toBe(3)
        ->and(WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->count())->toBe(3);

    $log = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_FAILED')->sole();
    expect($log->result)->toBe('FAILURE')
        ->and($log->metadata)->toMatchArray(['bulk_import_id' => $import->uuid, 'origin' => 'QUEUE', 'failed_at_row' => 5, 'created' => 3, 'file_sha256' => $import->file_sha256])
        ->and(json_encode($log->metadata).$log->description)->not->toContain('detalle interno');

    (new ProcessWasteBulkImportJob($import->uuid))->failed(new RuntimeException('otra vez'));
    expect(SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_FAILED')->count())->toBe(1);
});

test('spec 018 R5 FR-007 los eventos por fila conservan textos y metadata de hoy y agregan la carga, origin QUEUE, requested_at, la IP y el user agent guardados', function () {
    $scenario = pwbiOwn(['Sede A', 'Sede B']);
    $import = pwbiImport([['nombre' => 'Solo En A', 'sede' => 'Sede A']], $scenario);

    pwbiRunBlock($import);

    $waste = Waste::query()->where('name', 'Solo En A')->firstOrFail();
    $sedeB = $scenario['acting']->branches()->where('name', 'Sede B')->firstOrFail();
    $queue = ['bulk_import_id' => $import->uuid, 'origin' => 'QUEUE', 'requested_at' => $import->created_at->toIso8601String()];
    $created = SecurityLog::query()->where('event_type', 'WASTE_CREATED')->sole();
    $excluded = SecurityLog::query()->where('event_type', 'BRANCH_WASTE_EXCLUDED')->sole();

    expect($created->description)->toBe("Residuo 'Solo En A' creado por carga masiva.")
        ->and($created->metadata)->toEqual(['waste_id' => $waste->id, 'organization_id' => $scenario['acting']->id, 'source' => 'BULK_IMPORT', ...$queue])
        ->and($excluded->description)->toBe("Residuo 'Solo En A' excluido de la sucursal 'Sede B' por carga masiva (solo aplica en 'Sede A').")
        ->and($excluded->metadata)->toEqual(['branch_id' => $sedeB->id, 'waste_id' => $waste->id, 'organization_id' => $scenario['acting']->id, 'source' => 'BULK_IMPORT', ...$queue]);
    foreach ([$created, $excluded] as $event) {
        expect($event->user_id)->toBe($import->created_by)
            ->and($event->ip_address)->toBe('203.0.113.7')
            ->and($event->user_agent)->toBe('Navegador de prueba/1.0');
    }
});

test('spec 018 R1 tras cada bloque no queda la copia temporal, tampoco si el bloque falla', function () {
    $import = pwbiImport(Fx::validRows(4));
    $temporary = storage_path("app/private/tmp-bulk/{$import->uuid}.xlsx");

    pwbiRunBlock($import);
    expect(file_exists($temporary))->toBeFalse();

    SecurityLog::creating(fn () => throw pwbiLostConnection());
    expect(fn () => pwbiRunBlock($import))->toThrow(QueryException::class)
        ->and(file_exists($temporary))->toBeFalse();
});

/*
 * Mismo escenario que la spec 001 (hallazgo del /code-review del
 * 2026-11-21): los releases por candado no gastan intentos y, al vencer la
 * ventana (`RETRY_WINDOW_MINUTES`), failed() cierra la carga.
 */
test('spec 018 R1 los releases por candado no agotan los intentos y al vencer la ventana failed() cierra la carga', function () {
    $import = pwbiImport(Fx::validRows(2));
    config(['queue.connections.database.retry_after' => 90]);
    app()->forgetInstance('queue');
    app()->forgetInstance('queue.worker');
    Queue::clearResolvedInstance('queue');
    app('queue')->connection('database')->pushOn(ProcessWasteBulkImportJob::QUEUE, new ProcessWasteBulkImportJob($import->uuid));

    $lockKey = (new WithoutOverlapping("bulk-import:{$import->uuid}"))->getLockKey(new ProcessWasteBulkImportJob($import->uuid));
    $worker = app('queue.worker');
    $options = new WorkerOptions(maxTries: 3, sleep: 0);

    foreach (range(1, 5) as $attempt) {
        Cache::lock($lockKey, 0)->forceRelease();
        expect(Cache::lock($lockKey, 0)->get())->toBeTrue();
        $worker->runNextJob('database', ProcessWasteBulkImportJob::QUEUE, $options);
        $this->travel(61)->seconds();
    }

    expect(DB::table('jobs')->count())->toBe(1)
        ->and((int) DB::table('jobs')->value('attempts'))->toBe(5)
        ->and($import->fresh()->status)->toBe(WasteBulkImport::STATUS_QUEUED);

    $this->travel(ProcessWasteBulkImportJob::RETRY_WINDOW_MINUTES)->minutes();
    $worker->runNextJob('database', ProcessWasteBulkImportJob::QUEUE, $options);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($import->fresh()->status)->toBe(WasteBulkImport::STATUS_FAILED)
        ->and($import->fresh()->failure_reason)->toBe(ProcessWasteBulkImportJob::FAILURE_REASON);
});

/*
 * Hallazgo de la revisión de código (2026-11-21): `retryUntil()` se fija al
 * despachar, y con 30 minutos una carga que esperaba en una cola cargada
 * fallaba sin empezar. La ventana cubre ahora 6 horas.
 */
test('spec 018 R1 un bloque despachado hace 2 horas (cola cargada) todavía no venció y se procesa', function () {
    $import = pwbiImport(Fx::validRows(2));
    app()->forgetInstance('queue');
    app()->forgetInstance('queue.worker');
    Queue::clearResolvedInstance('queue');
    app('queue')->connection('database')->pushOn(ProcessWasteBulkImportJob::QUEUE, new ProcessWasteBulkImportJob($import->uuid));

    $this->travel(2)->hours();
    app('queue.worker')->runNextJob('database', ProcessWasteBulkImportJob::QUEUE, new WorkerOptions(maxTries: 3, sleep: 0));

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($import->fresh()->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($import->fresh()->created_count)->toBe(2);
});

/*
 * Hallazgo de la revisión de código (2026-11-21): un deadlock, un fallo de
 * serialización o un lock timeout no son errores de la fila: se relanzan
 * para que el job reintente, igual que la conexión perdida.
 */
test('spec 018 FR-005 un error de concurrencia de la base no queda como ERROR de la fila: se relanza y el reintento la crea', function (string $sqlState, string $message) {
    $import = pwbiImport(Fx::validRows(4));

    // Se lanza antes de insertar el residuo 2 (índice 1), una sola vez.
    $failures = 0;
    Waste::creating(function (Waste $waste) use (&$failures, $sqlState, $message) {
        if ($waste->name === 'Residuo 2' && $failures++ === 0) {
            throw pwbiDatabaseError($sqlState, $message);
        }
    });

    expect(fn () => pwbiRunBlock($import))->toThrow(PDOException::class);

    $import->refresh();
    expect($import->status)->toBe(WasteBulkImport::STATUS_PROCESSING)
        ->and($import->next_row_index)->toBe(1)
        ->and($import->error_count)->toBe(0)
        ->and(WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->where('outcome', 'ERROR')->exists())->toBeFalse();

    pwbiRunAll($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and($import->created_count)->toBe(4)
        ->and($import->error_count)->toBe(0)
        ->and(Waste::query()->where('organization_id', $import->acting_organization_id)->count())->toBe(4);
})->with([
    'deadlock (40P01)' => ['40P01', 'SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'],
    'serialización (40001)' => ['40001', 'SQLSTATE[40001]: Serialization failure: 7 ERROR:  could not serialize access due to concurrent update'],
    'lock timeout (55P03)' => ['55P03', 'SQLSTATE[55P03]: Lock not available: 7 ERROR:  canceling statement due to lock timeout'],
]);

/*
 * B1 (revisión de seguridad, 2026-11-21): un bloque que se solapa con el
 * cierre de la carga (p. ej. `failed()` de otro intento) no sigue
 * escribiendo después de FAILED.
 */
test('spec 018 B1 si la carga pasa a FAILED a mitad del bloque, el bloque se corta sin crear más residuos ni marcar error de fila', function () {
    $import = pwbiImport(Fx::validRows(3));

    Waste::created(function (Waste $waste) use ($import) {
        if ($waste->name === 'Residuo 1') {
            DB::afterCommit(fn () => WasteBulkImport::query()->whereKey($import->id)->update([
                'status' => WasteBulkImport::STATUS_FAILED,
                'failure_reason' => ProcessWasteBulkImportJob::FAILURE_REASON,
                'finished_at' => now(),
            ]));
        }
    });

    pwbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_FAILED)
        ->and($import->next_row_index)->toBe(1)
        ->and($import->created_count)->toBe(1)
        ->and($import->error_count)->toBe(0)
        ->and(Waste::query()->where('organization_id', $import->acting_organization_id)->pluck('name')->all())->toBe(['Residuo 1'])
        ->and(WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->count())->toBe(1)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_CREATED')->count())->toBe(1)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_EXECUTED')->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

// ---- T014 / T015: los cambios de autorización detienen la carga (FR-009, R3) ----

/**
 * Subgestor o Gestor con relación activa que carga a nombre de un Generador.
 *
 * @return array{actor: User, acting: Organization, relationship: Model}
 */
function pwbiOnBehalf(string $as = 'subgestor'): array
{
    $generator = Fx::organization();
    $uploader = Organization::factory()->create();
    $relationship = $as === 'gestor'
        ? GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $uploader->id])
        : GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $uploader->id]);

    return ['actor' => Fx::actor(['wastes.create'], $uploader->id), 'acting' => $generator, 'relationship' => $relationship];
}

test('spec 018 FR-009 R3 T014 T015 B6 si cambia la autorización entre bloques, la carga queda FAILED, el bloque no crea nada, se conserva lo del bloque anterior y la auditoría dice qué condición falló', function (string $as, Closure $revoke, string $condition) {
    $scenario = pwbiOnBehalf($as);
    $import = pwbiImport(Fx::validRows(5), $scenario);
    pwbiRunBlock($import);
    expect(Waste::query()->where('organization_id', $scenario['acting']->id)->count())->toBe(3);

    $revoke($scenario);
    pwbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_FAILED)
        ->and($import->failure_reason)->toBe('La autorización de quien ejecutó la carga cambió')
        ->and($import->failure_reason)->toBe(ProcessWasteBulkImportJob::AUTHORIZATION_CHANGED_REASON)
        ->and($import->failed_at_row)->toBe(5)
        ->and($import->next_row_index)->toBe(3)
        ->and($import->created_count)->toBe(3)
        // T015: lo creado en el bloque 1 se conserva; el bloque 2 no crea nada.
        ->and(Waste::query()->where('organization_id', $scenario['acting']->id)->pluck('name')->sort()->values()->all())->toBe(['Residuo 1', 'Residuo 2', 'Residuo 3'])
        ->and(WasteBulkImportItem::query()->where('waste_bulk_import_id', $import->id)->count())->toBe(3);

    $log = SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_FAILED')->sole();
    expect($log->result)->toBe('FAILURE')
        ->and($log->metadata)->toMatchArray(['bulk_import_id' => $import->uuid, 'failed_at_row' => 5, 'failure_reason' => ProcessWasteBulkImportJob::AUTHORIZATION_CHANGED_REASON, 'created' => 3, 'authorization_failure' => $condition]);
    Queue::assertPushed(ProcessWasteBulkImportJob::class, 1);
})->with([
    'actor desactivado' => ['subgestor', fn (array $s) => $s['actor']->forceFill(['user_status_id' => UserStatus::query()->where('code', 'INACTIVE')->value('id')])->save(), 'actor_inactive'],
    'actor bloqueado' => ['subgestor', fn (array $s) => $s['actor']->forceFill(['locked_until' => now()->addHour()])->save(), 'actor_inactive'],
    'pierde wastes.create' => ['subgestor', fn (array $s) => RolePermission::query()
        ->whereIn('role_id', DB::table('user_roles')->where('user_id', $s['actor']->id)->pluck('role_id'))->update(['is_active' => false]), 'permission_revoked'],
    'cambia de tenant' => ['subgestor', fn (array $s) => $s['actor']->forceFill(['tenant_organization_id' => Organization::factory()->create()->id])->save(), 'tenant_changed'],
    // Aclaración 2 (decisión del usuario, 2026-11-21).
    'la organización de quien sube se inactiva' => ['subgestor', fn (array $s) => Organization::query()->whereKey($s['actor']->tenant_organization_id)->update(['is_active' => false]), 'uploader_organization_inactive'],
    'la organización destino se inactiva' => ['subgestor', fn (array $s) => $s['acting']->forceFill(['is_active' => false])->save(), 'acting_organization_inactive'],
    'se revoca la relación del Subgestor' => ['subgestor', fn (array $s) => $s['relationship']->forceFill(['is_active' => false, 'revoked_at' => now()])->save(), 'relationship_revoked'],
    'se revoca la relación del Gestor' => ['gestor', fn (array $s) => $s['relationship']->forceFill(['is_active' => false, 'revoked_at' => now()])->save(), 'relationship_revoked'],
]);

test('spec 018 aclaración 2 FR-009 una carga propia (autoservicio) se detiene si la organización de quien sube se inactiva', function () {
    $scenario = pwbiOwn();
    $import = pwbiImport(Fx::validRows(5), $scenario);
    pwbiRunBlock($import);

    $scenario['acting']->forceFill(['is_active' => false])->save();

    expect(ProcessWasteBulkImportJob::authorizationFailure($import))->toBe('uploader_organization_inactive');

    pwbiRunBlock($import);

    expect($import->fresh()->status)->toBe(WasteBulkImport::STATUS_FAILED)
        ->and($import->fresh()->failure_reason)->toBe(ProcessWasteBulkImportJob::AUTHORIZATION_CHANGED_REASON)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_BULK_IMPORT_FAILED')->sole()->metadata['authorization_failure'])->toBe('uploader_organization_inactive');
});

test('spec 018 FR-009 R3 T014 un cambio antes del primer bloque deja la carga FAILED sin crear nada, pero con los totales y los errores de parseo fijados', function () {
    $scenario = pwbiOnBehalf();
    $import = pwbiImport([['nombre' => 'Sin Cantidad', 'cantidad' => null], ...Fx::validRows(2)], $scenario);
    $scenario['relationship']->forceFill(['is_active' => false])->save();

    pwbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(WasteBulkImport::STATUS_FAILED)
        ->and($import->failure_reason)->toBe(ProcessWasteBulkImportJob::AUTHORIZATION_CHANGED_REASON)
        ->and($import->failed_at_row)->toBe(3)
        // Hallazgo de la revisión de código (2026-11-21): el usuario ve las filas.
        ->and($import->total_rows)->toBe(3)
        ->and($import->total_valid_rows)->toBe(2)
        ->and($import->error_count)->toBe(1)
        ->and($import->parse_errors)->toBe([['row' => 2, 'message' => 'Fila 2: faltan cantidad.']])
        ->and(Waste::query()->where('organization_id', $scenario['acting']->id)->exists())->toBeFalse();
});

test('spec 018 FR-009 R3 T014 el staff que carga a nombre de cualquier organización sigue autorizado entre bloques, sin relación', function () {
    $acting = Fx::organization();
    $staff = Fx::staff();
    $import = pwbiImport(Fx::validRows(5), ['actor' => $staff, 'acting' => $acting]);

    expect($import->uploader_organization_id)->toBeNull()
        ->and(ProcessWasteBulkImportJob::isStillAuthorized($import))->toBeTrue();

    pwbiRunAll($import);

    expect($import->fresh()->status)->toBe(WasteBulkImport::STATUS_COMPLETED)
        ->and(Waste::query()->where('organization_id', $acting->id)->count())->toBe(5);
});

test('spec 018 FR-009 R3 T014 el staff que deja de serlo ya no está autorizado', function () {
    $staff = Fx::staff();
    $import = pwbiImport(Fx::validRows(2), ['actor' => $staff, 'acting' => Fx::organization()]);
    $staff->forceFill(['tenant_organization_id' => Organization::factory()->create()->id])->save();

    expect(ProcessWasteBulkImportJob::isStillAuthorized($import))->toBeFalse();
});

test('spec 018 FR-009 R3 T014 una carga propia (autoservicio) no exige relación comercial', function () {
    $import = pwbiImport(Fx::validRows(5));

    expect(ProcessWasteBulkImportJob::isStillAuthorized($import))->toBeTrue();

    pwbiRunAll($import);

    expect($import->fresh()->status)->toBe(WasteBulkImport::STATUS_COMPLETED);
});

test('spec 018 FR-009 R3 T014 el staff también necesita seguir con wastes.create y activo', function () {
    $staff = Fx::staff();
    $import = pwbiImport(Fx::validRows(2), ['actor' => $staff, 'acting' => Fx::organization()]);
    RolePermission::query()->whereIn('role_id', DB::table('user_roles')->where('user_id', $staff->id)->pluck('role_id'))->update(['is_active' => false]);

    expect(ProcessWasteBulkImportJob::isStillAuthorized($import))->toBeFalse();
});

// Prueba en navegador T028 (2026-11-21): en una carga corta started_at quedaba
// después de finished_at, porque uno salía del reloj de la base y el otro del
// de PHP. Los dos salen ahora del mismo reloj.
test('spec 018 T028 started_at y finished_at salen del mismo reloj', function () {
    $this->travelTo(now()->subDays(3)->startOfMinute());
    $import = pwbiImport([]);

    pwbiRunBlock($import);
    $import->refresh();

    expect($import->started_at->equalTo(now()))->toBeTrue()
        ->and($import->started_at->lessThanOrEqualTo($import->finished_at))->toBeTrue();
});
