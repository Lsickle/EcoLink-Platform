<?php

use App\Jobs\ProcessGeneratorBulkImportJob;
use App\Models\GeneratorBulkImport;
use App\Models\GeneratorBulkImportItem;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserStatus;
use App\Notifications\UserInvitationNotification;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GeneratorBulkImportFixtures as Fx;

// Spec 001 (T026, FR-003, FR-004, FR-005, FR-007, FR-027, aclaración 1,
// research R1, R6, R10.6–R10.9): el job procesa la carga por bloques
// reanudables. Bloques chicos (3 grupos) para no crear cientos de Generadores
// por test. Prefijo `pgbi`.

beforeEach(function () {
    // La copia temporal (R10.8) va bajo storage_path(); en los tests, a un
    // directorio propio para no crear `tmp-bulk/` en el storage real (la
    // suite corre como root y el worker como sail).
    $this->app->useStoragePath(sys_get_temp_dir().'/pgbi-storage-'.getmypid());
    Fx::seedCatalogs($this);
    Storage::fake(config('filesystems.bulk_imports_disk'));
    Notification::fake();
    Queue::fake();
    ProcessGeneratorBulkImportJob::$blockSize = 3;
});

afterEach(function () {
    ProcessGeneratorBulkImportJob::$blockSize = ProcessGeneratorBulkImportJob::BLOCK_SIZE;
});

/**
 * @return array{actor: User, acting: Organization}
 */
function pgbiSubgestor(): array
{
    $acting = Fx::organizationWithCapability('can_transport_waste');

    return ['actor' => Fx::actor(['generator_subgestor_relationships.create'], $acting->id), 'acting' => $acting];
}

/**
 * @param  list<string>  $rows
 */
function pgbiImport(array $rows, ?array $subgestor = null): GeneratorBulkImport
{
    $subgestor ??= pgbiSubgestor();

    return Fx::storedImport($subgestor['actor'], $subgestor['acting'], Fx::xlsx($rows));
}

/** @return list<string> */
function pgbiNewRows(int $count): array
{
    return array_map(fn (int $n) => Fx::newGeneratorRow($n), range(1, $count));
}

function pgbiRunBlock(GeneratorBulkImport $import): void
{
    app()->call([new ProcessGeneratorBulkImportJob($import->uuid), 'handle']);
}

/** Ejecuta bloques hasta que la carga quede en un estado final. */
function pgbiRunAll(GeneratorBulkImport $import, int $maxBlocks = 20): int
{
    $blocks = 0;
    do {
        pgbiRunBlock($import);
        $blocks++;
        $import->refresh();
    } while (! $import->isFinal() && $blocks < $maxBlocks);

    return $blocks;
}

function pgbiLostConnection(): QueryException
{
    return new QueryException('pgsql', 'insert into security_logs', [], new PDOException('SSL connection has been closed unexpectedly'));
}

/**
 * Error de base con su SQLSTATE (deadlock, serialización, lock timeout).
 */
function pgbiDatabaseError(string $sqlState, string $message): QueryException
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

    return new QueryException('pgsql', 'insert into organizations', [], $previous);
}

