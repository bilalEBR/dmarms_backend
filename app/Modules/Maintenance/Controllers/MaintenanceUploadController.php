<?php

namespace App\Modules\Maintenance\Controllers;

use App\Foundation\Uploads\ImageStorage;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MaintenanceUploadController extends Controller
{
    public function __construct(private readonly ImageStorage $images)
    {
    }

    /**
     * Upload one photo, then pass the returned path in a later JSON payload.
     * Fault reports and repair logs also accept direct multipart photos.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'photo' => ImageStorage::rules(),
        ]);

        $path = $this->images->store($request->file('photo'), 'maintenance/uploads');

        return response()->json([
            'status' => 'success',
            'data' => [
                'photo_path' => $path,
                'photo_url' => $this->images->url($path),
            ],
        ], 201);
    }
}
