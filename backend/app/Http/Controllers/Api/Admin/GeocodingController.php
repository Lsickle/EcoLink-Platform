<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Municipality;
use App\Services\BranchGeolocationService;
use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\Data\GeoPoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spec 012b (US1, contracts "POST /geocoding/search", FR-025): sugerencia
 * para el formulario de CREAR sede (todavía no hay sede). Al buscador solo
 * van dirección, municipio y departamento; cualquier otro campo del cuerpo
 * se ignora.
 */
class GeocodingController extends Controller
{
    public function search(Request $request, Geocoder $geocoder, BranchGeolocationService $service): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission('branches.create') || $actor->hasPermission('branches.update'), 403, 'No tiene permiso para buscar direcciones.');

        $data = $request->validate([
            'address' => ['required', 'string', 'max:255'],
            'municipality_id' => ['required', 'integer', 'exists:municipalities,id'],
            'department_id' => ['sometimes', 'nullable', 'integer', 'exists:departments,id'],
        ]);

        $municipality = Municipality::query()->with('department:id,name')->findOrFail($data['municipality_id']);
        $department = isset($data['department_id']) ? Department::query()->find($data['department_id']) : $municipality->department;

        $candidates = $geocoder->search(new GeocodeQuery($data['address'], $municipality->name, $department?->name));
        $first = $candidates[0] ?? null;

        return response()->json(['data' => [
            'candidates' => array_map(fn (GeocodeCandidate $candidate) => [
                'latitude' => $candidate->latitude, 'longitude' => $candidate->longitude, 'label' => $candidate->label,
                // Hallazgo web 2026-11-10: `MUNICIPALITY` = solo el centro del municipio o la ciudad.
                'precision' => $candidate->precision, 'approximate' => $candidate->isApproximate(),
            ], $candidates),
            'municipality_center' => $service->municipalityCenter($municipality, allowLookup: true)?->toArray(),
            'warnings' => $first === null ? [] : $service->warningsFor(['municipality_id' => $municipality->id], new GeoPoint($first->latitude, $first->longitude), allowLookup: false),
            'attribution' => $geocoder->attribution(),
        ]]);
    }
}