test('spec 001 R1 el job va en la cola bulk-import con timeout 75, sin tope de intentos, 3 excepciones, 6 horas de ventana, backoff 10/30 y sin solaparse por carga', function () {
    $this->freezeTime();
    $job = new ProcessGeneratorBulkImportJob('0b9a6f2e-6d1c-4c55-8f5e-0c3c7c2d6a11');
    $middleware = $job->middleware();

    expect($job->queue)->toBe('bulk-import')
        ->and(ProcessGeneratorBulkImportJob::QUEUE)->toBe('bulk-import')
        ->and(ProcessGeneratorBulkImportJob::BLOCK_SIZE)->toBe(100)
        ->and($job->timeout)->toBe(75)
        // Los `release` de WithoutOverlapping no gastan intentos: el tope es
        // de excepciones y de tiempo (prevalece sobre el --tries=3 del worker).
        ->and($job->tries)->toBe(0)
        ->and($job->maxExceptions)->toBe(3)
        ->and($job->retryUntil()->equalTo(now()->addMinutes(ProcessGeneratorBulkImportJob::RETRY_WINDOW_MINUTES)))->toBeTrue()
        ->and(ProcessGeneratorBulkImportJob::RETRY_WINDOW_MINUTES)->toBe(360)
        ->and($job->backoff)->toBe([10, 30])
        ->and($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe('bulk-import:0b9a6f2e-6d1c-4c55-8f5e-0c3c7c2d6a11')
        ->and($middleware[0]->expiresAfter)->toBe(120);
});

test('spec 001 FR-004 R1 procesa por bloques: el primero fija los totales, cada bloque despacha el siguiente y el último cierra en COMPLETED', function () {
    $rows = [...pgbiNewRows(7), Fx::row(['tipo_identificacion' => 'NIT', 'razon_social' => 'Sin NIT', 'nombre_sede' => 'Sede'])];
    $import = pgbiImport($rows);

    pgbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_PROCESSING)
        ->and($import->started_at)->not->toBeNull()
        ->and($import->total_rows)->toBe(8)
        ->and($import->total_groups)->toBe(7)
        ->and($import->parse_errors)->toBe([['row' => 9, 'message' => 'Las columnas identificacion, tipo_identificacion, razon_social, nombre_sede son requeridas.']])
        ->and($import->next_group_index)->toBe(3)
        ->and($import->processed_rows)->toBe(4)
        ->and($import->created_count)->toBe(3)
        ->and($import->error_count)->toBe(1);
    Queue::assertPushedOn('bulk-import', ProcessGeneratorBulkImportJob::class, fn (ProcessGeneratorBulkImportJob $job) => $job->bulkImportUuid === $import->uuid);

    $startedAt = $import->started_at;
    pgbiRunBlock($import);
    pgbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_COMPLETED)
        ->and($import->finished_at)->not->toBeNull()
        ->and($import->started_at->equalTo($startedAt))->toBeTrue()
        ->and($import->next_group_index)->toBe(7)
        ->and($import->processed_rows)->toBe(8)
        ->and($import->created_count)->toBe(7)
        ->and(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->count())->toBe(7);
    // Dos bloques despacharon el siguiente; el último no.
    Queue::assertPushed(ProcessGeneratorBulkImportJob::class, 2);
});

