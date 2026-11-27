<?php

namespace App\Services;

use App\Models\File;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 019 (research R7, T006): guardado del binario de un archivo de `files`,
 * extraído de `FileController::store()` sin cambiar su comportamiento, para
 * que lo reusen las evidencias de la conciliación (que se suben en la misma
 * petición que crea la propuesta).
 *
 * El nombre y la ruta los genera SIEMPRE el servidor (uuid + extensión del
 * tipo real del contenido, nunca la del nombre del cliente);
 * `original_filename` es solo metadato. No hay chequeo de hash duplicado: los
 * documentos no son únicos. Validar tipo, tamaño, categoría y autorización
 * es responsabilidad de quien llama.
 */
final class StoredFileWriter
{
    /**
     * Mapa mime real (detectado vía fileinfo, `UploadedFile::getMimeType()`)
     * -> extensión canónica del `stored_filename`.
     *
     * @var array<string, string>
     */
    public const MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    /**
     * @param  string|null  $disk  por defecto `filesystems.default`
     *
     * @throws ValidationException si el disco no guarda el archivo
     */
    public static function store(
        UploadedFile $uploadedFile,
        string $entityType,
        int $entityId,
        string $fileCategory,
        ?int $tenantOrganizationId,
        User $uploader,
        ?string $description = null,
        ?string $disk = null,
    ): File {
        $mimeType = $uploadedFile->getMimeType();
        $extension = self::MIME_EXTENSIONS[$mimeType] ?? strtolower($uploadedFile->extension() ?? 'bin');
        $storedFilename = Str::uuid()->toString().'.'.$extension;
        $disk ??= config('filesystems.default');
        $directory = 'files/'.strtolower($entityType).'/'.$entityId.'/'.$fileCategory;

        $storagePath = Storage::disk($disk)->putFileAs($directory, $uploadedFile, $storedFilename);

        if ($storagePath === false) {
            throw ValidationException::withMessages([
                'file' => ['No se pudo almacenar el archivo. Intente nuevamente.'],
            ]);
        }

        try {
            return File::query()->create([
                'tenant_organization_id' => $tenantOrganizationId,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'file_category' => $fileCategory,
                'original_filename' => self::safeOriginalName($uploadedFile->getClientOriginalName()),
                'stored_filename' => $storedFilename,
                'file_extension' => $extension,
                'mime_type' => $mimeType,
                'file_size_bytes' => $uploadedFile->getSize(),
                'file_hash_sha256' => hash_file('sha256', $uploadedFile->getRealPath()),
                'storage_provider' => $disk,
                'storage_path' => $storagePath,
                'visibility_level' => 'INTERNAL',
                'description' => $description,
                'uploaded_by_user_id' => $uploader->id,
                'uploaded_at' => now(),
                'is_active' => true,
            ]);
        } catch (\Throwable $exception) {
            // Evita huérfanos en disco si la fila no pudo crearse.
            Storage::disk($disk)->delete($storagePath);

            throw $exception;
        }
    }

    /**
     * Spec 025, revisión de seguridad B5: el nombre que envía el cliente es
     * solo metadato, pero se muestra y se usa como nombre de descarga. Sin
     * caracteres de control ni de formato (p. ej. U+202E, que invierte el
     * texto) y con 255 caracteres como máximo.
     */
    public static function safeOriginalName(string $name): string
    {
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', mb_convert_encoding($name, 'UTF-8', 'UTF-8')));

        return mb_substr($clean === '' ? 'archivo' : $clean, 0, 255);
    }
}
