<?php

namespace App\Foundation\Uploads;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shared image storage used by every module that accepts uploads.
 */
class ImageStorage
{
    /**
     * Validation rules shared by all image endpoints.
     *
     * @return array<int, string>
     */
    public static function rules(): array
    {
        return [
            'required',
            'image',
            'mimes:' . implode(',', config('uploads.images.mimes')),
            'max:' . config('uploads.images.max_kb'),
        ];
    }

    public function store(UploadedFile $file, string $directory): string
    {
        // Derive the extension from the detected MIME type (not the client
        // filename), so a mislabeled upload can never be stored as .php.
        $extension = strtolower($file->guessExtension() ?: 'jpg');
        $name = Str::uuid()->toString() . '.' . $extension;

        return $file->storeAs(trim($directory, '/'), $name, $this->disk());
    }

    public function replace(?string $oldPath, UploadedFile $file, string $directory): string
    {
        $path = $this->store($file, $directory);

        $this->delete($oldPath);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path) {
            Storage::disk($this->disk())->delete($path);
        }
    }

    public function url(?string $path): ?string
    {
        return $path ? Storage::disk($this->disk())->url($path) : null;
    }

    private function disk(): string
    {
        return config('uploads.disk', 'public');
    }
}
