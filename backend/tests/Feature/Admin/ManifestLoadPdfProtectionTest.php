<?php

use App\Models\File;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadDelivery;
use App\Models\ManifestLoadDeliveryRecipient;
use App\Notifications\ManifestLoadIntegrityMismatch;
use App\Notifications\ManifestLoadSignedNotification;
use App\Providers\AppServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013, cuarta ronda (H1, M2, parte de B3): el PDF guardado queda
// protegido por su huella en manifest_loads, el disco de producción es S3 y
// los envíos no se borran.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->signed = $this->m->signBoth($this->m->collect($this->m->pickupA));
});

test('M2: pdf_sha256 se llena al generar el PDF y coincide con los bytes guardados', function () {
    $bytes = Storage::disk('manifests')->get($this->signed->pdfFile->storage_path);

    expect($this->signed->pdf_sha256)->toBe(hash('sha256', $bytes))
        ->and($this->signed->pdf_sha256)->toBe($this->signed->pdfFile->file_hash_sha256);
});

test('M2: el trigger protege pdf_sha256, signed_at y retention_until una vez firmado', function (string $column, string $value) {
    expect(fn () => DB::transaction(fn () => ManifestLoad::query()->whereKey($this->signed->id)->update([$column => $value])))
        ->toThrow(QueryException::class, 'RN-MAN-019');
})->with([
    ['pdf_sha256', str_repeat('0', 64)],
    ['signed_at', '2020-01-01 00:00:00+00'],
    ['retention_until', '2099-01-01'],
]);

test('M2: si se cambian los bytes y también la fila files, la descarga y el correo fallan contra pdf_sha256', function () {
    Exceptions::fake();
    $tampered = '%PDF-1.7 alterado';
    Storage::disk('manifests')->put($this->signed->pdfFile->storage_path, $tampered);
    File::query()->whereKey($this->signed->pdf_file_id)->update(['file_hash_sha256' => hash('sha256', $tampered)]);

    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$this->signed->id}/pdf")->assertStatus(409);

    $recipient = ManifestLoadDeliveryRecipient::query()->whereNotNull('email')->firstOrFail();
    expect(fn () => (new ManifestLoadSignedNotification($recipient))->toMail(new AnonymousNotifiable))->toThrow(ManifestLoadIntegrityMismatch::class);
    expect($recipient->fresh()->error)->toBe('INTEGRITY_MISMATCH');
});

test('B3: los envíos y sus destinatarios no se pueden borrar', function () {
    $delivery = ManifestLoadDelivery::query()->firstOrFail();

    expect(fn () => DB::transaction(fn () => ManifestLoadDeliveryRecipient::query()->where('delivery_id', $delivery->id)->delete()))->toThrow(QueryException::class, 'RN-180');
    expect(fn () => DB::transaction(fn () => $delivery->delete()))->toThrow(QueryException::class);
    expect($delivery->recipients()->count())->toBeGreaterThan(0);
});

test('H1: en producción la app no arranca si el disco de manifiestos no es S3', function () {
    config(['filesystems.disks.manifests.driver' => 'local']);

    expect(fn () => AppServiceProvider::assertManifestDiskIsSafe(true))->toThrow(RuntimeException::class, 'MANIFEST_DISK');

    AppServiceProvider::assertManifestDiskIsSafe(false);
    config(['filesystems.disks.manifests.driver' => 's3']);
    AppServiceProvider::assertManifestDiskIsSafe(true);

    expect(true)->toBeTrue();
});
