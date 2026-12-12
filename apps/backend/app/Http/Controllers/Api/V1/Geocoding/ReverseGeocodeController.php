<?php

namespace App\Http\Controllers\Api\V1\Geocoding;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ReverseGeocodeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $lat = (float) $validated['lat'];
        $lng = (float) $validated['lng'];

        try {
            $response = Http::withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'DigiDining/1.0 (branch-location-picker)',
                ])
                ->timeout(10)
                ->get('https://nominatim.openstreetmap.org/reverse', [
                    'format' => 'jsonv2',
                    'lat' => $lat,
                    'lon' => $lng,
                    'addressdetails' => 1,
                    'zoom' => 18,
                ]);
        } catch (\Throwable) {
            return response()->json(['message' => 'Reverse geocoding failed.'], 502);
        }

        if (! $response->ok()) {
            return response()->json(['message' => 'Reverse geocoding unavailable.'], 502);
        }

        $payload = $response->json();
        $address = is_array($payload['address'] ?? null) ? $payload['address'] : [];
        $city = $address['city']
            ?? $address['town']
            ?? $address['village']
            ?? $address['municipality']
            ?? $address['county']
            ?? null;
        $country = isset($address['country_code'])
            ? strtoupper((string) $address['country_code'])
            : null;

        return response()->json([
            'data' => [
                'address' => $payload['display_name'] ?? null,
                'city' => $city,
                'country' => $country,
                'latitude' => $lat,
                'longitude' => $lng,
            ],
        ]);
    }
}