test('spec 001 FR-003 equivalencia: totales, errores e ítems coinciden con la carga síncrona para el mismo archivo', function () {
    $subgestor = pgbiSubgestor();
    Fx::generatorOrganization('900200001');
    Organization::factory()->create(['tax_id' => '900200002', 'tax_id_type' => 'NIT']);
    User::factory()->create(['email' => 'usado@generador.example.com']);

    $rows = [
        Fx::newGeneratorRow(1),
        Fx::newGeneratorRow(1, ['nombre_sede' => 'Sede Norte']),
        Fx::newGeneratorRow(2, ['identificacion' => '900200001']),
        Fx::newGeneratorRow(3, ['identificacion' => '900200002']),
        Fx::row(['tipo_identificacion' => 'NIT', 'razon_social' => 'Sin NIT', 'nombre_sede' => 'Sede']),
        Fx::newGeneratorRow(4, ['tipo_identificacion' => 'Pasaporte']),
        Fx::newGeneratorRow(5, ['municipio' => 'GOTHAM']),
        Fx::newGeneratorRow(6, ['correo_organizacion' => 'USADO@generador.example.com']),
        Fx::newGeneratorRow(7),
        Fx::newGeneratorRow(8, ['correo_organizacion' => 'contacto7@generador.example.com']),
        Fx::newGeneratorRow(9, ['identificacion' => '900555666-2']),
        Fx::newGeneratorRow(10, ['nombre_usuario' => 'generador.diez']),
    ];
    $import = Fx::storedImport($subgestor['actor'], $subgestor['acting'], Fx::xlsx($rows));
    pgbiRunAll($import);
    $import->refresh();

    $jobErrors = collect($import->parse_errors)
        ->concat(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->where('outcome', 'ERROR')->get()
            ->map(fn (GeneratorBulkImportItem $item) => ['row' => $item->first_row, 'message' => $item->error_message]))
        ->sortBy('row')->values()->all();
    $jobItems = GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->where('outcome', '!=', 'ERROR')->orderBy('group_index')->get()
        ->map(fn (GeneratorBulkImportItem $item) => $item->only(['tax_id', 'legal_name', 'outcome', 'branches_created', 'invited_username', 'invited_email']))
        ->all();

    // Resultado de la carga síncrona de la Phase 4 para este mismo archivo,
    // capturado el 2026-11-21 (antes de retirar `import()`) comparándolo en
    // vivo contra el job; los errores, ordenados por fila.
    expect($import->status)->toBe(GeneratorBulkImport::STATUS_COMPLETED)
        ->and($import->created_count)->toBe(3)
        ->and($import->linked_existing_count)->toBe(1)
        ->and($import->error_count)->toBe(7)
        ->and($jobErrors)->toBe([
            ['row' => 5, 'message' => 'No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.'],
            ['row' => 6, 'message' => 'Las columnas identificacion, tipo_identificacion, razon_social, nombre_sede son requeridas.'],
            ['row' => 7, 'message' => 'tipo_identificacion debe ser uno de: NIT, CC, CE.'],
            ['row' => 8, 'message' => "Fila 8: el municipio 'GOTHAM' no existe en ANTIOQUIA."],
            ['row' => 9, 'message' => 'No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.'],
            ['row' => 11, 'message' => 'No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.'],
            ['row' => 12, 'message' => 'El dígito de verificación no corresponde a este NIT.'],
        ])
        ->and($jobItems)->toBe([
            ['tax_id' => '900100001', 'legal_name' => 'Generador 1 S.A.S.', 'outcome' => 'CREATED', 'branches_created' => 2, 'invited_username' => 'generador.1.s.a.s', 'invited_email' => 'contacto1@generador.example.com'],
            ['tax_id' => '900200001', 'legal_name' => 'Generador 2 S.A.S.', 'outcome' => 'LINKED_EXISTING', 'branches_created' => 0, 'invited_username' => null, 'invited_email' => null],
            ['tax_id' => '900100007', 'legal_name' => 'Generador 7 S.A.S.', 'outcome' => 'CREATED', 'branches_created' => 1, 'invited_username' => 'generador.7.s.a.s', 'invited_email' => 'contacto7@generador.example.com'],
            ['tax_id' => '900100010', 'legal_name' => 'Generador 10 S.A.S.', 'outcome' => 'CREATED', 'branches_created' => 1, 'invited_username' => 'generador.diez', 'invited_email' => 'contacto10@generador.example.com'],
        ]);
});

test('spec 001 aclaración 1 FR-005 con una falla a mitad, el reintento sigue desde el grupo sin confirmar y no duplica nada', function () {
    $import = pgbiImport(pgbiNewRows(7));

    // Se cae la conexión al auditar el Generador 5 (índice 4), una sola vez.
    $failures = 0;
    SecurityLog::creating(function (SecurityLog $log) use (&$failures) {
        if ($log->event_type === 'ORGANIZATION_CREATED' && str_contains($log->description, 'Generador 5 ') && $failures++ === 0) {
            throw pgbiLostConnection();
        }
    });

    pgbiRunBlock($import);
    expect(fn () => pgbiRunBlock($import))->toThrow(QueryException::class);

    $import->refresh();
    expect($import->status)->toBe(GeneratorBulkImport::STATUS_PROCESSING)
        ->and($import->next_group_index)->toBe(4)
        ->and(Organization::query()->where('tax_id', '900100005')->exists())->toBeFalse();

    pgbiRunAll($import);
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_COMPLETED)
        ->and($import->created_count)->toBe(7)
        ->and($import->error_count)->toBe(0)
        ->and(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->count())->toBe(7)
        ->and(Organization::query()->where('tax_id', 'like', '9001000%')->count())->toBe(7)
        ->and(DB::table('user_invitations')->count())->toBe(7);

    foreach (range(1, 7) as $n) {
        $admin = Organization::query()->where('tax_id', (string) (900100000 + $n))->firstOrFail()->users()->firstOrFail();
        Notification::assertSentToTimes($admin, UserInvitationNotification::class, 1);
    }
});

