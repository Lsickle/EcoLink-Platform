<?php

use App\Http\Controllers\Api\Admin\MailHistoryController;
use App\Models\MailNotification;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Models\UserRole;
use App\Policies\MailHistoryPolicy;
use Illuminate\Support\Facades\RateLimiter;

// Spec 024 (T017; contracts §5; FR-012, CU-058.8, RN-NOT-166/168–170;
// research R5): CSV de lo que muestran los filtros, sin el cuerpo, auditado.

const MH24_EXPORT = '/api/admin/mail-history/export';

beforeEach(function () {
    nt23Seed();
    $this->staff = nt23Staff();
    RateLimiter::clear('mail-history-export:'.$this->staff->id);
});

/** @return list<list<string>> */
function mh24Csv(string $content): array
{
    expect(str_starts_with($content, "\xEF\xBB\xBF"))->toBeTrue();
    $lines = preg_split('/\r?\n/', rtrim(substr($content, 3)));

    return array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), $lines);
}

test('spec 024 FR-012: exporta en CSV con BOM exactamente las filas filtradas, sin el cuerpo', function () {
    $organization = Organization::factory()->create(['legal_name' => 'Acme SAS']);
    $failed = MailNotification::factory()->failed()->create(['organization_id' => $organization->id, 'text_body' => 'CUERPO SECRETO', 'html_body' => '<p>HTML SECRETO</p>']);
    MailNotification::factory()->count(2)->create();

    $response = $this->actingAs($this->staff)->get(MH24_EXPORT.'?status=FAILED')->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/csv')
        ->and($response->headers->get('Content-Disposition'))->toMatch('/^attachment; filename="historial-correos-\d{8}-\d{4}\.csv"$/');

    $content = $response->streamedContent();
    $rows = mh24Csv($content);

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toBe(['Fecha', 'Estado', 'Tipo', 'Categoría', 'Organización', 'Usuario destinatario', 'Correo destinatario', 'Asunto', 'Intentos', 'Último error', 'Reenvío de'])
        ->and($rows[1][1])->toBe('Fallido')
        ->and($rows[1][4])->toBe('Acme SAS')
        ->and($rows[1][6])->toBe($failed->recipient_email)
        ->and($rows[1][7])->toBe($failed->subject)
        ->and($content)->not->toContain('CUERPO SECRETO')
        ->and($content)->not->toContain('HTML SECRETO');
});

test('spec 024 FR-012: neutraliza fórmulas al inicio de las celdas', function (string $subject) {
    MailNotification::factory()->create(['subject' => $subject]);

    $rows = mh24Csv($this->actingAs($this->staff)->get(MH24_EXPORT)->streamedContent());

    expect($rows[1][7])->toBe("'".$subject);
})->with(['=HYPERLINK("http://x")', '+1+1', '-2', '@SUM(A1)', "\tTAB"]);

test('spec 024 FR-012: la exportación queda auditada con usuario, filtros y filas', function () {
    MailNotification::factory()->count(3)->create(['mail_type' => 'certificate.available']);
    MailNotification::factory()->create();

    $this->actingAs($this->staff)->get(MH24_EXPORT.'?mail_type=certificate.available')->assertOk()->streamedContent();

    $log = SecurityLog::query()->where('event_type', 'MAIL_HISTORY_EXPORTED')->sole();

    expect($log->user_id)->toBe($this->staff->id)
        ->and($log->metadata['rows'])->toBe(3)
        ->and($log->metadata['filters'])->toBe(['mail_type' => 'certificate.available']);
});

test('spec 024 FR-012: más de 50 000 filas se rechaza pidiendo acotar las fechas', function () {
    config(['mail_history.export_max_rows' => 2]);
    MailNotification::factory()->count(3)->create();

    $this->actingAs($this->staff)->getJson(MH24_EXPORT)->assertUnprocessable()
        ->assertJsonPath('code', 'EXPORT_TOO_LARGE')
        ->assertJsonStructure(['message', 'code', 'errors' => ['from']]);

    expect(MailHistoryController::EXPORT_MAX_ROWS)->toBe(50000);
});

test('spec 024 FR-012: filtros inválidos responden 422 al staff', function () {
    $this->actingAs($this->staff)->getJson(MH24_EXPORT.'?status=OTRO')->assertUnprocessable()->assertJsonValidationErrors(['status']);
});

test('spec 024 FR-012: limitador de 5 exportaciones por minuto, después de autorizar', function () {
    foreach (range(1, 5) as $i) {
        $this->actingAs($this->staff)->get(MH24_EXPORT)->assertOk();
    }

    $this->actingAs($this->staff)->get(MH24_EXPORT)->assertTooManyRequests();

    $client = nt23ClientAdmin();
    foreach (range(1, 7) as $i) {
        $this->actingAs($client)->get(MH24_EXPORT)->assertNotFound();
    }
});

test('spec 024 FR-013: sin el permiso de exportar, 404', function () {
    $staff = nt23Staff([]);
    $role = Role::factory()->create();
    $role->permissions()->attach(Permission::query()->where('code', MailHistoryPolicy::READ_PERMISSION)->value('id'), ['is_active' => true]);
    UserRole::query()->create(['user_id' => $staff->id, 'role_id' => $role->id, 'is_active' => true]);

    $this->actingAs($staff)->get(MH24_EXPORT)->assertNotFound();
    $this->actingAs(nt23ClientAdmin())->get(MH24_EXPORT)->assertNotFound();

    expect(SecurityLog::query()->where('event_type', 'MAIL_HISTORY_EXPORTED')->exists())->toBeFalse();
});

test('spec 024 CR3: lo que se inserta durante la exportación no duplica ni omite filas', function () {
    config(['mail_history.export_chunk' => 1]);
    $mails = collect(range(1, 4))->map(fn ($i) => MailNotification::factory()->create(['subject' => "Fila {$i}", 'created_at' => now()->subMinutes(10 - $i)]));
    $inserted = false;

    MailNotification::retrieved(function (MailNotification $mail) use (&$inserted) {
        if (! $inserted && str_starts_with($mail->subject, 'Fila')) {
            $inserted = true;
            MailNotification::factory()->create(['subject' => 'Nueva durante la exportación', 'created_at' => now()]);
        }
    });

    $rows = mh24Csv($this->actingAs($this->staff)->get(MH24_EXPORT)->streamedContent());
    $subjects = array_column(array_slice($rows, 1), 7);

    expect($subjects)->toBe(['Fila 4', 'Fila 3', 'Fila 2', 'Fila 1']);
});
