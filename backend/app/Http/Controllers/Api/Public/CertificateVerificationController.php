<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicCertificateResource;
use App\Models\Certificate;
use App\Services\Certificates\CertificateVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spec 021 (T036; contracts §9; FR-023 a FR-025; research R9): primer
 * endpoint público de la plataforma. Sin sesión, sin CSRF y sin cookies
 * (la ruta quita `EnsureFrontendRequestsAreStateful`), con el limitador
 * `certificate-verify` (30/min y 300/h por IP, `AppServiceProvider`).
 *
 * 404 con el MISMO cuerpo para un token inexistente, mal formado o de
 * borrador (no permite enumerar). Siempre `Cache-Control: no-store` y
 * `X-Robots-Tag: noindex`.
 */
class CertificateVerificationController extends Controller
{
    private const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'X-Robots-Tag' => 'noindex',
    ];

    public function show(Request $request, string $token): JsonResponse
    {
        $verification = CertificateVerificationService::verify($token);

        if ($verification === null) {
            return response()->json(['message' => Certificate::NOT_FOUND_MESSAGE], 404, self::HEADERS);
        }

        return PublicCertificateResource::fromVerification($verification)->response($request)->withHeaders(self::HEADERS);
    }
}