test('spec 001 R10.6 si el ítem del grupo ya existe con el cursor desfasado, el grupo se salta sin error', function () {
    $import = pgbiImport(pgbiNewRows(2));
    GeneratorBulkImportItem::factory()->linkedExisting()->create([
        'generator_bulk_import_id' => $import->id, 'group_index' => 0, 'first_row' => 2, 'tax_id' => '900100001', 'legal_name' => 'Generador 1 S.A.S.',
    ]);

    pgbiRunAll($import);
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_COMPLETED)
        ->and($import->next_group_index)->toBe(2)
        ->and($import->created_count)->toBe(1)
        ->and($import->error_count)->toBe(0)
        ->and(Organization::query()->where('tax_id', '900100001')->exists())->toBeFalse()
        ->and(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->count())->toBe(2);
});

test('spec 001 R10.6 FR-007 dos ejecuciones del último bloque emiten un solo GENERATOR_BULK_IMPORT_EXECUTED con la carga, la huella y los totales', function () {
    $import = pgbiImport([...pgbiNewRows(2), Fx::row(['tipo_identificacion' => 'NIT', 'razon_social' => 'Sin NIT', 'nombre_sede' => 'Sede'])]);

    pgbiRunBlock($import);
    pgbiRunBlock($import);

    $logs = SecurityLog::query()->where('event_type', 'GENERATOR_BULK_IMPORT_EXECUTED')->get();
    expect($logs)->toHaveCount(1)
        ->and($logs[0]->user_id)->toBe($import->created_by)
        ->and($logs[0]->ip_address)->toBe('203.0.113.7')
        ->and($logs[0]->metadata)->toMatchArray([
            'bulk_import_id' => $import->uuid,
            'origin' => 'QUEUE',
            'on_behalf_of_organization_id' => $import->acting_organization_id,
            'created' => 2,
            'linked_existing' => 0,
            'errors_count' => 1,
            'file_sha256' => $import->file_sha256,
            'file_name' => 'generadores.xlsx',
        ]);
});

