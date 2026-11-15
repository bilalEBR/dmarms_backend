<?php

namespace App\Modules\Organization\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Organization\Models\City;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CityController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => City::orderBy('name')->get()
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:org_cities,name'],
            'region' => ['required', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:255'],
        ]);

        $city = City::create([
            'name' => trim($validated['name']),
            'region' => trim($validated['region']),
            'country' => 'Ethiopia',
        ]);

        return response()->json(['status' => 'success', 'data' => $city], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $city = City::findOrFail($id);

        $validated = $request->validate([
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('org_cities', 'name')->ignore($city->id),
            ],
            'region' => ['sometimes', 'required', 'string', 'max:255'],
            'country' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if (array_key_exists('name', $validated)) {
            $validated['name'] = trim($validated['name']);
        }

        if (array_key_exists('region', $validated)) {
            $validated['region'] = trim($validated['region']);
        }

        if (array_key_exists('country', $validated)) {
            $validated['country'] = 'Ethiopia';
        }

        $city->update($validated);

        return response()->json(['status' => 'success', 'data' => $city]);
    }

    public function destroy(int $id): JsonResponse
    {
        $city = City::findOrFail($id);

        $companies = $city->tenants()->count();
        $plants = $city->plants()->count();

        // The FK constraints cascade, so an unguarded delete would wipe
        // every company and plant in this city.
        if ($companies > 0 || $plants > 0) {
            $message = sprintf(
                '%s is still assigned to %s %s and %s %s. Reassign them before deleting.',
                $city->name,
                $companies,
                Str::plural('company', $companies),
                $plants,
                Str::plural('plant', $plants),
            );

            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => [
                    'city' => [$message],
                ],
            ], 409);
        }

        $city->delete();

        return response()->json(['status' => 'success', 'data' => null]);
    }
}
