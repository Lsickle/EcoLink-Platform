<?php

namespace App\Services;

use App\Models\ManifestUnload;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Spec 015 (T022, contracts §2 "signatures"): el manifiesto de descargue
 * cambió mientras se firmaba (`expected_version`). 409 con la versión vigente.
 */
class ManifestUnloadVersionConflict extends RuntimeException
{
    public function __construct(public readonly ManifestUnload $manifest, string $message = 'El manifiesto cambió mientras lo firmaba. Recárguelo e intente de nuevo.')
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'current_version' => $this->manifest->version], 409);
    }
}