test('spec 001 data-model una carga en estado final no se toca', function (string $state) {
    $subgestor = pgbiSubgestor();
    $import = Fx::storedImport($subgestor['actor'], $subgestor['acting'], Fx::xlsx(pgbiNewRows(2)));
    $import->forceFill(['status' => $state, 'started_at' => now()->subMinute(), 'finished_at' => now(), 'total_rows' => 2, 'total_groups' => 2])->save();
    $before = $import->fresh()->toArray();

    pgbiRunBlock($import);

    expect($import->fresh()->toArray())->toBe($before)
        ->and(Organization::query()->where('tax_id', '900100001')->exists())->toBeFalse()
        ->and(GeneratorBulkImportItem::query()->count())->toBe(0)
        ->and(SecurityLog::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([GeneratorBulkImport::STATUS_COMPLETED, GeneratorBulkImport::STATUS_FAILED]);

test('spec 001 FR-005 failed() deja la carga FAILED con un motivo genérico y la fila alcanzada, conserva los ítems y emite GENERATOR_BULK_IMPORT_FAILED', function () {
    $import = pgbiImport(pgbiNewRows(5));
    pgbiRunBlock($import);

    (new ProcessGeneratorBulkImportJob($import->uuid))->failed(new RuntimeException('detalle interno que no se muestra'));
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_FAILED)
        ->and($import->failure_reason)->toBe(ProcessGeneratorBulkImportJob::FAILURE_REASON)
        ->and($import->failure_reason)->not->toContain('detalle interno')
        ->and($import->failed_at_row)->toBe(5)
        ->and($import->finished_at)->not->toBeNull()
        ->and(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->count())->toBe(3);

    $log = SecurityLog::query()->where('event_type', 'GENERATOR_BULK_IMPORT_FAILED')->sole();
    expect($log->result)->toBe('FAILURE')
        ->and($log->metadata)->toMatchArray(['bulk_import_id' => $import->uuid, 'origin' => 'QUEUE', 'failed_at_row' => 5, 'created' => 3, 'file_sha256' => $import->file_sha256])
        ->and(json_encode($log->metadata).$log->description)->not->toContain('detalle interno');

    // Un failed() repetido no emite otro evento.
    (new ProcessGeneratorBulkImportJob($import->uuid))->failed(new RuntimeException('otra vez'));
    expect(SecurityLog::query()->where('event_type', 'GENERATOR_BULK_IMPORT_FAILED')->count())->toBe(1);
});

test('spec 001 FR-027 R10.7 B6 si cambia la autorización entre bloques, la carga queda FAILED, el bloque no crea nada y la auditoría dice qué condición falló', function (Closure $revoke, string $condition) {
    $subgestor = pgbiSubgestor();
    $import = pgbiImport(pgbiNewRows(5), $subgestor);
    pgbiRunBlock($import);

    $revoke($subgestor['actor'], $subgestor['acting']);
    pgbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_FAILED)
        ->and($import->failure_reason)->toBe('La autorización de quien ejecutó la carga cambió')
        ->and($import->failed_at_row)->toBe(5)
        ->and($import->next_group_index)->toBe(3)
        ->and(Organization::query()->where('tax_id', '900100004')->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'GENERATOR_BULK_IMPORT_FAILED')->sole()->metadata)->toMatchArray([
            'failure_reason' => ProcessGeneratorBulkImportJob::AUTHORIZATION_CHANGED_REASON,
            'authorization_failure' => $condition,
        ]);
    Queue::assertPushed(ProcessGeneratorBulkImportJob::class, 1);
})->with([
    'actor desactivado' => [fn (User $actor) => $actor->forceFill(['user_status_id' => UserStatus::query()->where('code', 'INACTIVE')->value('id')])->save(), 'actor_inactive'],
    'actor bloqueado' => [fn (User $actor) => $actor->forceFill(['locked_until' => now()->addHour()])->save(), 'actor_inactive'],
    'sin el permiso del vínculo' => [fn (User $actor) => RolePermission::query()
        ->whereIn('role_id', DB::table('user_roles')->where('user_id', $actor->id)->pluck('role_id'))->update(['is_active' => false]), 'permission_revoked'],
    'la organización pierde la capacidad' => [fn (User $actor, Organization $acting) => OrganizationBusinessRole::query()
        ->where('organization_id', $acting->id)->update(['is_active' => false]), 'permission_revoked'],
    // Aclaración 9 (decisión del usuario, 2026-11-21): para el actor no staff
    // la organización actora es la suya.
    'la organización de quien sube se desactiva' => [fn (User $actor, Organization $acting) => $acting->forceFill(['is_active' => false])->save(), 'uploader_organization_inactive'],
    // Revisión de seguridad H5: conserva rol y permisos, pero ya no es de la
    // organización actora (ni staff de EcoLink).
    'el actor cambia de tenant' => [fn (User $actor) => $actor->forceFill([
        'tenant_organization_id' => Organization::factory()->create()->id,
    ])->save(), 'tenant_changed'],
]);

test('spec 001 FR-027 B6 si el staff carga en nombre de una organización que se desactiva, la auditoría dice acting_organization_inactive', function () {
    $acting = Fx::organizationWithCapability('can_transport_waste');
    $staff = Fx::actor(['generator_subgestor_relationships.create'], Fx::platformOrganization()->id);
    $import = pgbiImport(pgbiNewRows(5), ['actor' => $staff, 'acting' => $acting]);
    pgbiRunBlock($import);

    $acting->forceFill(['is_active' => false])->save();
    pgbiRunBlock($import);

    expect($import->fresh()->status)->toBe(GeneratorBulkImport::STATUS_FAILED)
        ->and(SecurityLog::query()->where('event_type', 'GENERATOR_BULK_IMPORT_FAILED')->sole()->metadata['authorization_failure'])->toBe('acting_organization_inactive');
});

