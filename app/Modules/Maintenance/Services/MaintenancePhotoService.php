<?php

namespace App\Modules\Maintenance\Services;

use App\Foundation\Uploads\ImageStorage;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

class MaintenancePhotoService
{
    public function __construct(private readonly ImageStorage $images)
    {
    }

    /**
     * Accept both pre-uploaded path strings and multipart files under the
     * same field. Returns stored paths in a stable order.
     *
     * @return array<int, string>
     */
    public function store(Request $request, string $field, string $directory): array
    {
        $paths = [];

        $values = $request->input($field, []);

        if (is_array($values)) {
            foreach ($values as $value) {
                if (is_string($value) && trim($value) !== '') {
                    $paths[] = trim($value);
                }
            }
        }

        $files = $request->file($field);

        if ($files) {
            foreach (is_array($files) ? $files : [$files] as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }

                Validator::make(
                    ['photo' => $file],
                    ['photo' => ImageStorage::rules()]
                )->validate();

                $paths[] = $this->images->store($file, $directory);
            }
        }

        return array_values(array_unique($paths));
    }
}
