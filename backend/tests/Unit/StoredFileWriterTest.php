<?php

use App\Models\File;
use App\Models\Organization;
use App\Models\User;
use App\Services\StoredFileWriter;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Spec 019 (research R7, T006): guardado del binario extraído de
// `FileController::store()`, para que lo reusen las evidencias de la
// conciliación: nombre en el servidor, disco por defecto, storage_provider,
// hash y metadatos. Sin chequeo de hash duplicado (los documentos no son únicos).

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    $this->uploader = User::factory()->create();
    $this->tenant = Organization::factory()->create();
});

function c19Png(string $name = 'evidencia.png'): UploadedFile
{
    return UploadedFile::fake()->image($name, 10, 10);
}

test('spec 019 R7: guarda con nombre del servidor, en el disco por defecto, con hash y metadatos', function () {
    $upload = c19Png('Báscula planta.png');
    $hash = hash_file('sha256', $upload->getRealPath());

    $file = StoredFileWriter::store($upload, 'CONCILIATION_PROPOSAL', 42, 'CONCILIATION_EVIDENCE', $this->tenant->id, $this->uploader, 'Ticket de báscula');
    $disk = config('filesystems.default');

    expect($file->exists)->toBeTrue()
        ->and($file->stored_filename)->toMatch('/^[0-9a-f-]{36}\.png$/')
        ->and($file->storage_path)->toBe("files/conciliation_proposal/42/CONCILIATION_EVIDENCE/{$file->stored_filename}")
        ->and($file->storage_provider)->toBe($disk)
        ->and($file->file_hash_sha256)->toBe($hash)
        ->and($file->original_filename)->toBe('Báscula planta.png')
        ->and($file->file_extension)->toBe('png')
        ->and($file->mime_type)->toBe('image/png')
        ->and($file->file_size_bytes)->toBe($upload->getSize())
        ->and($file->tenant_organization_id)->toBe($this->tenant->id)
        ->and($file->entity_type)->toBe('CONCILIATION_PROPOSAL')
        ->and($file->entity_id)->toBe(42)
        ->and($file->file_category)->toBe('CONCILIATION_EVIDENCE')
        ->and($file->description)->toBe('Ticket de báscula')
        ->and($file->uploaded_by_user_id)->toBe($this->uploader->id)
        ->and($file->uploaded_at)->not->toBeNull()
        ->and($file->visibility_level)->toBe('INTERNAL')
        ->and($file->is_active)->toBeTrue();

    Storage::disk($disk)->assertExists($file->storage_path);
});

test('spec 019 R7: la extensión sale del tipo real del contenido, no del nombre del cliente', function () {
    // UploadedFile real (no el fake, que reporta el mime según el nombre): fileinfo detecta PNG.
    $png = c19Png();
    $disguised = new UploadedFile($png->getRealPath(), 'evidencia.exe', null, null, true);

    $file = StoredFileWriter::store($disguised, 'CONCILIATION_PROPOSAL', 1, 'CONCILIATION_EVIDENCE', null, $this->uploader);

    expect($file->file_extension)->toBe('png')
        ->and($file->stored_filename)->toEndWith('.png')
        ->and($file->original_filename)->toBe('evidencia.exe');
});

test('spec 019 R7: no rechaza un archivo repetido (sin chequeo de hash duplicado)', function () {
    $upload = c19Png();

    $first = StoredFileWriter::store($upload, 'CONCILIATION_PROPOSAL', 1, 'CONCILIATION_EVIDENCE', null, $this->uploader);
    $second = StoredFileWriter::store($upload, 'CONCILIATION_PROPOSAL', 2, 'CONCILIATION_EVIDENCE', null, $this->uploader);

    expect($second->file_hash_sha256)->toBe($first->file_hash_sha256)
        ->and($second->stored_filename)->not->toBe($first->stored_filename);
});

test('spec 019 R7: admite un disco explícito', function () {
    Storage::fake('manifests');

    $file = StoredFileWriter::store(c19Png(), 'CONCILIATION_PROPOSAL', 1, 'CONCILIATION_EVIDENCE', null, $this->uploader, disk: 'manifests');

    expect($file->storage_provider)->toBe('manifests');
    Storage::disk('manifests')->assertExists($file->storage_path);
});

test('spec 019 R7: si la fila no se puede crear, borra el binario del disco', function () {
    $disk = config('filesystems.default');

    expect(fn () => DB::transaction(fn () => StoredFileWriter::store(c19Png(), str_repeat('X', 101), 1, 'CONCILIATION_EVIDENCE', null, $this->uploader)))
        ->toThrow(QueryException::class);

    expect(Storage::disk($disk)->allFiles())->toBe([])
        ->and(File::query()->count())->toBe(0);
});

test('spec 019 R7: el uuid del archivo se genera antes de insertar', function () {
    $file = StoredFileWriter::store(c19Png(), 'CONCILIATION_PROPOSAL', 1, 'CONCILIATION_EVIDENCE', null, $this->uploader);

    expect(Str::isUuid($file->uuid))->toBeTrue();
});