test('spec 001 FR-027 un cambio antes del primer bloque deja la carga FAILED sin crear nada, pero con los totales fijados', function () {
    $subgestor = pgbiSubgestor();
    $import = pgbiImport(pgbiNewRows(2), $subgestor);
    $subgestor['actor']->forceFill(['locked_until' => now()->addHour()])->save();

    pgbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_FAILED)
        ->and($import->failure_reason)->toBe(ProcessGeneratorBulkImportJob::AUTHORIZATION_CHANGED_REASON)
        ->and($import->failed_at_row)->toBe(2)
        // Hallazgo de la revisión de código (2026-11-21): el usuario ve las filas.
        ->and($import->total_rows)->toBe(2)
        ->and($import->total_groups)->toBe(2)
        ->and($import->parse_errors)->toBe([])
        ->and(Organization::query()->where('tax_id', 'like', '9001000%')->exists())->toBeFalse();
});

/*
 * Hallazgo de la revisión de código (2026-11-21): un deadlock, un fallo de
 * serialización o un lock timeout no son errores del grupo: se relanzan para
 * que el job reintente, igual que la conexión perdida.
 */
test('spec 001 aclaración 1 FR-005 un error de concurrencia de la base no queda como ERROR del grupo: se relanza y el reintento lo crea', function (string $sqlState, string $message) {
    $import = pgbiImport(pgbiNewRows(4));

    // Se lanza antes de insertar el Generador 2 (índice 1), una sola vez.
    $failures = 0;
    Organization::creating(function (Organization $organization) use (&$failures, $sqlState, $message) {
        if ($organization->legal_name === 'Generador 2 S.A.S.' && $failures++ === 0) {
            throw pgbiDatabaseError($sqlState, $message);
        }
    });

    expect(fn () => pgbiRunBlock($import))->toThrow(PDOException::class);

    $import->refresh();
    expect($import->status)->toBe(GeneratorBulkImport::STATUS_PROCESSING)
        ->and($import->next_group_index)->toBe(1)
        ->and($import->error_count)->toBe(0)
        ->and(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->where('outcome', 'ERROR')->exists())->toBeFalse();

    pgbiRunAll($import);
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_COMPLETED)
        ->and($import->created_count)->toBe(4)
        ->and($import->error_count)->toBe(0)
        ->and(Organization::query()->where('tax_id', 'like', '9001000%')->count())->toBe(4);
})->with([
    'deadlock (40P01)' => ['40P01', 'SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected'],
    'serialización (40001)' => ['40001', 'SQLSTATE[40001]: Serialization failure: 7 ERROR:  could not serialize access due to concurrent update'],
    'lock timeout (55P03)' => ['55P03', 'SQLSTATE[55P03]: Lock not available: 7 ERROR:  canceling statement due to lock timeout'],
]);

/*
 * B1 (revisión de seguridad, 2026-11-21): un bloque que se solapa con el
 * cierre de la carga no sigue escribiendo después de FAILED.
 */
test('spec 001 B1 si la carga pasa a FAILED a mitad del bloque, el bloque se corta sin crear más Generadores ni marcar error', function () {
    $import = pgbiImport(pgbiNewRows(3));

    Organization::created(function (Organization $organization) use ($import) {
        if ($organization->legal_name === 'Generador 1 S.A.S.') {
            DB::afterCommit(fn () => GeneratorBulkImport::query()->whereKey($import->id)->update([
                'status' => GeneratorBulkImport::STATUS_FAILED,
                'failure_reason' => ProcessGeneratorBulkImportJob::FAILURE_REASON,
                'finished_at' => now(),
            ]));
        }
    });

    pgbiRunBlock($import);
    $import->refresh();

    expect($import->status)->toBe(GeneratorBulkImport::STATUS_FAILED)
        ->and($import->next_group_index)->toBe(1)
        ->and($import->created_count)->toBe(1)
        ->and($import->error_count)->toBe(0)
        ->and(Organization::query()->where('tax_id', 'like', '9001000%')->pluck('tax_id')->all())->toBe(['900100001'])
        ->and(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->count())->toBe(1)
        ->and(DB::table('user_invitations')->count())->toBe(1)
        ->and(SecurityLog::query()->where('event_type', 'GENERATOR_BULK_IMPORT_EXECUTED')->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

/*
 * Hallazgo de la revisión de código (2026-11-21): `retryUntil()` se fija al
 * despachar; la ventana cubre ahora una cola cargada (6 horas).
 */
test('spec 001 R1 un bloque despachado hace 2 horas (cola cargada) todavía no venció y se procesa', function () {
    $import = pgbiImport(pgbiNewRows(2));
    app()->forgetInstance('queue');
    app()->forgetInstance('queue.worker');
    Queue::clearResolvedInstance('queue');
    app('queue')->connection('database')->pushOn(ProcessGeneratorBulkImportJob::QUEUE, new ProcessGeneratorBulkImportJob($import->uuid));

    $this->travel(2)->hours();
    app('queue.worker')->runNextJob('database', ProcessGeneratorBulkImportJob::QUEUE, new WorkerOptions(maxTries: 3, sleep: 0));

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($import->fresh()->status)->toBe(GeneratorBulkImport::STATUS_COMPLETED)
        ->and($import->fresh()->created_count)->toBe(2);
});

test('spec 001 R6 R10.9 los eventos por grupo llevan la carga, origin QUEUE, requested_at y la IP y el user agent guardados', function () {
    $import = pgbiImport(pgbiNewRows(1));

    pgbiRunBlock($import);

    $generator = Organization::query()->where('tax_id', '900100001')->firstOrFail();
    $events = SecurityLog::query()->whereIn('event_type', ['ORGANIZATION_CREATED', 'BRANCH_CREATED', 'USER_CREATED_BY_ADMIN', 'GENERATOR_SUBGESTOR_RELATIONSHIP_CREATED'])->get();

    expect($events->pluck('event_type')->sort()->values()->all())->toBe(['BRANCH_CREATED', 'GENERATOR_SUBGESTOR_RELATIONSHIP_CREATED', 'ORGANIZATION_CREATED', 'USER_CREATED_BY_ADMIN']);
    foreach ($events as $event) {
        expect($event->user_id)->toBe($import->created_by)
            ->and($event->ip_address)->toBe('203.0.113.7')
            ->and($event->user_agent)->toBe('Navegador de prueba/1.0')
            ->and($event->metadata)->toMatchArray([
                'bulk_import_id' => $import->uuid,
                'origin' => 'QUEUE',
                'requested_at' => $import->created_at->toIso8601String(),
                'source' => 'BULK_IMPORT',
            ]);
    }
    expect(SecurityLog::query()->where('event_type', 'ORGANIZATION_CREATED')->sole()->metadata['organization_id'])->toBe($generator->id)
        ->and(GeneratorSubgestorRelationship::query()->where('generator_organization_id', $generator->id)->exists())->toBeTrue();
});

test('spec 001 R10.8 tras cada bloque no queda la copia temporal, tampoco si el bloque falla', function () {
    $import = pgbiImport(pgbiNewRows(4));
    $temporary = storage_path("app/private/tmp-bulk/{$import->uuid}.xlsx");

    pgbiRunBlock($import);
    expect(file_exists($temporary))->toBeFalse();

    SecurityLog::creating(fn () => throw pgbiLostConnection());
    expect(fn () => pgbiRunBlock($import))->toThrow(QueryException::class)
        ->and(file_exists($temporary))->toBeFalse();
});

test('spec 001 FR-027 H5 el staff de EcoLink que carga en nombre de otra organización sigue autorizado entre bloques', function () {
    $acting = Fx::organizationWithCapability('can_transport_waste');
    $staff = Fx::actor(['generator_subgestor_relationships.create'], Fx::platformOrganization()->id);
    $import = pgbiImport(pgbiNewRows(5), ['actor' => $staff, 'acting' => $acting]);

    expect(ProcessGeneratorBulkImportJob::isStillAuthorized($import))->toBeTrue();

    pgbiRunAll($import);

    expect($import->fresh()->status)->toBe(GeneratorBulkImport::STATUS_COMPLETED);
});

test('spec 001 revisión de seguridad H6 sin link_as el servicio lanza LogicException y no infiere el vínculo por capacidad', function () {
    $subgestor = pgbiSubgestor();
    $import = pgbiImport(pgbiNewRows(2), $subgestor);
    $import->forceFill(['link_as' => null])->save();

    $service = app(App\Services\GeneratorBulkImportService::class);
    $parsed = ProcessGeneratorBulkImportJob::withLocalCopy($import, $service->parse(...));
    $service->initialize($import, $parsed);

    expect(fn () => $service->processRange($import, $parsed['groups'], 3, ProcessGeneratorBulkImportJob::auditContext($import)))
        ->toThrow(LogicException::class);

    expect(GeneratorSubgestorRelationship::query()->count())->toBe(0)
        ->and(GeneratorBulkImportItem::query()->where('generator_bulk_import_id', $import->id)->count())->toBe(0);
});

/*
 * Hallazgo del /code-review de la spec 001 (2026-11-21): con `$tries = 3`,
 * cada `release` de `WithoutOverlapping` gastaba un intento. Aquí corre el
 * worker real sobre la cola `database` con el candado de la carga tomado
 * por otro bloque: los releases no la hacen fallar, y al vencer la ventana
 * (`RETRY_WINDOW_MINUTES`) el job falla y `failed()` deja la carga FAILED.
 */
test('spec 001 R1 R10.6 los releases por candado no agotan los intentos y al vencer la ventana failed() cierra la carga', function () {
    $import = pgbiImport(pgbiNewRows(2));
    config(['queue.connections.database.retry_after' => 90]);
    // Sin el `Queue::fake()` del beforeEach: el push va a la tabla `jobs`.
    app()->forgetInstance('queue');
    app()->forgetInstance('queue.worker');
    Queue::clearResolvedInstance('queue');
    app('queue')->connection('database')->pushOn(ProcessGeneratorBulkImportJob::QUEUE, new ProcessGeneratorBulkImportJob($import->uuid));

    $lockKey = (new WithoutOverlapping("bulk-import:{$import->uuid}"))->getLockKey(new ProcessGeneratorBulkImportJob($import->uuid));
    $worker = app('queue.worker');
    $options = new WorkerOptions(maxTries: 3, sleep: 0);

    foreach (range(1, 5) as $attempt) {
        Cache::lock($lockKey, 0)->forceRelease();
        expect(Cache::lock($lockKey, 0)->get())->toBeTrue(); // otro bloque lo tiene
        $worker->runNextJob('database', ProcessGeneratorBulkImportJob::QUEUE, $options);
        $this->travel(61)->seconds();
    }

    expect(DB::table('jobs')->count())->toBe(1)
        ->and((int) DB::table('jobs')->value('attempts'))->toBe(5)
        ->and($import->fresh()->status)->toBe(GeneratorBulkImport::STATUS_QUEUED);

    // Vencida la ventana desde el despacho, el siguiente intento
    // falla y `failed()` cierra la carga.
    $this->travel(ProcessGeneratorBulkImportJob::RETRY_WINDOW_MINUTES)->minutes();
    $worker->runNextJob('database', ProcessGeneratorBulkImportJob::QUEUE, $options);

    // (La fila de `failed_jobs` la escribe `queue:work`, no `runNextJob()`.)
    expect(DB::table('jobs')->count())->toBe(0)
        ->and($import->fresh()->status)->toBe(GeneratorBulkImport::STATUS_FAILED)
        ->and($import->fresh()->failure_reason)->toBe(ProcessGeneratorBulkImportJob::FAILURE_REASON);
});

// Prueba en navegador T028 de la spec 018: started_at y finished_at salen del
// mismo reloj (antes uno del de la base y otro del de PHP).
test('spec 001 started_at y finished_at salen del mismo reloj', function () {
    $this->travelTo(now()->subDays(3)->startOfMinute());
    $import = pgbiImport(pgbiNewRows(1));

    pgbiRunAll($import);
    $import->refresh();

    expect($import->started_at->equalTo(now()))->toBeTrue()
        ->and($import->started_at->lessThanOrEqualTo($import->finished_at))->toBeTrue();
});
